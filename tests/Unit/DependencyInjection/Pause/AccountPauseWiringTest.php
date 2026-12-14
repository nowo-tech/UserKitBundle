<?php

declare(strict_types=1);

namespace Nowo\UserKitBundle\Tests\Unit\DependencyInjection\Pause;

use LogicException;
use Nowo\FormKitBundle\Form\CsrfOnlyFormFactory;
use Nowo\UserKitBundle\DependencyInjection\AccountPauseLoader;
use Nowo\UserKitBundle\DependencyInjection\Compiler\AccountPausePass;
use Nowo\UserKitBundle\DependencyInjection\Configuration;
use Nowo\UserKitBundle\DependencyInjection\SessionsLoader;
use Nowo\UserKitBundle\Pause\Routing\AccountPauseRouteLoader;
use Nowo\UserKitBundle\Pause\Ui\AccountPausePages;
use Nowo\UserKitBundle\Session\DefaultSessionInvalidator;
use Nowo\UserKitBundle\Session\SessionInvalidatorInterface;
use Nowo\UserKitBundle\Tests\Support\FakeExtension;
use Nowo\UserKitBundle\Tests\Support\ProfileRegistryFactory;
use Nowo\UserKitBundle\Tests\Unit\Pause\Fixtures\PausableUser;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Config\Definition\Processor;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * Configuration of the account pause, its loader (FormKit prepend, literal switches, nothing without a pausable
 * profile), the compiler pass refusals and the route loader / page contract.
 */
final class AccountPauseWiringTest extends TestCase
{
    public function testDefaultsAndValidation(): void
    {
        $config = $this->process([['user_class' => 'App\\User']]);
        $pause  = $config['profiles']['default']['account_pause'];
        self::assertFalse($pause['enabled']);
        self::assertSame([7, 30, 90], $pause['durations']);
        self::assertSame('nowo_user_kit_account_pause_resume', $pause['redirect_route']);
        self::assertSame(['/api/'], $pause['api_path_prefixes']);
        self::assertTrue($pause['lazy_end']);
        self::assertFalse($config['account_pause_ui']['enabled']);
        self::assertSame('/account/pause', $config['account_pause_ui']['path']);

        $profiles = $this->process([['profiles' => ['members' => ['user_class' => 'App\\User', 'account_pause' => ['enabled' => true, 'durations' => [1, 3650], 'api_path_prefixes' => ['/api/', '/json/']]]]]]);
        self::assertSame(['/api/', '/json/'], $profiles['profiles']['members']['account_pause']['api_path_prefixes']);
        self::assertSame([1, 3650], $profiles['profiles']['members']['account_pause']['durations']);

        foreach ([
            ['account_pause' => ['durations' => [7, 7]]],
            ['account_pause' => ['durations' => []]],
            ['account_pause' => ['durations' => [0]]],
            ['account_pause' => ['durations' => [3651]]],
            ['account_pause' => ['api_path_prefixes' => ['api']]],
            ['account_pause' => ['enabled' => true, 'block_sign_in' => true], 'account_status' => ['enabled' => false]],
            ['account_pause_ui' => ['path' => '/']],
            ['account_pause_ui' => ['path' => 'pause']],
        ] as $invalid) {
            try {
                $this->process([['user_class' => 'App\\User'] + $invalid]);
                self::fail('accepted: ' . json_encode($invalid));
            } catch (InvalidConfigurationException) {
                self::addToAssertionCount(1);
            }
        }
    }

    public function testNothingIsRegisteredWithoutAPausableProfile(): void
    {
        $container = new ContainerBuilder();
        AccountPauseLoader::load($container, ProfileRegistryFactory::single(PausableUser::class), $this->ui(), false);
        self::assertFalse($container->getParameter(AccountPauseLoader::ENABLED_PARAMETER));
        self::assertTrue($container->hasDefinition(AccountPauseRouteLoader::class));
        self::assertSame([false, '/account/pause'], $container->getDefinition(AccountPauseRouteLoader::class)->getArguments());
        (new AccountPausePass())->process($container);
        (new AccountPausePass())->process(new ContainerBuilder());
    }

    public function testSwitchesMustBeLiteralBooleans(): void
    {
        $this->expectException(InvalidConfigurationException::class);
        AccountPauseLoader::load(new ContainerBuilder(), ProfileRegistryFactory::single(PausableUser::class), ['enabled' => '%env(bool:X)%'] + $this->ui(), false);
    }

