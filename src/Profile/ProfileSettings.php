<?php

declare(strict_types=1);

namespace Nowo\UserKitBundle\Profile;

use Nowo\UserKitBundle\Pause\AccountPauseSettings;

use function is_array;

/**
 * Immutable settings of one configured profile.
 */
final readonly class ProfileSettings
{
    /**
     * Creates the settings of one profile.
     *
     * @param class-string $userClass
     * @param AccountPauseSettings|null $accountPause Since 1.25.0: `account_pause` of the profile (null: not configured, off)
     */
    public function __construct(
        public string $name,
        public string $userClass,
        public bool $accountStatusEnabled,
        public string $enabledField,
        public bool $invalidateSessionsOnDisable,
        public bool $lastActivityEnabled,
        public string $lastActivityField,
        public int $onlineThreshold,
        public int $updateThrottle,
        public ?AccountPauseSettings $accountPause = null,
    ) {
    }

    /**
     * Builds the settings from one processed `profiles.<name>` configuration array.
     *
     * @param array<string, mixed> $config
     */
    public static function fromConfig(string $name, array $config): self
    {
        /** @var class-string $userClass */
        $userClass = $config['user_class'];

        return new self(
            name: $name,
            userClass: $userClass,
            accountStatusEnabled: $config['account_status']['enabled'],
            enabledField: $config['account_status']['field'],
            invalidateSessionsOnDisable: $config['account_status']['invalidate_sessions_on_disable'],
            lastActivityEnabled: $config['last_activity']['enabled'],
            lastActivityField: $config['last_activity']['field'],
            onlineThreshold: $config['last_activity']['online_threshold'],
            updateThrottle: $config['last_activity']['update_throttle'],
            accountPause: isset($config['account_pause']) && is_array($config['account_pause']) ? AccountPauseSettings::fromConfig($config['account_pause']) : null,
        );
    }
}
