<?php

declare(strict_types=1);

namespace Nowo\UserKitBundle\Tests\Unit\Pause;

use DateTimeImmutable;
use Nowo\UserKitBundle\DependencyInjection\AccountPauseLoader;
use Nowo\UserKitBundle\OwnerImage\Access\OwnerImageAccessInterface;
use Nowo\UserKitBundle\OwnerImage\OwnerImageKind;
use Nowo\UserKitBundle\OwnerImage\OwnerImageKinds;
use Nowo\UserKitBundle\OwnerImage\OwnerImages;
use Nowo\UserKitBundle\OwnerImage\OwnerImageSubjects;
use Nowo\UserKitBundle\OwnerImage\Pointer\OwnerImagePointerStoreInterface;
use Nowo\UserKitBundle\OwnerImage\Storage\OwnerImageStorageInterface;
use Nowo\UserKitBundle\Pause\AccountPauseGuard;
use Nowo\UserKitBundle\Pause\AccountPauseManager;
use Nowo\UserKitBundle\Pause\Exception\AccountPausedException;
use Nowo\UserKitBundle\Session\SessionInvalidatorInterface;
use Nowo\UserKitBundle\Tests\Support\ProfileRegistryFactory;
use Nowo\UserKitBundle\Tests\Unit\Pause\Fixtures\InMemoryPauseStore;
use Nowo\UserKitBundle\Tests\Unit\Pause\Fixtures\PausableUser;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;

/**
 * UserKit's own profile writes refuse a paused actor (PAUSE_001): owner images, wired by the pause loader.
 */
final class PausedOwnerImageTest extends TestCase
{
    public function testAPausedOwnerCannotChangeTheirImage(): void
    {
        $registry = ProfileRegistryFactory::single(PausableUser::class, ['account_pause' => ['enabled' => true, 'durations' => [7], 'allowed_routes' => [], 'redirect_route' => 'r', 'api_path_prefixes' => [], 'block_sign_in' => false, 'lazy_end' => true]]);
        $guard    = new AccountPauseGuard(new AccountPauseManager($registry, new InMemoryPauseStore(), new MockClock('2026-11-02 10:00:00'), $this->createMock(SessionInvalidatorInterface::class)));
        $storage  = $this->createMock(OwnerImageStorageInterface::class);
        $storage->expects(self::never())->method('store');
        $images = new OwnerImages(
            new OwnerImageKinds([new OwnerImageKind('avatar', OwnerImageKind::SUBJECT_USER)]),
            $this->createMock(OwnerImageAccessInterface::class),
            $this->createMock(OwnerImagePointerStoreInterface::class),
            $storage,
            new OwnerImageSubjects(),
            pauseGuard: $guard,
        );

        $this->expectException(AccountPausedException::class);
        $images->upload(new PausableUser('1', new DateTimeImmutable('2026-11-01 10:00:00'), new DateTimeImmutable('2026-11-08 10:00:00')), 'avatar', '1', 'bytes', 'a.png');
    }

    public function testTheLoaderHandsTheGuardToTheOwnerImages(): void
    {
        $container = new ContainerBuilder();
        $container->setDefinition(OwnerImages::class, new Definition(OwnerImages::class, array_fill(0, 10, null)));
        $registry = ProfileRegistryFactory::single(PausableUser::class, ['account_pause' => ['enabled' => true, 'durations' => [7], 'allowed_routes' => [], 'redirect_route' => 'r', 'api_path_prefixes' => [], 'block_sign_in' => false, 'lazy_end' => true]]);
        AccountPauseLoader::load($container, $registry, ['enabled' => false, 'path' => '/p', 'require_recent_auth' => false, 'after_resume_path' => '/', 'cancel_path' => null, 'layout_template' => null, 'templates' => []], false);
        self::assertEquals(new Reference(AccountPauseGuard::class), $container->getDefinition(OwnerImages::class)->getArgument(10));
        self::assertTrue($container->getParameter(AccountPauseLoader::ENABLED_PARAMETER));
    }
}
