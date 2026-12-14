<?php

declare(strict_types=1);

namespace Nowo\UserKitBundle\Tests\Unit\Pause;

use DateTimeImmutable;
use Nowo\FormKitBundle\Form\CsrfOnlyFormFactory;
use Nowo\UserKitBundle\Pause\AccountPauseManagerInterface;
use Nowo\UserKitBundle\Pause\AccountPauseStatus;
use Nowo\UserKitBundle\Pause\Controller\AccountPauseController;
use Nowo\UserKitBundle\Pause\Exception\AccountAlreadyPausedException;
use Nowo\UserKitBundle\Pause\PauseDuration;
use Nowo\UserKitBundle\Pause\Ui\AccountPausePages;
use Nowo\UserKitBundle\Tests\Support\ProfileRegistryFactory;
use Nowo\UserKitBundle\Tests\Unit\Pause\Fixtures\PausableUser;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\Form\FormErrorIterator;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Security\Core\User\InMemoryUser;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * Controller branches the browser flow cannot reach: no firewall, a profile without the pause, a pause that another
 * request won between the gate and the write, a resume that found nothing to resume.
 */
final class AccountPauseControllerTest extends TestCase
{
    private TokenStorage $tokens;

    private RequestStack $requests;

    protected function setUp(): void
    {
        $this->tokens   = new TokenStorage();
        $this->requests = new RequestStack();
    }

    public function testNoFirewallIsAccessDenied(): void
    {
        $this->tokens->setToken(new UsernamePasswordToken(new PausableUser('1'), 'main'));
        $this->requests->push(Request::create('/account/pause'));
        $this->expectException(AccessDeniedException::class);
        $this->controller($this->createMock(AccountPauseManagerInterface::class))->pause(Request::create('/account/pause'));
    }

    public function testAProfileWithoutThePauseIsNotFound(): void
    {
        $this->signIn(new InMemoryUser('x', null));
        $this->expectException(NotFoundHttpException::class);
        $this->controller($this->createMock(AccountPauseManagerInterface::class))->resume(Request::create('/account/pause/resume'));
    }

    public function testASecondPauseWonMeanwhileLandsOnTheResumePage(): void
    {
        $user = new PausableUser('1');
        $this->signIn($user);
        $pauses = $this->createMock(AccountPauseManagerInterface::class);
        $pauses->method('status')->willReturn(AccountPauseStatus::active());
        $pauses->expects(self::once())->method('pause')->with($user, self::isInstanceOf(PauseDuration::class), $user)->willThrowException(new AccountAlreadyPausedException(new DateTimeImmutable()));

        $request  = Request::create('/account/pause', 'POST', ['days' => '7']);
        $response = $this->controller($pauses, $this->validForm('7'))->pause($request);
        self::assertSame(303, $response->getStatusCode());
        self::assertSame('/account/pause/resume', $response->headers->get('Location'));
    }

    public function testAResumeThatFoundNothingStillGoesBack(): void
    {
        $user = new PausableUser('1');
        $this->signIn($user);
        $pauses = $this->createMock(AccountPauseManagerInterface::class);
        $pauses->method('status')->willReturn(AccountPauseStatus::at(new DateTimeImmutable('-1 day'), new DateTimeImmutable('+1 day'), new DateTimeImmutable()));
        $pauses->expects(self::once())->method('resume')->willReturn(false);

        $request = Request::create('/account/pause/resume', 'POST');
        $request->setSession(new Session(new MockArraySessionStorage()));
        $response = $this->controller($pauses, $this->validForm(null))->resume($request);
        self::assertSame(303, $response->getStatusCode());
        self::assertSame('/', $response->headers->get('Location'));
    }

    private function signIn(UserInterface $user): void
    {
        $this->tokens->setToken(new UsernamePasswordToken($user, 'main'));
        $request = Request::create('/account/pause');
        $request->attributes->set('_firewall_context', 'main');
        $this->requests->push($request);
    }

    /**
     * A submitted, valid form whose `days` field holds `$days`.
     *
     * @return FormInterface<mixed>
     */
    private function validForm(?string $days): FormInterface
    {
        $field = $this->createMock(FormInterface::class);
        $field->method('getData')->willReturn($days);
        $form = $this->createMock(FormInterface::class);
        $form->method('isSubmitted')->willReturn(true);
        $form->method('isValid')->willReturn(true);
        $form->method('get')->willReturn($field);
        $form->method('getErrors')->willReturn(new FormErrorIterator($form, []));

        return $form;
    }

    /**
     * @param FormInterface<mixed>|null $form
     */
    private function controller(AccountPauseManagerInterface $pauses, ?FormInterface $form = null): AccountPauseController
    {
        $urls = $this->createMock(UrlGeneratorInterface::class);
        $urls->method('generate')->willReturnCallback(static fn (string $route): string => $route === AccountPausePages::ROUTE_RESUME ? '/account/pause/resume' : '/account/pause');
        $factory = $this->createMock(FormFactoryInterface::class);
        if ($form instanceof FormInterface) {
            $factory->method('create')->willReturn($form);
            $factory->method('createNamed')->willReturn($form);
        }
        $user       = new PausableUser('1');
        $controller = new AccountPauseController(
            $pauses,
            new AccountPausePages($urls, new CsrfOnlyFormFactory($factory)),
            ProfileRegistryFactory::single($user::class, ['account_pause' => ['enabled' => true, 'durations' => [7], 'allowed_routes' => [], 'redirect_route' => 'r', 'api_path_prefixes' => [], 'block_sign_in' => false, 'lazy_end' => true]]),
            $this->tokens,
            $this->requests,
        );
        $container = new Container();
        $container->set('router', $urls);
        $container->set('request_stack', $this->requests);
        $controller->setContainer($container);

        return $controller;
    }
}