    public function testThePassRefusesANoOpInvalidator(): void
    {
        $container = new ContainerBuilder();
        $container->setParameter(AccountPauseLoader::ENABLED_PARAMETER, true);
        $container->register(DefaultSessionInvalidator::class, DefaultSessionInvalidator::class);
        $container->setAlias(SessionInvalidatorInterface::class, DefaultSessionInvalidator::class);
        try {
            (new AccountPausePass())->process($container);
            self::fail('no-op invalidator accepted');
        } catch (LogicException) {
        }
        $container->removeAlias(SessionInvalidatorInterface::class);
        $this->expectException(LogicException::class);
        (new AccountPausePass())->process($container);
    }

    public function testFormKitProfileIsPrependedOnceForThePages(): void
    {
        $container = new ContainerBuilder();
        AccountPauseLoader::prepend($container);
        $container->registerExtension(new FakeExtension('nowo_form_kit'));
        $container->prependExtensionConfig(Configuration::ALIAS, ['account_pause_ui' => ['enabled' => true]]);
        $container->prependExtensionConfig(Configuration::ALIAS, ['account_pause_ui' => 'invalid']);
        AccountPauseLoader::prepend($container);
        self::assertSame([['profiles' => [SessionsLoader::FORM_KIT_PROFILE => SessionsLoader::formKitProfile()]]], $container->getExtensionConfig('nowo_form_kit'));
        AccountPauseLoader::prepend($container);
        self::assertCount(1, $container->getExtensionConfig('nowo_form_kit'), 'once');

        $off = new ContainerBuilder();
        $off->registerExtension(new FakeExtension('nowo_form_kit'));
        $off->prependExtensionConfig(Configuration::ALIAS, ['account_pause_ui' => ['enabled' => false]]);
        AccountPauseLoader::prepend($off);
        self::assertSame([], $off->getExtensionConfig('nowo_form_kit'));
    }

    public function testRouteLoaderAndPageContract(): void
    {
        $loader = new AccountPauseRouteLoader(true, '/me/pause/');
        self::assertTrue($loader->supports('.', AccountPauseRouteLoader::TYPE));
        self::assertFalse($loader->supports('.', 'other'));
        $routes = $loader->load('.');
        self::assertSame('/me/pause', $routes->get(AccountPausePages::ROUTE_PAUSE)?->getPath());
        self::assertSame('/me/pause/resume', $routes->get(AccountPausePages::ROUTE_RESUME)?->getPath());
        self::assertSame(['GET', 'POST'], $routes->get(AccountPausePages::ROUTE_RESUME)->getMethods());
        self::assertCount(0, (new AccountPauseRouteLoader())->load('.'));

        $pages = new AccountPausePages($this->createMock(UrlGeneratorInterface::class), new CsrfOnlyFormFactory($this->createMock(FormFactoryInterface::class)), '', ['pause' => '@App/pause.html.twig', 'resume' => '']);
        self::assertSame('@App/pause.html.twig', $pages->template('pause'));
        self::assertSame(AccountPausePages::TEMPLATES['resume'], $pages->template('resume'));
        self::assertSame('other', $pages->template('other'));
        self::assertNull($pages->layout());
        self::assertSame('@App/layout.html.twig', (new AccountPausePages($this->createMock(UrlGeneratorInterface::class), new CsrfOnlyFormFactory($this->createMock(FormFactoryInterface::class)), '@App/layout.html.twig'))->layout());
    }

    /**
     * @return array{enabled: bool, path: string, require_recent_auth: bool, after_resume_path: string, cancel_path: string|null, layout_template: string|null, templates: array<string, string|null>}
     */
    private function ui(): array
    {
        return ['enabled' => false, 'path' => '/account/pause', 'require_recent_auth' => false, 'after_resume_path' => '/', 'cancel_path' => null, 'layout_template' => null, 'templates' => ['pause' => null, 'resume' => null]];
    }

    /**
     * @param list<array<string, mixed>> $configs
     *
     * @return array<string, mixed>
     */
    private function process(array $configs): array
    {
        return (new Processor())->processConfiguration(new Configuration(), $configs);
    }
}
