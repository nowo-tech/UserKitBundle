<?php

declare(strict_types=1);

namespace Nowo\UserKitBundle\Tests\Unit\Settings;

use DateTimeImmutable;
use DateTimeInterface;
use Nowo\InstanceSettingsBundle\NowoInstanceSettingsBundle;
use Nowo\InstanceSettingsBundle\Section\SettingField;
use Nowo\UserKitBundle\DependencyInjection\Configuration;
use Nowo\UserKitBundle\DependencyInjection\NowoUserKitExtension;
use Nowo\UserKitBundle\Model\LastActivityInterface;
use Nowo\UserKitBundle\Presence\UserPresenceResolver;
use Nowo\UserKitBundle\Settings\ConfiguredUserKitConfigProvider;
use Nowo\UserKitBundle\Settings\InstanceSettingsUserKitConfigProvider;
use Nowo\UserKitBundle\Settings\UserKitConfig;
use Nowo\UserKitBundle\Settings\UserKitConfigProviderInterface;
use Nowo\UserKitBundle\Settings\UserKitRuntimeSettingsSection;
use Nowo\UserKitBundle\Settings\UserKitSettings;
use Nowo\UserKitBundle\Tests\Support\MutableUserKitConfigProvider;
use Nowo\UserKitBundle\Tests\Support\ProfileRegistryFactory;
use Nowo\UserKitBundle\Tests\Support\RecordingInstanceSettings;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use RuntimeException;
use Stringable;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Config\Definition\ArrayNode;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Config\Definition\NodeInterface;
use Symfony\Component\Config\Definition\Processor;
use Symfony\Component\Config\Definition\PrototypedArrayNode;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\PropertyAccess\PropertyAccess;
use Symfony\Component\Validator\Constraints\Range;

use function array_filter;
use function array_keys;
use function array_map;
use function array_pop;
use function array_values;
use function iterator_to_array;
use function json_encode;
use function sort;

use const JSON_THROW_ON_ERROR;

/**
 * REQ-RUNTIME-004 (1.26): the settings port, its value object, the declared settings and the Instance Settings
 * provider and section.
 */
#[CoversClass(UserKitConfig::class)]
#[CoversClass(ConfiguredUserKitConfigProvider::class)]
#[CoversClass(InstanceSettingsUserKitConfigProvider::class)]
#[CoversClass(UserKitRuntimeSettingsSection::class)]
#[CoversClass(UserKitSettings::class)]
#[CoversClass(NowoUserKitExtension::class)]
#[CoversClass(UserPresenceResolver::class)]
final class RuntimeSettingsTest extends TestCase
{
    public function testNoOverrideByDefault(): void
    {
        self::assertNull((new UserKitConfig())->onlineThreshold);
        self::assertNull((new ConfiguredUserKitConfigProvider())->current()->onlineThreshold);
    }

    public function testEveryValueIsValidated(): void
    {
        self::assertSame(60, (new UserKitConfig(60))->onlineThreshold);
        self::assertSame(UserKitConfig::MIN_ONLINE_THRESHOLD, (new UserKitConfig(0))->onlineThreshold);
        self::assertSame(UserKitConfig::MIN_ONLINE_THRESHOLD, (new UserKitConfig(-5))->onlineThreshold);
        self::assertSame(UserKitConfig::MAX_ONLINE_THRESHOLD, (new UserKitConfig(10_000_000))->onlineThreshold);
        foreach (['60', 60.5, true, [], null, ''] as $notAnInteger) {
            self::assertNull((new UserKitConfig($notAnInteger))->onlineThreshold);
        }
    }

    public function testInstanceSettingsProviderReadsTheStoreOnEveryCall(): void
    {
        $settings = new RecordingInstanceSettings();
        $provider = new InstanceSettingsUserKitConfigProvider($settings);

        self::assertNull($provider->current()->onlineThreshold, 'an empty field means no override');

        $settings->values = ['user_kit.online_threshold' => 90];
        self::assertSame(90, $provider->current()->onlineThreshold);

        $settings->values = ['user_kit.online_threshold' => 99_999_999];
        self::assertSame(UserKitConfig::MAX_ONLINE_THRESHOLD, $provider->current()->onlineThreshold);

        $settings->values = ['user_kit.online_threshold' => 'soon'];
        self::assertNull($provider->current()->onlineThreshold);
    }

