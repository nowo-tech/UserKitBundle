<?php

declare(strict_types=1);

namespace Nowo\UserKitBundle\Settings;

/**
 * Declared settings of the bundle (1.26, REQ-RUNTIME-004 rule 5), the same list as the table in
 * docs/CONFIGURATION.md: every leaf of the `nowo_user_kit` configuration tree (a test keeps the two in step).
 *
 * - `source: port`: runtime settings served by {@see UserKitConfigProviderInterface}; they may come from the database
 *   (`env_only` false). `key` is the Instance Settings field name (section {@see self::SECTION}); `config` is the
 *   configuration path whose value applies when no override is stored.
 * - `source: config`: env-only settings (`env_only` true), read from the bundle configuration when the container is
 *   built and never from the database. `why` is the REQ-RUNTIME-004 rule 6 class of the exclusion.
 *
 * `config` is the `nowo_user_kit` configuration path (`*` is a profile, kind or other map key; list and map nodes are
 * one setting). The only secret is `sessions.hash_secret`, an env-only root key. The bundle makes no outbound request.
 */
final class UserKitSettings
{
    /** Instance Settings section name of the runtime settings (key prefix `user_kit.`). */
    public const SECTION = 'user_kit';

    public const ONLINE_THRESHOLD = 'online_threshold';

    /** {@see self::SETTINGS} `source` of the settings served by {@see UserKitConfigProviderInterface}. */
    public const SOURCE_PORT = 'port';

    /** {@see self::SETTINGS} `source` of the env-only settings. */
    public const SOURCE_CONFIG = 'config';

    /** Plain display or business value: DB-capable. */
    public const WHY_DISPLAY = 'display';

    /** Compile-time wiring: whether a service, listener, route, mapping or class exists, or which one. */
    public const WHY_WIRING = 'wiring';

    /** Security control (who is signed in, locked out or kept; GDPR; access). */
    public const WHY_SECURITY = 'security';

    /** Data minimisation of what is stored about a session client (a security control). */
    public const WHY_PRIVACY = 'privacy';

    /** Resource limit, timeout or throttle. */
    public const WHY_LIMIT = 'limit';

    /** Root key needed before the database. */
    public const WHY_SECRET = 'secret';

    /** UI value kept env-only for now (owner question). */
    public const WHY_UI = 'ui';

