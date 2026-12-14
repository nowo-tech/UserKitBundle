<?php

declare(strict_types=1);

namespace Nowo\UserKitBundle\Tests\Integration\Pause;

use Closure;
use Doctrine\ORM\Tools\SchemaTool;
use Nowo\UserKitBundle\Pause\AccountPauseManagerInterface;
use Nowo\UserKitBundle\Pause\Event\AccountPausedEvent;
use Nowo\UserKitBundle\Pause\Event\AccountPauseEndedEvent;
use Nowo\UserKitBundle\Pause\Event\AccountResumedEvent;
use Nowo\UserKitBundle\Pause\Event\PausedRequestBlockedEvent;
use Nowo\UserKitBundle\Sessions\Entity\UserSession;
use Nowo\UserKitBundle\Sessions\Epoch\Entity\UserSessionEpoch;
use Nowo\UserKitBundle\Tests\Integration\Pause\Fixtures\AllowedInvokable;
use Nowo\UserKitBundle\Tests\Integration\Pause\Fixtures\PauseEventLog;
use Nowo\UserKitBundle\Tests\Integration\Pause\Fixtures\PauseTestController;
use Nowo\UserKitBundle\Tests\Integration\Sessions\Fixtures\Member;
use Nowo\UserKitBundle\Tests\Integration\Sessions\Fixtures\SessionsTestKernel;
use Nowo\UserKitBundle\Tests\Integration\Sessions\SessionsKernelTestCase;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;

use function md5;
use function serialize;

/**
 * Boots the session registry test kernel with the account pause of the default profile, its pages, host pages
 * (allowed by attribute, by route, by policy, and plain ones) and an event log.
 */
abstract class AccountPauseKernelTestCase extends SessionsKernelTestCase
{
    /**
     * @param array<string, mixed> $pause `account_pause` of the default profile (merged over enabled + allowed route)
     * @param array<string, mixed> $ui `account_pause_ui` (merged over enabled)
     * @param array<string, mixed> $sessions `sessions` (merged over enabled + pages)
     * @param array<string, mixed> $userKit other `nowo_user_kit` keys
     */
    protected function bootPause(array $pause = [], array $ui = [], array $sessions = [], array $userKit = [], ?Closure $services = null): SessionsTestKernel
    {
        return $this->boot(
            // A pause lasts days: sessions must outlive it in these tests. The remember_me firewall needs the epoch.
            array_replace_recursive(['idle_lifetime' => 400 * 86400, 'remember_me_epoch' => ['enabled' => true]], $sessions),
            $userKit + [
                'account_pause'    => array_replace_recursive(['enabled' => true, 'allowed_routes' => ['account_delete']], $pause),
                'account_pause_ui' => array_replace_recursive(['enabled' => true], $ui),
            ],
            services: static function (ContainerConfigurator $c) use ($services): void {
                $log = $c->services()->set(PauseEventLog::class)->public();
                foreach ([AccountPausedEvent::class, AccountResumedEvent::class, AccountPauseEndedEvent::class, PausedRequestBlockedEvent::class] as $event) {
                    $log->tag('kernel.event_listener', ['event' => $event, 'method' => 'record']);
                }
                $c->services()->set(PauseTestController::class)->autowire()->public()->tag('controller.service_arguments');
                $c->services()->set(AllowedInvokable::class)->public()->tag('controller.service_arguments');
                if ($services instanceof Closure) {
                    $services($c);
                }
            },
            routes: static function (RoutingConfigurator $routes): void {
                $routes->import('.', 'nowo_user_kit_sessions');
                $routes->import('.', 'nowo_user_kit_account_pause');
                $routes->add('page', '/page')->controller('kernel::page');
                $routes->add('api_page', '/api/page')->controller('kernel::page');
                $routes->add('login', '/login')->controller('kernel::login');
                $routes->add('logout', '/logout');
                $routes->add('account_delete', '/page/delete')->controller('kernel::page');
                $routes->add('page_export', '/page/export')->controller(PauseTestController::class . '::export');
                $routes->add('page_plain', '/page/plain')->controller(PauseTestController::class . '::plain');
                $routes->add('page_guarded', '/page/guarded')->controller(PauseTestController::class . '::guarded');
                $routes->add('page_already', '/page/already')->controller(PauseTestController::class . '::alreadyPaused');
                $routes->add('page_invokable', '/page/invokable')->controller(AllowedInvokable::class);
                $routes->add('page_array', '/page/array')->controller([PauseTestController::class, 'export']);
                $routes->add('page_policy', '/page/policy-allowed')->controller('kernel::page');
                $routes->add('page_missing', '/page/missing')->controller('Missing\\Controller::action');
            },
        );
    }

    /**
     * Same as the parent, but creates the registry table only when the registry is on.
     *
     * @param array<string, mixed> $sessions
     * @param array<string, mixed> $userKit
     * @param array{remember_me?: array<string, mixed>, no_remember_me?: bool, back_firewall?: bool, catch_all?: bool} $options
     */
    protected function boot(array $sessions = [], array $userKit = [], bool $debug = false, ?Closure $services = null, ?Closure $routes = null, array $options = []): SessionsTestKernel
    {
        $config = $userKit + ['sessions' => array_replace_recursive(['enabled' => true, 'web_ui' => ['enabled' => true]], $sessions)];
        if ($config['sessions']['enabled'] !== true) {
            // Without the registry there is no remember-me epoch: the firewall must not offer remember_me (QUA-3).
            $options += ['no_remember_me' => true];
        }
        $this->kernel = new SessionsTestKernel(md5(serialize([$config, $debug, $options, static::class, $this->name()])), $config, $routes, [], $debug, $services, $options);
        $this->kernel->boot();
        $em      = $this->em();
        $classes = [$em->getClassMetadata(Member::class)];
        if ($config['sessions']['enabled'] === true) {
            $classes[] = $em->getClassMetadata(UserSession::class);
            $classes[] = $em->getClassMetadata(UserSessionEpoch::class);
        }
        (new SchemaTool($em))->createSchema($classes);

        return $this->kernel;
    }

    protected function pauses(): AccountPauseManagerInterface
    {
        $pauses = $this->container()->get(AccountPauseManagerInterface::class);
        self::assertInstanceOf(AccountPauseManagerInterface::class, $pauses);

        return $pauses;
    }

    protected function log(): PauseEventLog
    {
        $log = $this->container()->get(PauseEventLog::class);
        self::assertInstanceOf(PauseEventLog::class, $log);

        return $log;
    }
}