    public function testOnlyRuntimeKeysAreRead(): void
    {
        $settings = new RecordingInstanceSettings(['user_kit.profiles.*.last_activity.update_throttle' => 0, 'user_kit.sessions.hash_secret' => 'x']);
        (new InstanceSettingsUserKitConfigProvider($settings))->current();

        self::assertSame(array_map(static fn (string $key): string => 'user_kit.' . $key, UserKitSettings::runtimeKeys()), $settings->keys);
        self::assertSame([], $settings->secretKeys);
    }

    public function testAStoreThatCannotBeReadFallsBackAndLogsTheClassOnly(): void
    {
        $logger = new class extends AbstractLogger {
            /** @var list<array{mixed, string|Stringable, array<mixed>}> */
            public array $records = [];

            public function log($level, string|Stringable $message, array $context = []): void
            {
                $this->records[] = [$level, $message, $context];
            }
        };
        $settings = new RecordingInstanceSettings([], new RuntimeException('detail that must not leak'));

        self::assertNull((new InstanceSettingsUserKitConfigProvider($settings, $logger))->current()->onlineThreshold);
        self::assertSame(['exception_class' => RuntimeException::class], $logger->records[0][2]);
        self::assertStringNotContainsString('must not leak', json_encode($logger->records, JSON_THROW_ON_ERROR));

        // No logger: still falls back.
        self::assertNull((new InstanceSettingsUserKitConfigProvider($settings))->current()->onlineThreshold);
    }

    public function testDeclaredSettingsAndRuntimeKeys(): void
    {
        self::assertSame(UserKitSettings::SETTINGS, UserKitSettings::settings());
        self::assertSame(['online_threshold'], UserKitSettings::runtimeKeys());
        $secrets = $this->keysWhere('secret', true);
        $dbOnly  = $this->keysWhere('env_only', false);
        self::assertSame(['sessions.hash_secret'], $secrets);
        self::assertSame(['online_threshold'], $dbOnly);

        // Rule 6: resource limits and security controls stay env-only.
        $envOnly = $this->keysWhere('env_only', true);
        foreach (['profiles.*.last_activity.update_throttle', 'conflict_response.retry_after', 'sessions.idle_lifetime', 'profiles.*.account_pause.block_sign_in', 'sessions.limit.policy'] as $key) {
            self::assertContains($key, $envOnly);
        }
    }

    public function testDeclaredSettingsAreEveryConfigurationKey(): void
    {
        $tree     = (new Configuration())->getConfigTreeBuilder()->buildTree();
        $leaves   = $this->leaves($tree);
        $declared = array_map(static fn (array $setting): string => $setting['config'], array_values(UserKitSettings::SETTINGS));

        sort($leaves);
        sort($declared);
        self::assertSame($leaves, $declared, 'docs/CONFIGURATION.md and UserKitSettings::SETTINGS list every configuration key');
    }

    public function testSectionDeclaresTheRuntimeFieldsOnly(): void
    {
        $section = new UserKitRuntimeSettingsSection();
        self::assertSame('user_kit', $section->getName());
        self::assertSame('NowoUserKitBundle', $section->getTranslationDomain());
        self::assertSame('settings.user_kit.label', $section->getLabel());
        self::assertSame('settings.user_kit.intro', $section->getIntro());
        self::assertSame('tabler:user-check', $section->getIcon());

        $fields = iterator_to_array($section->getFields(), false);
        self::assertSame(UserKitSettings::runtimeKeys(), array_map(static fn (SettingField $field): string => $field->name, $fields));
        $ranges = array_values(array_filter($fields[0]->constraints, static fn (mixed $constraint): bool => $constraint instanceof Range));
        self::assertSame([UserKitConfig::MIN_ONLINE_THRESHOLD, UserKitConfig::MAX_ONLINE_THRESHOLD], [$ranges[0]->min, $ranges[0]->max]);
    }

    public function testExtensionDefaultsToTheConfiguredProvider(): void
    {
        $container = $this->loaded([]);

        self::assertSame(ConfiguredUserKitConfigProvider::class, (string) $container->getAlias(UserKitConfigProviderInterface::class));
        self::assertTrue($container->getAlias(UserKitConfigProviderInterface::class)->isPublic());
        self::assertFalse($container->hasDefinition(UserKitRuntimeSettingsSection::class));
        self::assertFalse($container->hasDefinition(InstanceSettingsUserKitConfigProvider::class));

        $settings = $container->getDefinition(UserPresenceResolver::class)->getArgument('$settings');
        self::assertInstanceOf(Reference::class, $settings);
        self::assertSame(UserKitConfigProviderInterface::class, (string) $settings);
    }