    /**
     * Every setting: type, default, secret, env_only, source, configuration path and the class of the setting.
     *
     * @var array<string, array{type: string, default: array<mixed>|bool|int|string|null, secret: bool, env_only: bool, source: string, config: string, why: string}>
     */
    public const SETTINGS = [
        // Runtime setting (REQ-RUNTIME-004): from the profile configuration or, when the host opts in, the database.
        'online_threshold' => ['type' => 'int', 'default' => 300, 'secret' => false, 'env_only' => false, 'source' => self::SOURCE_PORT, 'config' => 'profiles.*.last_activity.online_threshold', 'why' => self::WHY_DISPLAY],

        // Env-only (rule 6): read when the container is built, never from the database.
        'default_profile'                                          => ['type' => 'string', 'default' => 'default', 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'default_profile', 'why' => self::WHY_WIRING],
        'profiles.*.user_class'                                    => ['type' => 'string', 'default' => null, 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'profiles.*.user_class', 'why' => self::WHY_WIRING],
        'profiles.*.account_status.enabled'                        => ['type' => 'bool', 'default' => true, 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'profiles.*.account_status.enabled', 'why' => self::WHY_SECURITY],
        'profiles.*.account_status.field'                          => ['type' => 'string', 'default' => 'enabled', 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'profiles.*.account_status.field', 'why' => self::WHY_WIRING],
        'profiles.*.account_status.invalidate_sessions_on_disable' => ['type' => 'bool', 'default' => false, 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'profiles.*.account_status.invalidate_sessions_on_disable', 'why' => self::WHY_SECURITY],
        'profiles.*.last_activity.enabled'                         => ['type' => 'bool', 'default' => false, 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'profiles.*.last_activity.enabled', 'why' => self::WHY_WIRING],
        'profiles.*.last_activity.field'                           => ['type' => 'string', 'default' => 'lastActivityAt', 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'profiles.*.last_activity.field', 'why' => self::WHY_WIRING],
        'profiles.*.last_activity.update_throttle'                 => ['type' => 'int', 'default' => 30, 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'profiles.*.last_activity.update_throttle', 'why' => self::WHY_LIMIT],
        'profiles.*.account_pause.enabled'                         => ['type' => 'bool', 'default' => false, 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'profiles.*.account_pause.enabled', 'why' => self::WHY_SECURITY],
        'profiles.*.account_pause.durations'                       => ['type' => 'list', 'default' => [], 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'profiles.*.account_pause.durations', 'why' => self::WHY_SECURITY],
        'profiles.*.account_pause.allowed_routes'                  => ['type' => 'list', 'default' => [], 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'profiles.*.account_pause.allowed_routes', 'why' => self::WHY_SECURITY],
        'profiles.*.account_pause.redirect_route'                  => ['type' => 'string', 'default' => 'nowo_user_kit_account_pause_resume', 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'profiles.*.account_pause.redirect_route', 'why' => self::WHY_WIRING],
        'profiles.*.account_pause.api_path_prefixes'               => ['type' => 'list', 'default' => [], 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'profiles.*.account_pause.api_path_prefixes', 'why' => self::WHY_SECURITY],
        'profiles.*.account_pause.block_sign_in'                   => ['type' => 'bool', 'default' => false, 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'profiles.*.account_pause.block_sign_in', 'why' => self::WHY_SECURITY],
        'profiles.*.account_pause.lazy_end'                        => ['type' => 'bool', 'default' => true, 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'profiles.*.account_pause.lazy_end', 'why' => self::WHY_SECURITY],
        'twig'                                                     => ['type' => 'bool', 'default' => true, 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'twig', 'why' => self::WHY_WIRING],
        'conflict_response.status'                                 => ['type' => 'enum', 'default' => null, 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'conflict_response.status', 'why' => self::WHY_SECURITY],
        'conflict_response.retry_after'                            => ['type' => 'int', 'default' => null, 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'conflict_response.retry_after', 'why' => self::WHY_LIMIT],
        'conflict_response.platform_answer'                        => ['type' => 'enum', 'default' => null, 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'conflict_response.platform_answer', 'why' => self::WHY_SECURITY],
        'personal_data.enabled'                                    => ['type' => 'bool', 'default' => false, 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'personal_data.enabled', 'why' => self::WHY_SECURITY],
        'personal_data.schema'                                     => ['type' => 'string', 'default' => 'nowo-user-kit/personal-data', 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'personal_data.schema', 'why' => self::WHY_SECURITY],
        'personal_data.version'                                    => ['type' => 'int', 'default' => 1, 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'personal_data.version', 'why' => self::WHY_SECURITY],
        'personal_data.builtin_providers'                          => ['type' => 'bool', 'default' => true, 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'personal_data.builtin_providers', 'why' => self::WHY_SECURITY],
        'personal_data.builtin_erasers'                            => ['type' => 'bool', 'default' => true, 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'personal_data.builtin_erasers', 'why' => self::WHY_SECURITY],
        'sessions.enabled'                                         => ['type' => 'bool', 'default' => false, 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'sessions.enabled', 'why' => self::WHY_WIRING],
        'sessions.hash_secret'                                     => ['type' => 'string', 'default' => '%kernel.secret%', 'secret' => true, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'sessions.hash_secret', 'why' => self::WHY_SECRET],
        'sessions.idle_lifetime'                                   => ['type' => 'int', 'default' => 86400, 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'sessions.idle_lifetime', 'why' => self::WHY_LIMIT],
        'sessions.touch_interval'                                  => ['type' => 'int', 'default' => 300, 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'sessions.touch_interval', 'why' => self::WHY_LIMIT],
        'sessions.remember_me_cookies'                             => ['type' => 'list', 'default' => [], 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'sessions.remember_me_cookies', 'why' => self::WHY_SECURITY],
        'sessions.flash'                                           => ['type' => 'bool', 'default' => true, 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'sessions.flash', 'why' => self::WHY_UI],
        'sessions.remember_me_epoch.enabled'                       => ['type' => 'bool', 'default' => false, 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'sessions.remember_me_epoch.enabled', 'why' => self::WHY_SECURITY],
        'sessions.remember_me_epoch.store'                         => ['type' => 'string', 'default' => null, 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'sessions.remember_me_epoch.store', 'why' => self::WHY_WIRING],
        'sessions.early_check.json_response'                       => ['type' => 'bool', 'default' => false, 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'sessions.early_check.json_response', 'why' => self::WHY_SECURITY],
        'sessions.purge.revoked_retention'                         => ['type' => 'int', 'default' => null, 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'sessions.purge.revoked_retention', 'why' => self::WHY_LIMIT],
        'sessions.owner.resolver'                                  => ['type' => 'string', 'default' => null, 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'sessions.owner.resolver', 'why' => self::WHY_WIRING],
        'sessions.owner.on_unresolved'                             => ['type' => 'enum', 'default' => 'log', 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'sessions.owner.on_unresolved', 'why' => self::WHY_SECURITY],
        'sessions.user_removal.delete_sessions'                    => ['type' => 'bool', 'default' => false, 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'sessions.user_removal.delete_sessions', 'why' => self::WHY_SECURITY],
        'sessions.revocation.store'                                => ['type' => 'enum', 'default' => 'database', 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'sessions.revocation.store', 'why' => self::WHY_SECURITY],
        'sessions.revocation.cache_pool'                           => ['type' => 'string', 'default' => null, 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'sessions.revocation.cache_pool', 'why' => self::WHY_WIRING],
        'sessions.client.user_agent'                               => ['type' => 'enum', 'default' => 'label', 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'sessions.client.user_agent', 'why' => self::WHY_PRIVACY],
        'sessions.client.ip'                                       => ['type' => 'enum', 'default' => 'truncate', 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'sessions.client.ip', 'why' => self::WHY_PRIVACY],
        'sessions.client.ipv4_prefix'                              => ['type' => 'enum', 'default' => 24, 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'sessions.client.ipv4_prefix', 'why' => self::WHY_PRIVACY],
        'sessions.client.ipv6_prefix'                              => ['type' => 'enum', 'default' => 48, 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'sessions.client.ipv6_prefix', 'why' => self::WHY_PRIVACY],
        'sessions.client.device_id_resolver'                       => ['type' => 'string', 'default' => null, 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'sessions.client.device_id_resolver', 'why' => self::WHY_WIRING],
        'sessions.client.context_attributes'                       => ['type' => 'list', 'default' => [], 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'sessions.client.context_attributes', 'why' => self::WHY_WIRING],
        'sessions.limit.max_sessions'                              => ['type' => 'int', 'default' => null, 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'sessions.limit.max_sessions', 'why' => self::WHY_LIMIT],
        'sessions.limit.policy'                                    => ['type' => 'enum', 'default' => 'evict_oldest', 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'sessions.limit.policy', 'why' => self::WHY_SECURITY],
        'sessions.limit.max_trusted_devices'                       => ['type' => 'int', 'default' => null, 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'sessions.limit.max_trusted_devices', 'why' => self::WHY_LIMIT],
        'sessions.limit.resolver'                                  => ['type' => 'string', 'default' => null, 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'sessions.limit.resolver', 'why' => self::WHY_WIRING],
        'sessions.password_change.revoke_sessions'                 => ['type' => 'bool', 'default' => true, 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'sessions.password_change.revoke_sessions', 'why' => self::WHY_SECURITY],
        'sessions.password_change.field'                           => ['type' => 'string', 'default' => 'password', 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'sessions.password_change.field', 'why' => self::WHY_WIRING],
        'sessions.doctrine.table_prefix'                           => ['type' => 'string', 'default' => '', 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'sessions.doctrine.table_prefix', 'why' => self::WHY_WIRING],
        'sessions.doctrine.entity_manager'                         => ['type' => 'string', 'default' => null, 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'sessions.doctrine.entity_manager', 'why' => self::WHY_WIRING],
        'sessions.doctrine.exact_owner_collation'                  => ['type' => 'bool', 'default' => false, 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'sessions.doctrine.exact_owner_collation', 'why' => self::WHY_WIRING],
        'sessions.web_ui.enabled'                                  => ['type' => 'bool', 'default' => false, 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'sessions.web_ui.enabled', 'why' => self::WHY_WIRING],
        'sessions.web_ui.path_prefix'                              => ['type' => 'string', 'default' => '/account/sessions', 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'sessions.web_ui.path_prefix', 'why' => self::WHY_WIRING],
        'sessions.web_ui.admin'                                    => ['type' => 'bool', 'default' => true, 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'sessions.web_ui.admin', 'why' => self::WHY_WIRING],
        'sessions.web_ui.admin_path_prefix'                        => ['type' => 'string', 'default' => '/admin/user-sessions', 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'sessions.web_ui.admin_path_prefix', 'why' => self::WHY_WIRING],
        'sessions.web_ui.layout_template'                          => ['type' => 'string', 'default' => null, 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'sessions.web_ui.layout_template', 'why' => self::WHY_WIRING],
        'sessions.web_ui.templates.index'                          => ['type' => 'string', 'default' => null, 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'sessions.web_ui.templates.index', 'why' => self::WHY_WIRING],
        'sessions.web_ui.templates.admin'                          => ['type' => 'string', 'default' => null, 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'sessions.web_ui.templates.admin', 'why' => self::WHY_WIRING],
        'sessions.security.access_roles'                           => ['type' => 'list', 'default' => [], 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'sessions.security.access_roles', 'why' => self::WHY_SECURITY],
        'sessions.security.manage_roles'                           => ['type' => 'list', 'default' => [], 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'sessions.security.manage_roles', 'why' => self::WHY_SECURITY],
        'sessions.security.access_checker'                         => ['type' => 'string', 'default' => null, 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'sessions.security.access_checker', 'why' => self::WHY_SECURITY],
        'sessions.security.allow_unauthenticated'                  => ['type' => 'bool', 'default' => false, 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'sessions.security.allow_unauthenticated', 'why' => self::WHY_SECURITY],
        'owner_images.enabled'                                     => ['type' => 'bool', 'default' => false, 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'owner_images.enabled', 'why' => self::WHY_WIRING],
        'owner_images.kinds.*.subject'                             => ['type' => 'enum', 'default' => 'other', 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'owner_images.kinds.*.subject', 'why' => self::WHY_WIRING],
        'owner_images.kinds.*.read'                                => ['type' => 'enum', 'default' => 'authenticated', 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'owner_images.kinds.*.read', 'why' => self::WHY_WIRING],
        'owner_images.kinds.*.shape'                               => ['type' => 'enum', 'default' => 'square', 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'owner_images.kinds.*.shape', 'why' => self::WHY_WIRING],
        'owner_images.kinds.*.pointer.entity'                      => ['type' => 'string', 'default' => null, 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'owner_images.kinds.*.pointer.entity', 'why' => self::WHY_WIRING],
        'owner_images.kinds.*.pointer.field'                       => ['type' => 'string', 'default' => null, 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'owner_images.kinds.*.pointer.field', 'why' => self::WHY_WIRING],
        'owner_images.kinds.*.pointer.subject_field'               => ['type' => 'string', 'default' => null, 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'owner_images.kinds.*.pointer.subject_field', 'why' => self::WHY_WIRING],
        'owner_images.user_class'                                  => ['type' => 'string', 'default' => null, 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'owner_images.user_class', 'why' => self::WHY_WIRING],
        'owner_images.avatar_kind'                                 => ['type' => 'string', 'default' => 'avatar', 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'owner_images.avatar_kind', 'why' => self::WHY_WIRING],
        'owner_images.access'                                      => ['type' => 'string', 'default' => null, 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'owner_images.access', 'why' => self::WHY_WIRING],
        'owner_images.pointer_store'                               => ['type' => 'string', 'default' => null, 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'owner_images.pointer_store', 'why' => self::WHY_WIRING],
        'owner_images.audit.enabled'                               => ['type' => 'bool', 'default' => false, 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'owner_images.audit.enabled', 'why' => self::WHY_WIRING],
        'owner_images.audit.user_id_field'                         => ['type' => 'string', 'default' => null, 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'owner_images.audit.user_id_field', 'why' => self::WHY_WIRING],
        'owner_images.audit.actions.uploaded'                      => ['type' => 'string', 'default' => 'owner_image.uploaded', 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'owner_images.audit.actions.uploaded', 'why' => self::WHY_WIRING],
        'owner_images.audit.actions.replaced'                      => ['type' => 'string', 'default' => 'owner_image.replaced', 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'owner_images.audit.actions.replaced', 'why' => self::WHY_WIRING],
        'owner_images.audit.actions.removed'                       => ['type' => 'string', 'default' => 'owner_image.removed', 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'owner_images.audit.actions.removed', 'why' => self::WHY_WIRING],
        'owner_images.audit.kinds.*.uploaded'                      => ['type' => 'string', 'default' => null, 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'owner_images.audit.kinds.*.uploaded', 'why' => self::WHY_WIRING],
        'owner_images.audit.kinds.*.replaced'                      => ['type' => 'string', 'default' => null, 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'owner_images.audit.kinds.*.replaced', 'why' => self::WHY_WIRING],
        'owner_images.audit.kinds.*.removed'                       => ['type' => 'string', 'default' => null, 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'owner_images.audit.kinds.*.removed', 'why' => self::WHY_WIRING],
        'owner_images.storage'                                     => ['type' => 'string', 'default' => null, 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'owner_images.storage', 'why' => self::WHY_WIRING],
        'owner_images.doctrine.entity_manager'                     => ['type' => 'string', 'default' => null, 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'owner_images.doctrine.entity_manager', 'why' => self::WHY_WIRING],
        'owner_images.twig.sizes'                                  => ['type' => 'map', 'default' => [], 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'owner_images.twig.sizes', 'why' => self::WHY_UI],
        'account_pause_ui.enabled'                                 => ['type' => 'bool', 'default' => false, 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'account_pause_ui.enabled', 'why' => self::WHY_WIRING],
        'account_pause_ui.path'                                    => ['type' => 'string', 'default' => '/account/pause', 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'account_pause_ui.path', 'why' => self::WHY_WIRING],
        'account_pause_ui.require_recent_auth'                     => ['type' => 'bool', 'default' => false, 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'account_pause_ui.require_recent_auth', 'why' => self::WHY_SECURITY],
        'account_pause_ui.after_resume_path'                       => ['type' => 'string', 'default' => '/', 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'account_pause_ui.after_resume_path', 'why' => self::WHY_WIRING],
        'account_pause_ui.cancel_path'                             => ['type' => 'string', 'default' => null, 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'account_pause_ui.cancel_path', 'why' => self::WHY_WIRING],
        'account_pause_ui.layout_template'                         => ['type' => 'string', 'default' => null, 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'account_pause_ui.layout_template', 'why' => self::WHY_WIRING],
        'account_pause_ui.templates.pause'                         => ['type' => 'string', 'default' => null, 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'account_pause_ui.templates.pause', 'why' => self::WHY_WIRING],
        'account_pause_ui.templates.resume'                        => ['type' => 'string', 'default' => null, 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'account_pause_ui.templates.resume', 'why' => self::WHY_WIRING],
        'runtime_settings.source'                                  => ['type' => 'enum', 'default' => 'config', 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'runtime_settings.source', 'why' => self::WHY_WIRING],
    ];

    /**
     * Every declared setting.
     *
     * @return array<string, array{type: string, default: array<mixed>|bool|int|string|null, secret: bool, env_only: bool, source: string, config: string, why: string}>
     */
    public static function settings(): array
    {
        return self::SETTINGS;
    }

    /**
     * Keys (Instance Settings field names) of the settings the port serves.
     *
     * @return list<string>
     */
    public static function runtimeKeys(): array
    {
        $keys = [];
        foreach (self::SETTINGS as $key => $setting) {
            if ($setting['source'] === self::SOURCE_PORT) {
                $keys[] = $key;
            }
        }

        return $keys;
    }
}
