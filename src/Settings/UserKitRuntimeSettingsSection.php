<?php

declare(strict_types=1);

namespace Nowo\UserKitBundle\Settings;

use Nowo\InstanceSettingsBundle\Section\AbstractSettingsSection;
use Nowo\InstanceSettingsBundle\Section\SettingField;
use Nowo\UserKitBundle\NowoUserKitBundle;
use Symfony\Component\Validator\Constraints\Range;

/**
 * The `user_kit` Instance Settings section (1.26, REQ-RUNTIME-004): the runtime settings of {@see UserKitSettings} that
 * may come from the database. Registered only with `runtime_settings.source: instance_settings`. A field left empty
 * keeps the profile configuration ({@see InstanceSettingsUserKitConfigProvider}). The constraints match the clamp of
 * {@see UserKitConfig}.
 */
final class UserKitRuntimeSettingsSection extends AbstractSettingsSection
{
    /**
     * `user_kit`.
     */
    public function getName(): string
    {
        return UserKitSettings::SECTION;
    }

    /**
     * Title key.
     */
    public function getLabel(): string
    {
        return 'settings.user_kit.label';
    }

    /**
     * `NowoUserKitBundle`.
     */
    public function getTranslationDomain(): string
    {
        return NowoUserKitBundle::TRANSLATION_DOMAIN;
    }

    /**
     * Intro key.
     */
    public function getIntro(): string
    {
        return 'settings.user_kit.intro';
    }

    /**
     * UiKit icon.
     */
    public function getIcon(): string
    {
        return 'tabler:user-check';
    }

    /**
     * Fields in form order.
     *
     * @return iterable<SettingField>
     */
    public function getFields(): iterable
    {
        yield SettingField::int(UserKitSettings::ONLINE_THRESHOLD, null, 'settings.user_kit.online_threshold', constraints: [new Range(min: UserKitConfig::MIN_ONLINE_THRESHOLD, max: UserKitConfig::MAX_ONLINE_THRESHOLD)]);
    }
}