    public function testExtensionRegistersTheInstanceSettingsProviderAndSectionOnOptIn(): void
    {
        $container = $this->loaded(['runtime_settings' => ['source' => 'instance_settings']]);

        self::assertSame(InstanceSettingsUserKitConfigProvider::class, (string) $container->getAlias(UserKitConfigProviderInterface::class));
        self::assertTrue($container->getDefinition(UserKitRuntimeSettingsSection::class)->hasTag(NowoInstanceSettingsBundle::SECTION_TAG));
        self::assertTrue($container->hasDefinition(ConfiguredUserKitConfigProvider::class));
    }

    public function testOptInWithoutInstanceSettingsFailsTheBuild(): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('nowo-tech/instance-settings-bundle is not installed');
        (new NowoUserKitExtension('App\\Missing\\InstanceSettingsInterface'))
            ->load([['user_class' => 'App\\Entity\\User', 'runtime_settings' => ['source' => 'instance_settings']]], new ContainerBuilder());
    }

    public function testUnknownSourceIsRefused(): void
    {
        $this->expectException(InvalidConfigurationException::class);
        (new Processor())->processConfiguration(new Configuration(), [['runtime_settings' => ['source' => 'database']]]);
    }

    public function testThePresenceResolverAsksThePortOnEveryCallWithoutARebuild(): void
    {
        $provider = new MutableUserKitConfigProvider();
        $clock    = new MockClock('2026-12-15 12:00:00');
        $resolver = new UserPresenceResolver(
            ProfileRegistryFactory::single($this->userClass(), ['last_activity' => ['online_threshold' => 60]]),
            PropertyAccess::createPropertyAccessor(),
            $clock,
            $provider,
        );
        $user = $this->user(new DateTimeImmutable('2026-12-15 11:57:00'));

        // No override: the profile configuration applies (60 s, the user was last seen 180 s ago).
        self::assertFalse($resolver->isOnline($user));

        // A value saved in the store applies to the next call of the same, still-alive resolver.
        $provider->config = new UserKitConfig(300);
        self::assertTrue($resolver->isOnline($user));
        $provider->config = new UserKitConfig(120);
        self::assertFalse($resolver->isOnline($user));
        $provider->config = new UserKitConfig();
        self::assertFalse($resolver->isOnline($user));
    }

    public function testThePresenceResolverWithoutAPortKeepsTheProfileThreshold(): void
    {
        $resolver = new UserPresenceResolver(
            ProfileRegistryFactory::single($this->userClass(), ['last_activity' => ['online_threshold' => 300]]),
            PropertyAccess::createPropertyAccessor(),
            new MockClock('2026-12-15 12:00:00'),
        );

        self::assertTrue($resolver->isOnline($this->user(new DateTimeImmutable('2026-12-15 11:57:00'))));
    }

    /**
     * @return class-string<LastActivityInterface>
     */
    private function userClass(): string
    {
        return $this->user(null)::class;
    }

    private function user(?DateTimeInterface $lastActivityAt): LastActivityInterface
    {
        return new RuntimeSettingsUser($lastActivityAt);
    }

    /**
     * @return list<string>
     */
    private function keysWhere(string $flag, bool $value): array
    {
        return array_keys(array_filter(UserKitSettings::settings(), static fn (array $setting): bool => $setting[$flag] === $value));
    }

    /**
     * @return list<string>
     */
    private function leaves(NodeInterface $root): array
    {
        $leaves = [];
        $stack  = [[$root, '']];
        while ($stack !== []) {
            [$node, $path] = array_pop($stack);
            if ($node instanceof PrototypedArrayNode && $node->getPrototype() instanceof ArrayNode) {
                $stack[] = [$node->getPrototype(), $path . '.*'];
            } elseif ($node instanceof ArrayNode && !$node instanceof PrototypedArrayNode) {
                foreach ($node->getChildren() as $name => $child) {
                    $stack[] = [$child, $path === '' ? $name : $path . '.' . $name];
                }
            } else {
                $leaves[] = $path;
            }
        }

        return $leaves;
    }

    /**
     * @param array<string, mixed> $config
     */
    private function loaded(array $config): ContainerBuilder
    {
        $container = new ContainerBuilder();
        (new NowoUserKitExtension())->load([['user_class' => 'App\\Entity\\User'] + $config], $container);

        return $container;
    }
}

final class RuntimeSettingsUser implements LastActivityInterface
{
    public function __construct(private ?DateTimeInterface $lastActivityAt)
    {
    }

    public function getLastActivityAt(): ?DateTimeInterface
    {
        return $this->lastActivityAt;
    }

    public function setLastActivityAt(DateTimeInterface $lastActivityAt): void
    {
        $this->lastActivityAt = $lastActivityAt;
    }
}
