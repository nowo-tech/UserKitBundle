# Configuration

All options live under the `nowo_user_kit` root key.

A commented default template ships at `src/Resources/config/packages/nowo_user_kit.yaml` in the bundle repository (and in the Symfony Flex recipe). Copy or adapt it as `config/packages/nowo_user_kit.yaml` in your application.

## Table of contents

- [Profiles](#profiles)
  - [Resolving profiles at runtime](#resolving-profiles-at-runtime)
- [Legacy flat configuration](#legacy-flat-configuration)
- [Doctrine mapping for the kit embeddables](#doctrine-mapping-for-the-kit-embeddables)
- [Conflict answer (conflict_response)](#conflict-answer-conflict_response)
- [Personal data (GDPR)](#personal-data-gdpr)
- [Session registry (sessions)](#session-registry-sessions)
  - [Keys](#keys)
  - [Example](#example)
  - [Tables](#tables)
  - [Routes and access control](#routes-and-access-control)
  - [FormKit profile](#formkit-profile)
- [Owner images (owner_images)](#owner-images-owner_images)
  - [Table](#table)
- [Account pause (account_pause)](#account-pause-account_pause)
  - [Pages (account_pause_ui)](#pages-account_pause_ui)
- [Runtime settings (REQ-RUNTIME-004)](#runtime-settings-req-runtime-004)
  - [Served by the port (may come from the database)](#served-by-the-port-may-come-from-the-database)
  - [Every setting](#every-setting)
  - [Serving it from the database](#serving-it-from-the-database)
- [AuthKit integration](#authkit-integration)
- [Translations](#translations)

## Profiles

Each **profile** maps a `user_class` to its own account-status and last-activity settings. Use multiple profiles when the application has more than one authenticated user entity (for example `App\Entity\User` and `App\Entity\Admin`).

| Key | Type | Default | Description |
| --- | --- | --- | --- |
| `default_profile` | string | first profile key | Profile used when no name is passed to `UserPresenceResolver::isOnline()` or Twig `user_is_online()`. |
| `profiles` | map | `default` | Named profile definitions (at least one required). |
| `runtime_settings.source` | enum | `config` | 1.26: where the [runtime settings](#runtime-settings-req-runtime-004) come from: `config` or `instance_settings` (env-only). |
| `twig` | bool | `true` | Register the `user_is_online` and `user_ui_html_attributes` Twig functions when Twig is installed. |
| `personal_data` | map | see [Personal data](#personal-data-gdpr) | GDPR export / erasure SPI (since 1.5.0, opt-in). |

Each profile supports:

| Key | Type | Default | Description |
| --- | --- | --- | --- |
| `user_class` | string | — | FQCN of the user entity for this profile (required; must be unique across profiles). |
| `account_status.enabled` | bool | `true` | Apply `AccountStatusUserChecker` to this profile (wired automatically into every security-enabled firewall; `false` on all profiles removes it). |
| `account_status.field` | string | `enabled` | Enabled flag property or accessor. |
| `account_status.invalidate_sessions_on_disable` | bool | `false` | Attach a Doctrine `postUpdate` entity listener on `user_class` that calls `SessionInvalidatorInterface` when the account is disabled. The default invalidator is a no-op; see [USAGE](USAGE.md#session-invalidation-on-disable). |
| `last_activity.enabled` | bool | `false` | Persist last activity on authenticated requests for this profile. |
| `last_activity.field` | string | `lastActivityAt` | Last-activity timestamp property. |
| `last_activity.online_threshold` | int | `300` | Seconds within which the user is considered online (min `1`). Since 1.26 it can be overridden at runtime, see [Runtime settings](#runtime-settings-req-runtime-004). |
| `last_activity.update_throttle` | int | `30` | Minimum seconds between DB writes (min `0`). |

Example with two profiles:

```yaml
nowo_user_kit:
    default_profile: app_user
    twig: true
    profiles:
        app_user:
            user_class: App\Entity\User
            account_status:
                enabled: true
                field: enabled
            last_activity:
                enabled: true
                online_threshold: 300
                update_throttle: 30
        admin:
            user_class: App\Entity\Admin
            account_status:
                enabled: true
                field: isActive
            last_activity:
                enabled: true
                field: lastSeenAt
                online_threshold: 60
                update_throttle: 15
```

### Resolving profiles at runtime

- **Automatic (recommended):** pass only the user object. The bundle resolves the profile from the entity class (O(1) lookup, with inheritance cache).
- **Explicit name:** pass a profile name as the second argument when thresholds or fields differ for the same property layout.

```php
$resolver->isOnline($user);              // profile from entity class
$resolver->isOnline($user, 'admin');     // force admin thresholds/fields
```

```twig
{{ user_is_online(user) }}
{{ user_is_online(admin, 'admin') }}
```

## Legacy flat configuration

The previous flat layout remains supported and is normalized internally to a single `default` profile:

```yaml
nowo_user_kit:
    user_class: App\Entity\User
    account_status:
        enabled: true
    last_activity:
        enabled: true
        online_threshold: 300
    twig: true
```

Prefer the `profiles` layout for new projects or when adding a second user entity.

## Doctrine mapping for the kit embeddables

The ready-made embeddables `Nowo\UserKitBundle\Model\UiPreferences` and `Nowo\UserKitBundle\Model\ProductTourProgress` (since 1.4.0) live outside your `src/Entity` mapping, so Doctrine needs a mapping entry for the kit model namespace:

```yaml
# config/packages/doctrine.yaml
doctrine:
    orm:
        mappings:
            NowoUserKitBundle:
                type: attribute
                is_bundle: false
                dir: '%kernel.project_dir%/vendor/nowo-tech/user-kit-bundle/src/Model'
                prefix: 'Nowo\UserKitBundle\Model'
```

DDD / XML-mapped hosts (1.15): register the shipped XML mapping instead (`type: xml`, `dir: '%kernel.project_dir%/vendor/nowo-tech/user-kit-bundle/src/Resources/config/doctrine/model'`, same prefix), never both; see [USAGE](USAGE.md#ddd-host-xml-mapping-of-the-embeddables-and-trait-fields).

Not needed when you only use the traits (`UiPreferencesTrait`, `ProductTourProgressTrait`) inside your own entity or embeddable. No other configuration key is involved: the preference columns are plain entity mapping. See [USAGE](USAGE.md#ui-preferences).

## Conflict answer (conflict_response)

Since **1.21.0** (REQ-RUNTIME-003 rule 6). How a UserKit lock conflict (`UserKitStorageFailure`: a deadlock, a lock
wait timeout, a serialization failure, a lock UserKit waits for) is answered on any route. See
[CONCURRENCY](CONCURRENCY.md).

| Key | Type | Default | Description |
| --- | --- | --- | --- |
| `conflict_response.status` | `409`, `503` or null | `null` | Status of the answer. Null: `nowo_transaction_doctrine.conflict_response.status` when `NowoTransactionDoctrineBundle` is registered, else 409. `503` keeps the status of 1.19–1.20 (and the `ServiceUnavailableHttpException` class). |
| `conflict_response.retry_after` | int ≥ 0 or null | `null` | `Retry-After` seconds of a `CONFLICT_001` answer. Null: `nowo_transaction_doctrine.conflict_response.retry_after` when the bundle is registered, else 1. |
| `conflict_response.platform_answer` | bool or null | `null` | `true`: answer with transaction-doctrine's platform conflict answer (JSON `{"error", "code", "message"}` or the "try again" page); `false`: your application's error rendering. Both always win. Null (auto): the platform answer only when `nowo_transaction_doctrine.conflict_response.map_transient_failures` is true; registering the bundle alone keeps your rendering. See the table in [CONCURRENCY](CONCURRENCY.md#host-options). |

By default your application renders the answer: UserKit replaces the failure by a `ConflictHttpException` (a
`ServiceUnavailableHttpException` at 503) with `Retry-After` and the code in the `X-Conflict-Code` header
(`CONFLICT_001` or `CONFLICT_002`), so your error pages and JSON error format keep their shapes.

```yaml
nowo_user_kit:
    conflict_response:
        status: 503        # keep the 1.20 status
        retry_after: 2
```

## Personal data (GDPR)

Since **1.5.0**. Opt-in; see [USAGE](USAGE.md#personal-data-export-and-erasure-gdpr).

| Key | Type | Default | Description |
| --- | --- | --- | --- |
| `personal_data.enabled` | bool | `false` | Register `PersonalDataExporter` and `PersonalDataEraser`, and autoconfigure `PersonalDataExportProviderInterface`, `PersonalDataEraserInterface` and `ErasureGuardInterface`. |
| `personal_data.schema` | string | `nowo-user-kit/personal-data` | `schema` key of the export document. |
| `personal_data.version` | int | `1` | `version` key of the export document (min `1`); bump it when your document shape changes. |
| `personal_data.builtin_providers` | bool | `true` | Register the `account_status`, `last_activity`, `ui_preferences` and `product_tour` sections. |
| `personal_data.builtin_erasers` | bool | `true` | Register the `last_activity`, `ui_preferences` and `product_tour` erasers. |

```yaml
nowo_user_kit:
    personal_data:
        enabled: true
        schema: 'acme-account-export'
        version: 2
```

## Session registry (sessions)

Since **1.9.0**. Opt-in (`sessions.enabled: false` by default: hosts that do not enable it get no listener, table,
route or page). See [USAGE](USAGE.md#session-registry-and-limits) and [UPGRADING](UPGRADING.md#to-190).

### Keys

| Key | Type | Default | Description |
| --- | --- | --- | --- |
| `sessions.enabled` | bool (literal) | `false` | Register the registry, its request / login / logout listeners, the purge command, the Doctrine mapping of `user_kit_session`. |
| `sessions.hash_secret` | string | `%kernel.secret%` | HMAC key of the stored session-id hashes (and of the `hash` IP mode). After a change each row is re-keyed on its session's next request. |
| `sessions.idle_lifetime` | int (s, ≥ 60) | `86400` | A session idle longer than this is expired: signed out on its next request and purged. Keep it ≥ `framework.session.gc_maxlifetime`. |
| `sessions.touch_interval` | int (s, ≥ 1, < `idle_lifetime`) | `300` | `last_seen_at` is written at most once per this many seconds per session (the time of the last write is kept in the session, so the requests in between cost no write). |
| `sessions.remember_me_cookies` | list | `[]` | **Extra** cookies removed from the request and cleared (path `/`) when a revoked session is signed out. The remember-me cookie of every firewall is read from the security configuration (name, path, domain, secure, SameSite; with a custom `remember_me.service`, the name from the firewall's authenticator, cleared by the handler) and needs no entry here; a cookie that cannot be resolved fails the compilation and must be listed here. |
| `sessions.remember_me_epoch.enabled` | bool (literal) | `false` | Since 1.10. `revokeAll()` / `revokeOthers()` move the user's epoch to now and every remember-me cookie issued before it is refused (built-in signature and persistent handlers of every firewall; custom `remember_me.service` handlers are left alone). The kept session gets a fresh cookie on the same response. |
| `sessions.remember_me_epoch.store` | service id \| null | `null` | Service implementing `Sessions\Epoch\SessionEpochStoreInterface`; `null` = the bundle table `user_kit_session_epoch` (mapped only then). |
| `sessions.early_check.json_response` | bool (literal) | `false` | Since 1.10. XHR / `Accept: application/json` requests of a revoked, missing or idle session get `401 {"error":"session_signed_out"}` from the early check instead of going on as a guest. |
| `sessions.purge.revoked_retention` | int (s, ≥ 0) \| null | `null` | Since 1.10. Revoked rows are kept this long after their revocation by the purge (shorter or longer than live rows); `null` = the live-row rule. |
| `sessions.owner.resolver` | service id \| null | `null` | Since 1.14. Service implementing `Sessions\Owner\SessionOwnerResolverInterface`; `null` = Doctrine root class + id, else class + user identifier. The security user and the entity the Doctrine listeners see must resolve to the same owner. |
| `sessions.owner.on_unresolved` | `log` \| `exception` | `log` | Since 1.14. A revocation (`revoke*`, `forgetUser`, `password_change`, `user_removal`, account disabled) for a user without owner logs a warning, or throws `UnresolvedSessionOwnerException`. |
| `sessions.user_removal.delete_sessions` | bool (literal) | `false` | Since 1.10. After a Doctrine removal of a profile user, revoke and delete its rows and epoch (the table has no foreign key). |
| `sessions.flash` | bool | `true` | Add a `warning` flash ("You were signed out because…", `sessions.signed_out.<reason>`) to the signed-out browser. |
| `sessions.revocation.store` | `database` \| `cache` | `database` | Where each signed-in request checks its revocation. `database`: one indexed lookup of its row; works with any session handler and any number of servers; a missing row fails closed. `cache`: a marker in `cache_pool`, no query per request; the pool **must be shared by every web server** (Redis, Memcached, PDO…); a lost marker is caught by the throttled touch, so `touch_interval` is the worst-case revocation delay. |
| `sessions.revocation.cache_pool` | service id \| null | `null` | PSR-6 pool of the `cache` store. **Required** with `store: cache`; per-server adapters (filesystem — `cache.app` by default —, array, APCu, PHP files, null) are refused at compile time, also behind `TagAwareAdapter` / `ProxyAdapter` / `TraceableAdapter` / `ChainAdapter` when every tier is per-server. Unknown classes (custom pools, factories) are accepted: the check is a guard, not a proof. |
| `sessions.client.user_agent` | `label` \| `none` | `label` | `label` keeps the browser and OS **names** only (no versions, no raw user agent). |
| `sessions.client.ip` | `truncate` \| `hash` \| `none` | `truncate` | `truncate` keeps the network (`203.0.113.0/24`, `2001:db8:85a3::/48`); `hash` keeps `h:` + 16 hex of an HMAC of that network (not shown in the pages); `none` keeps nothing. |
| `sessions.client.ipv4_prefix` | `8` \| `16` \| `24` | `24` | Network kept for IPv4. |
| `sessions.client.ipv6_prefix` | `8` … `64` (multiple of 8) | `48` | Network kept for IPv6. |
| `sessions.client.device_id_resolver` | service id \| null | `null` | Service implementing `Sessions\Client\DeviceIdProviderInterface` (1.15; or the deprecated `DeviceIdResolverInterface`): device id stored per session; enables `UserSessionManager::revokeDevice()`. |
| `sessions.client.context_attributes` | list of strings | `[]` | Since 1.16. Request attribute names (exact) a `DeviceIdProviderInterface` receives with their raw value, objects included, through `DeviceContext::attribute()` (e.g. `_device` from DeviceIntelligence). Nothing is copied unless named. Entries must be strings. The values never show in a dump of the context. |
| `sessions.limit.max_sessions` | int ≥ 1 \| null | `null` | Live sessions a user may hold at once (`null` = unlimited). |
| `sessions.limit.policy` | `evict_oldest` \| `reject_new` | `evict_oldest` | Over the limit: sign the least recently active sessions out, or refuse the sign-in (authentication failure on the login form). |
| `sessions.limit.max_trusted_devices` | int ≥ 0 \| null | `null` | Since 1.10. Trusted devices a user may keep; **not enforced** by the bundle (no trusted-device store): carried in `SessionLimit` for the host. |
| `sessions.limit.resolver` | service id \| null | `null` | Service implementing `Sessions\Limit\SessionLimitResolverInterface` (per-user limits: roles, plans, organizations…); replaces `max_sessions` / `policy` / `max_trusted_devices`. |
| `sessions.password_change.revoke_sessions` | bool | `true` | When the password field of a profile user changes, sign out its other sessions (the session that changed it stays). |
| `sessions.password_change.field` | string | `password` | Mapped password field of the profile user classes. |
| `sessions.doctrine.table_prefix` | string `[A-Za-z0-9_]{0,32}` | `''` | Prefix of the bundle table **and** index names (REQ-ORM-002). |
| `sessions.doctrine.entity_manager` | string \| null | `null` | Entity manager that maps the registry (`null` = the default one). |
| `sessions.doctrine.exact_owner_collation` | bool | `false` | Since 1.17. The owner columns (`user_type`, `user_id`) already carry a **binary NO PAD** collation (the `ALTER` of [UPGRADING](UPGRADING.md#to-1161-owner-columns-of-the-session-registry-look-alike-owners)), so the SQL owner match is byte-exact: the session list skips its candidate scan and costs **one query instead of two** (a signed-in "My sessions" request: two registry queries instead of three). The PHP `===` re-check still runs, so a host that turns it on while the column folds finds no session (the user is signed out) instead of a look-alike's — fail closed. Safe to leave off; check the collation first, see [UPGRADING](UPGRADING.md#to-1170-sessionsdoctrineexact_owner_collation-optional-one-query-less-per-session-list). |
| `sessions.web_ui.enabled` | bool (literal) | `false` | Register the "My sessions" and administration pages (needs Twig, UiKit, FormKit and form CSRF; the container refuses to compile otherwise). |
| `sessions.web_ui.path_prefix` | path | `/account/sessions` | "My sessions" (`nowo_user_kit_sessions*` routes). |
| `sessions.web_ui.admin` | bool (literal) | `true` | Register the administration page of a user's sessions. |
| `sessions.web_ui.admin_path_prefix` | path | `/admin/user-sessions` | Administration routes (`nowo_user_kit_sessions_admin*`); must differ from `path_prefix`. |
| `sessions.web_ui.layout_template` | string \| null | `null` | Layout the pages extend (`null` = `nowo_ui_kit.layouts.admin`). |
| `sessions.web_ui.templates.index` / `.admin` | string \| null | `null` | Per-page template override (see [TEMPLATES](TEMPLATES.md)). |
| `sessions.security.access_roles` | list | `['ROLE_USER']` | Roles that open "My sessions" (any of them). Must not be empty (P1) unless `access_checker` is set or `allow_unauthenticated` is true. |
| `sessions.security.manage_roles` | list | `['ROLE_ADMIN']` | Roles that open the administration page for **any** user (any of them). Same non-empty rule. |
| `sessions.security.access_checker` | service id \| null | `null` | Service implementing `Sessions\Security\SessionsAccessCheckerInterface` (`canAccessOwn()`, `canManage(actor, subject)`) — e.g. "managers may not act on administrators". |
| `sessions.security.allow_unauthenticated` | bool (literal) | `false` | DEV / DEMO only: skip the role checks. Refused at compile time unless `kernel.debug` is true. Both pages still need a signed-in user. |

Invalid values fail the container compilation with the path and the allowed values (REQ-SF-006); environment
placeholders are refused for the literal switches.

### Example

```yaml
# config/packages/nowo_user_kit.yaml
nowo_user_kit:
    user_class: App\Entity\User
    sessions:
        enabled: true
        idle_lifetime: 86400          # >= framework.session.gc_maxlifetime
        limit:
            max_sessions: 5
            policy: evict_oldest      # or reject_new
        client:
            ip: truncate              # truncate | hash | none
        doctrine:
            table_prefix: 'app_'      # → app_user_kit_session
            exact_owner_collation: false  # true only after the binary NO PAD ALTER (UPGRADING)
        web_ui:
            enabled: true
            path_prefix: /account/sessions
            admin_path_prefix: /admin/user-sessions
        security:
            access_roles: [ROLE_USER]
            manage_roles: [ROLE_ADMIN]
```

### Tables

One table, `user_kit_session` (prefixed: `<table_prefix>user_kit_session`, indexes and unique constraints prefixed
too): `id`, `public_id` (32 hex, used in URLs), `user_type` / `user_id` (owner: Doctrine root class + identifier),
`session_hash` (HMAC-SHA256 of the session id — the id itself is never stored), `browser`, `os`, `ip`, `device_id`,
`created_at`, `last_seen_at`, `revoked_at`, `revoked_reason`; one row per (session, owner), unique on
`session_hash` + `user_type` + `user_id`. Create it with Doctrine Migrations
(`doctrine:migrations:diff` after enabling the feature) or MigrationsKit; see [UPGRADING](UPGRADING.md#to-190).

With `remember_me_epoch.enabled` and no custom `store`, a second table `user_kit_session_epoch` (`id`, `user_type`,
`user_id`, `epoch_at`; unique on the owner) is mapped; see [UPGRADING](UPGRADING.md#to-1130).

### Routes and access control

The routes are **opt-in** (REQ-SF-004 rule 7): they are never loaded by the host's `routing.controllers` import, only by
the bundle route loader:

```yaml
# config/routes/nowo_user_kit_sessions.yaml
nowo_user_kit_sessions:
    resource: .
    type: nowo_user_kit_sessions
```

| Route | Method | Path |
| --- | --- | --- |
| `nowo_user_kit_sessions` | GET | `{path_prefix}` |
| `nowo_user_kit_sessions_revoke` | POST | `{path_prefix}/{id}/revoke` |
| `nowo_user_kit_sessions_revoke_others` | POST | `{path_prefix}/revoke-others` |
| `nowo_user_kit_sessions_admin` | GET | `{admin_path_prefix}/{profile}/{user}` |
| `nowo_user_kit_sessions_admin_revoke` | POST | `{admin_path_prefix}/{profile}/{user}/{id}/revoke` |
| `nowo_user_kit_sessions_admin_revoke_all` | POST | `{admin_path_prefix}/{profile}/{user}/revoke-all` |

`{profile}` is a UserKit profile name and `{user}` the Doctrine identifier of that profile's user class (use the Twig
helper `user_kit_sessions_admin_path(user)` to link to it). Protect both prefixes in the host firewall as well (layer 1
of REQ-UI-002):

```yaml
# config/packages/security.yaml
security:
    access_control:
        - { path: ^/account/sessions, roles: ROLE_USER }
        - { path: ^/admin/user-sessions, roles: ROLE_ADMIN }
```

### FormKit profile

The page actions are FormKit CSRF-only forms themed through the FormKit profile `nowo_form_kit.profiles.user_kit`,
prepended by the bundle (translation domain `NowoUserKitBundle`). Define that profile in your `nowo_form_kit`
configuration to override it; the bundle then keeps yours.

## Owner images (owner_images)

Since 1.18. Off by default. See [USAGE](USAGE.md#owner-images-profile-pictures-organization-logos).

```yaml
nowo_user_kit:
    owner_images:
        enabled: false               # true: register the service, Twig helpers, form type and GDPR hooks
        kinds:                       # name (1-16 chars [a-z0-9_], also the StorageKit context type) => options
            avatar: { subject: user, read: authenticated, shape: circle }   # the default when kinds is omitted
            # org_logo: { subject: other, read: public, shape: square }
            # 1.20, with pointer_store: column:
            # avatar: { subject: user, pointer: { entity: App\Entity\User, field: avatarFileUuid, subject_field: uuid } }
        user_class: null             # class whose identifier is the subject id (null: the user_class of the only profile)
        avatar_kind: avatar          # kind shown by user_avatar() (a "user" kind)
        access: null                 # service id of your OwnerImageAccessInterface (null: DefaultOwnerImageAccess)
        pointer_store: null          # service id of your OwnerImagePointerStoreInterface (null: table user_kit_owner_image;
                                     # 1.20 "column": a column of the owner's row, set kinds.*.pointer)
        audit:                       # 1.20: AuditKit action log rows (needs nowo-tech/audit-kit-bundle); "audit: true" enables it
            enabled: false
            user_id_field: null      # action log of user relations only: user field holding the subject id (e.g. uuid)
            actions: { uploaded: owner_image.uploaded, replaced: owner_image.replaced, removed: owner_image.removed }
            kinds: {}                # per kind, over "actions", e.g. avatar: { removed: account.avatar_removed }
        storage: null                # service id of your OwnerImageStorageInterface (null: StorageKitBundle 1.6+)
        doctrine:
            entity_manager: null     # manager that maps user_kit_owner_image (null: the default one)
        twig:
            sizes: { xs: 24, sm: 30, md: 36, lg: 56 }   # named display sizes in CSS px ("md" is the fallback)
```

| Key | Default | Notes |
| --- | --- | --- |
| `kinds.*.subject` | `other` | `user`: the subject id is a user's id. The default access lets each user change their own image, and the GDPR hooks cover it. `other`: your access service decides. |
| `kinds.*.read` | `authenticated` | Who may see the image through the storage's download route: `public` (anonymous too), `authenticated` or `host` (your access service). |
| `kinds.*.shape` | `square` | Crop frame of the form field (`circle` / `square`). The stored image is always a square. |
| `user_class` | `null` | The user class (or interface) whose Doctrine identifier, else user identifier, is the subject id of its users. `null`: the `user_class` of the only profile; with several profiles, nobody, so set it. Users of any other class get no subject id unless they implement `OwnerImageSubjectInterface` (ids unique across your user classes, e.g. `admin:42`): two classes sharing an id never share an image. An unknown class fails the container build. |
| `kinds.*.pointer` | none | 1.20, only with `pointer_store: column`, and then required for every kind. `entity`: the root Doctrine entity that holds the column. `field`: its nullable string field for the image id. `subject_field`: its field that holds the subject id; `null` means the single identifier. The class and properties are checked at build time (on an attribute-mapped entity they must be `#[ORM\Column]`), and the Doctrine mapping is checked when the store runs. Two kinds cannot share a column. |
| `pointer_store` | `null` | A service id, or `column` (1.20) for `ColumnOwnerImagePointerStore`. |
| `audit.enabled` | `false` | 1.20. Needs `nowo-tech/audit-kit-bundle` 1.15+ with `nowo_audit_kit.action_log.entity_class` and `nowo_audit_kit.action_log.flush_mode: isolated`, or the container does not compile. |
| `audit.user_id_field` | `null` | For an action log of user relations (`AbstractActionLog`) whose users' subject ids are not their identifiers: the field of the action log's user class that holds them. Required when the user class implements `OwnerImageSubjectInterface`. Ignored for an id log (`AbstractIdActionLog`), which stores subject ids as they are. |
| `audit.actions`, `audit.kinds` | see above | Actions of the rows; `{kind}` is replaced by the kind name. Each one must be 1–48 characters `[A-Za-z0-9_.:-]` (AuditKit's `action` column). |
| `storage` | `null` | Without it, `nowo-tech/storage-kit-bundle` 1.6+ must be installed, or the container does not compile. Image limits are StorageKit's `upload.square.max_bytes` (2 MiB), `upload.square.max_pixels` (16 MP), `upload.square.size` (256 px) and `upload.max_pixels`. PHP GD must encode WebP, else uploads are refused with `off`. |

### Table

With the default pointer store, the bundle prepends the attribute mapping of `Nowo\UserKitBundle\OwnerImage\Entity\OwnerImagePointer`.
The table is `user_kit_owner_image`: `id`, `kind`, `subject_id`, `file_id`, `updated_at`, with a unique key on
(`kind`, `subject_id`). Create it with a migration (`doctrine:migrations:diff`). On MySQL / MariaDB, `kind` and
`subject_id` get a binary collation (house rule LQ). With your own `pointer_store` or `pointer_store: column`, nothing is
mapped.

## Account pause (account_pause)

Since **1.25.0**, opt-in per profile. The account owner pauses their own account. Every session is revoked, the owner
can still sign in, and until the pause ends or the owner resumes only the allowed routes answer. Usage, events and the
host checklist are in [Usage](USAGE.md#account-pause-1250).

```yaml
nowo_user_kit:
    sessions:
        enabled: true                   # or alias your own SessionInvalidatorInterface
        remember_me_epoch:
            enabled: true               # required when a firewall uses remember_me
    profiles:
        default:
            user_class: App\Entity\User  # implements PausableAccountInterface (PausableAccountTrait)
            account_pause:
                enabled: true
                durations: [7, 30, 90]
                allowed_routes: [app_account_delete, app_legal]
```

| Key | Default | Meaning |
| --- | --- | --- |
| `enabled` | `false` | Enable the pause for this profile |
| `durations` | `[7, 30, 90]` | Lengths offered, in days: from 1 to 3650, unique, at least one. A pause ends exactly `days × 24 h` later (UTC) |
| `allowed_routes` | `[]` | Extra routes a paused account may reach. Always allowed: the bundle's pause pages, `redirect_route`, the framework routes `_wdt`, `_wdt_stylesheet`, `_preview_error`, `_profiler*` and the firewall's `_logout_<firewall>` (an exact list: other `_…` routes such as API Platform's `_api_*` are gated), and controllers marked `#[AllowedWhilePaused]` |
| `redirect_route` | `nowo_user_kit_account_pause_resume` | Where a blocked HTML request goes (303). Without the bundle pages, name a route of yours |
| `api_path_prefixes` | `['/api/']` | Paths answered with a 403 `application/problem+json` (code `PAUSE_001`). Requests that accept or send JSON get the same answer. Each prefix must start with `/` |
| `block_sign_in` | `false` | Refuse sign-in while paused (`AccountPausedAuthException`, message key `account_pause.sign_in_blocked`), checked only after the credentials are verified: a wrong password gets the generic answer. Needs `account_status.enabled` |
| `lazy_end` | `true` | Clear the columns of an ended pause on the account's first request after the end (one `AccountPauseEndedEvent`) |

The container build fails in these cases:

- The pause is enabled with neither the session registry nor an invalidator of your own (the default invalidator is a
  no-op).
- A firewall uses `remember_me` and the remember-me epoch is off (`sessions.remember_me_epoch.enabled: false`): its
  cookies would sign the paused account back in.
- `block_sign_in` is set without `account_status`.
- `account_pause_ui.require_recent_auth` is set without a `RecentAuthenticationCheckerInterface` service.

The switches must be literal booleans, not `%env()%` values.

### Pages (account_pause_ui)

| Key | Default | Meaning |
| --- | --- | --- |
| `enabled` | `false` | Register "Pause my account" and the resume page. Needs Twig, UiKit, FormKit and form CSRF |
| `path` | `/account/pause` | URL of "Pause my account". The resume page is `<path>/resume`. It must be inside a stateful firewall |
| `require_recent_auth` | `false` | Ask your `RecentAuthenticationCheckerInterface` before pausing (403 and a flash message otherwise) |
| `after_resume_path` | `/` | Where the browser goes after a resume |
| `cancel_path` | `null` | Cancel link of "Pause my account" (`null`: no link) |
| `layout_template` | `null` | Layout the pages extend (`null` = `nowo_ui_kit.layouts.admin`) |
| `templates.pause` / `templates.resume` | `null` | Template overrides |

```yaml
# config/routes/nowo_user_kit_account_pause.yaml
nowo_user_kit_account_pause:
    resource: .
    type: nowo_user_kit_account_pause
```

| Route | Method | Path |
| --- | --- | --- |
| `nowo_user_kit_account_pause` | GET, POST | `{path}` |
| `nowo_user_kit_account_pause_resume` | GET, POST | `{path}/resume` |

Both pages serve only the signed-in owner; there is never a user id in the URL. Protect the path in `access_control`
as well (`{ path: ^/account/pause, roles: ROLE_USER }`). The forms use the FormKit profile `user_kit` (see
[FormKit profile](#formkit-profile)).

## Runtime settings (REQ-RUNTIME-004)

Since 1.26 the online threshold is served by one port,
`Nowo\UserKitBundle\Settings\UserKitConfigProviderInterface::current(): UserKitConfig`. `UserPresenceResolver` asks it
on every call, never when the container is built, so a value saved in the database applies to the next call without a
cache clear or a worker restart (FrankenPHP worker mode, no kernel reset). `UserKitConfig` validates every value: a
provider is never trusted. The same list is exposed in code as `UserKitSettings::SETTINGS` / `settings()`, and
`UserKitSettings::runtimeKeys()` lists the keys the port serves; a test keeps the table below in step with the
configuration tree (every key is listed).

**Classification (REQ-RUNTIME-004 rule 6).** Only a plain display or business value is DB-capable: the online
threshold. Everything else is env-only, read when the container is built and never from the database: resource limits,
timeouts and throttles; security controls (who is signed in, locked out or kept, GDPR, access); compile-time wiring
(whether a service, listener, route or mapping exists, which class or service is used); and the root HMAC key
`sessions.hash_secret`. The bundle owns no secret that a database could hold and makes no outbound request.

### Served by the port (may come from the database)

| Key | Type and range | Default | Secret | Env-only | An invalid value |
| --- | --- | --- | --- | --- | --- |
| `online_threshold` (Instance Settings field of the `user_kit` section; configuration `profiles.*.last_activity.online_threshold`) | int, 1..86400 s | the profile configuration (`300`) | no | no | clamped; a stored non-integer means no override |

A stored value overrides `last_activity.online_threshold` of **every** profile (the `user_kit` section has one field);
an empty field keeps each profile's configured value. `%env()%` placeholders are not supported in
`last_activity.online_threshold` (the profile registry is built when the container is compiled); use the stored value
to change it without a deploy.

### Every setting

`Class`: *display* (DB-capable), *wiring*, *security*, *privacy*, *limit*, *secret* or *ui* (a UI value kept env-only
for now). `Env-only` = read when the container is built, never from the database.

| Key | Type | Default | Secret | Env-only | Class and why |
| --- | --- | --- | --- | --- | --- |
| `default_profile` | string | `default` | no | yes | compile-time wiring: whether a service, listener, route, mapping or class exists, or which one |
| `profiles.*.user_class` | string | - | no | yes | compile-time wiring: whether a service, listener, route, mapping or class exists, or which one |
| `profiles.*.account_status.enabled` | bool | `true` | no | yes | security control (it decides who is signed in, locked out or kept, or deletes data) |
| `profiles.*.account_status.field` | string | `enabled` | no | yes | compile-time wiring: whether a service, listener, route, mapping or class exists, or which one |
| `profiles.*.account_status.invalidate_sessions_on_disable` | bool | `false` | no | yes | security control (it decides who is signed in, locked out or kept, or deletes data) |
| `profiles.*.last_activity.enabled` | bool | `false` | no | yes | compile-time wiring: whether a service, listener, route, mapping or class exists, or which one |
| `profiles.*.last_activity.field` | string | `lastActivityAt` | no | yes | compile-time wiring: whether a service, listener, route, mapping or class exists, or which one |
| `profiles.*.last_activity.online_threshold` | int | `300` | no | **no** | display / business value: seconds a user counts as online (DB-capable, 1.26) |
| `profiles.*.last_activity.update_throttle` | int | `30` | no | yes | resource limit / timeout / throttle |
| `profiles.*.account_pause.enabled` | bool | `false` | no | yes | security control (it decides who is signed in, locked out or kept, or deletes data) |
| `profiles.*.account_pause.durations` | list | `[]` | no | yes | security control (it decides who is signed in, locked out or kept, or deletes data) |
| `profiles.*.account_pause.allowed_routes` | list | `[]` | no | yes | security control (it decides who is signed in, locked out or kept, or deletes data) |
| `profiles.*.account_pause.redirect_route` | string | `nowo_user_kit_account_pause_resume` | no | yes | compile-time wiring: whether a service, listener, route, mapping or class exists, or which one |
| `profiles.*.account_pause.api_path_prefixes` | list | `[]` | no | yes | security control (it decides who is signed in, locked out or kept, or deletes data) |
| `profiles.*.account_pause.block_sign_in` | bool | `false` | no | yes | security control (it decides who is signed in, locked out or kept, or deletes data) |
| `profiles.*.account_pause.lazy_end` | bool | `true` | no | yes | security control (it decides who is signed in, locked out or kept, or deletes data) |
| `twig` | bool | `true` | no | yes | compile-time wiring: whether a service, listener, route, mapping or class exists, or which one |
| `conflict_response.status` | enum | - | no | yes | security-relevant answer to a lock conflict (oracle shape, REQ-RUNTIME-003 rule 6) |
| `conflict_response.retry_after` | int | - | no | yes | resource limit / timeout / throttle |
| `conflict_response.platform_answer` | enum | - | no | yes | security-relevant answer to a lock conflict (oracle shape, REQ-RUNTIME-003 rule 6) |
| `personal_data.enabled` | bool | `false` | no | yes | GDPR export / erasure wiring and schema: compile-time wiring and a security control |
| `personal_data.schema` | string | `nowo-user-kit/personal-data` | no | yes | GDPR export / erasure wiring and schema: compile-time wiring and a security control |
| `personal_data.version` | int | `1` | no | yes | GDPR export / erasure wiring and schema: compile-time wiring and a security control |
| `personal_data.builtin_providers` | bool | `true` | no | yes | GDPR export / erasure wiring and schema: compile-time wiring and a security control |
| `personal_data.builtin_erasers` | bool | `true` | no | yes | GDPR export / erasure wiring and schema: compile-time wiring and a security control |
| `sessions.enabled` | bool | `false` | no | yes | compile-time wiring: whether a service, listener, route, mapping or class exists, or which one |
| `sessions.hash_secret` | string | `%kernel.secret%` | yes | yes | secret: root HMAC key of the stored session id hashes (needed before the database) |
| `sessions.idle_lifetime` | int | `86400` | no | yes | resource limit / timeout / throttle |
| `sessions.touch_interval` | int | `300` | no | yes | resource limit / timeout / throttle |
| `sessions.remember_me_cookies` | list | `[]` | no | yes | security control (it decides who is signed in, locked out or kept, or deletes data) |
| `sessions.flash` | bool | `true` | no | yes | UI value read by a listener registered at compile time; kept env-only (owner question) |
| `sessions.remember_me_epoch.enabled` | bool | `false` | no | yes | security control (it decides who is signed in, locked out or kept, or deletes data) |
| `sessions.remember_me_epoch.store` | string | - | no | yes | compile-time wiring: whether a service, listener, route, mapping or class exists, or which one |
| `sessions.early_check.json_response` | bool | `false` | no | yes | security control (it decides who is signed in, locked out or kept, or deletes data) |
| `sessions.purge.revoked_retention` | int | - | no | yes | resource limit / timeout / throttle |
| `sessions.owner.resolver` | string | - | no | yes | compile-time wiring: whether a service, listener, route, mapping or class exists, or which one |
| `sessions.owner.on_unresolved` | enum | `log` | no | yes | security control (it decides who is signed in, locked out or kept, or deletes data) |
| `sessions.user_removal.delete_sessions` | bool | `false` | no | yes | security control (it decides who is signed in, locked out or kept, or deletes data) |
| `sessions.revocation.store` | enum | `database` | no | yes | security control (it decides who is signed in, locked out or kept, or deletes data) |
| `sessions.revocation.cache_pool` | string | - | no | yes | compile-time wiring: whether a service, listener, route, mapping or class exists, or which one |
| `sessions.client.user_agent` | enum | `label` | no | yes | security control: data minimisation of what is stored about a session client |
| `sessions.client.ip` | enum | `truncate` | no | yes | security control: data minimisation of what is stored about a session client |
| `sessions.client.ipv4_prefix` | enum | `24` | no | yes | security control: data minimisation of what is stored about a session client |
| `sessions.client.ipv6_prefix` | enum | `48` | no | yes | security control: data minimisation of what is stored about a session client |
| `sessions.client.device_id_resolver` | string | - | no | yes | compile-time wiring: whether a service, listener, route, mapping or class exists, or which one |
| `sessions.client.context_attributes` | list | `[]` | no | yes | compile-time wiring: whether a service, listener, route, mapping or class exists, or which one |
| `sessions.limit.max_sessions` | int | - | no | yes | resource limit / timeout / throttle |
| `sessions.limit.policy` | enum | `evict_oldest` | no | yes | security control (it decides who is signed in, locked out or kept, or deletes data) |
| `sessions.limit.max_trusted_devices` | int | - | no | yes | resource limit / timeout / throttle |
| `sessions.limit.resolver` | string | - | no | yes | compile-time wiring: whether a service, listener, route, mapping or class exists, or which one |
| `sessions.password_change.revoke_sessions` | bool | `true` | no | yes | security control (it decides who is signed in, locked out or kept, or deletes data) |
| `sessions.password_change.field` | string | `password` | no | yes | compile-time wiring: whether a service, listener, route, mapping or class exists, or which one |
| `sessions.doctrine.table_prefix` | string | `` | no | yes | compile-time wiring: whether a service, listener, route, mapping or class exists, or which one |
| `sessions.doctrine.entity_manager` | string | - | no | yes | compile-time wiring: whether a service, listener, route, mapping or class exists, or which one |
| `sessions.doctrine.exact_owner_collation` | bool | `false` | no | yes | compile-time wiring: whether a service, listener, route, mapping or class exists, or which one |
| `sessions.web_ui.enabled` | bool | `false` | no | yes | compile-time wiring: whether a service, listener, route, mapping or class exists, or which one |
| `sessions.web_ui.path_prefix` | string | `/account/sessions` | no | yes | compile-time wiring: whether a service, listener, route, mapping or class exists, or which one |
| `sessions.web_ui.admin` | bool | `true` | no | yes | compile-time wiring: whether a service, listener, route, mapping or class exists, or which one |
| `sessions.web_ui.admin_path_prefix` | string | `/admin/user-sessions` | no | yes | compile-time wiring: whether a service, listener, route, mapping or class exists, or which one |
| `sessions.web_ui.layout_template` | string | - | no | yes | compile-time wiring: whether a service, listener, route, mapping or class exists, or which one |
| `sessions.web_ui.templates.index` | string | - | no | yes | compile-time wiring: whether a service, listener, route, mapping or class exists, or which one |
| `sessions.web_ui.templates.admin` | string | - | no | yes | compile-time wiring: whether a service, listener, route, mapping or class exists, or which one |
| `sessions.security.access_roles` | list | `[]` | no | yes | security control (it decides who is signed in, locked out or kept, or deletes data) |
| `sessions.security.manage_roles` | list | `[]` | no | yes | security control (it decides who is signed in, locked out or kept, or deletes data) |
| `sessions.security.access_checker` | string | - | no | yes | security control (it decides who is signed in, locked out or kept, or deletes data) |
| `sessions.security.allow_unauthenticated` | bool | `false` | no | yes | security control (it decides who is signed in, locked out or kept, or deletes data) |
| `owner_images.enabled` | bool | `false` | no | yes | compile-time wiring: whether a service, listener, route, mapping or class exists, or which one |
| `owner_images.kinds.*.subject` | enum | `other` | no | yes | compile-time wiring: whether a service, listener, route, mapping or class exists, or which one |
| `owner_images.kinds.*.read` | enum | `authenticated` | no | yes | compile-time wiring: whether a service, listener, route, mapping or class exists, or which one |
| `owner_images.kinds.*.shape` | enum | `square` | no | yes | compile-time wiring: whether a service, listener, route, mapping or class exists, or which one |
| `owner_images.kinds.*.pointer.entity` | string | - | no | yes | compile-time wiring: whether a service, listener, route, mapping or class exists, or which one |
| `owner_images.kinds.*.pointer.field` | string | - | no | yes | compile-time wiring: whether a service, listener, route, mapping or class exists, or which one |
| `owner_images.kinds.*.pointer.subject_field` | string | - | no | yes | compile-time wiring: whether a service, listener, route, mapping or class exists, or which one |
| `owner_images.user_class` | string | - | no | yes | compile-time wiring: whether a service, listener, route, mapping or class exists, or which one |
| `owner_images.avatar_kind` | string | `avatar` | no | yes | compile-time wiring: whether a service, listener, route, mapping or class exists, or which one |
| `owner_images.access` | string | - | no | yes | compile-time wiring: whether a service, listener, route, mapping or class exists, or which one |
| `owner_images.pointer_store` | string | - | no | yes | compile-time wiring: whether a service, listener, route, mapping or class exists, or which one |
| `owner_images.audit.enabled` | bool | `false` | no | yes | compile-time wiring: whether a service, listener, route, mapping or class exists, or which one |
| `owner_images.audit.user_id_field` | string | - | no | yes | compile-time wiring: whether a service, listener, route, mapping or class exists, or which one |
| `owner_images.audit.actions.uploaded` | string | `owner_image.uploaded` | no | yes | compile-time wiring: whether a service, listener, route, mapping or class exists, or which one |
| `owner_images.audit.actions.replaced` | string | `owner_image.replaced` | no | yes | compile-time wiring: whether a service, listener, route, mapping or class exists, or which one |
| `owner_images.audit.actions.removed` | string | `owner_image.removed` | no | yes | compile-time wiring: whether a service, listener, route, mapping or class exists, or which one |
| `owner_images.audit.kinds.*.uploaded` | string | - | no | yes | compile-time wiring: whether a service, listener, route, mapping or class exists, or which one |
| `owner_images.audit.kinds.*.replaced` | string | - | no | yes | compile-time wiring: whether a service, listener, route, mapping or class exists, or which one |
| `owner_images.audit.kinds.*.removed` | string | - | no | yes | compile-time wiring: whether a service, listener, route, mapping or class exists, or which one |
| `owner_images.storage` | string | - | no | yes | compile-time wiring: whether a service, listener, route, mapping or class exists, or which one |
| `owner_images.doctrine.entity_manager` | string | - | no | yes | compile-time wiring: whether a service, listener, route, mapping or class exists, or which one |
| `owner_images.twig.sizes` | map | `[]` | no | yes | display map whose names the host templates reference; kept env-only (owner question) |
| `account_pause_ui.enabled` | bool | `false` | no | yes | compile-time wiring: whether a service, listener, route, mapping or class exists, or which one |
| `account_pause_ui.path` | string | `/account/pause` | no | yes | compile-time wiring: whether a service, listener, route, mapping or class exists, or which one |
| `account_pause_ui.require_recent_auth` | bool | `false` | no | yes | security control (it decides who is signed in, locked out or kept, or deletes data) |
| `account_pause_ui.after_resume_path` | string | `/` | no | yes | compile-time wiring: whether a service, listener, route, mapping or class exists, or which one |
| `account_pause_ui.cancel_path` | string | - | no | yes | compile-time wiring: whether a service, listener, route, mapping or class exists, or which one |
| `account_pause_ui.layout_template` | string | - | no | yes | compile-time wiring: whether a service, listener, route, mapping or class exists, or which one |
| `account_pause_ui.templates.pause` | string | - | no | yes | compile-time wiring: whether a service, listener, route, mapping or class exists, or which one |
| `account_pause_ui.templates.resume` | string | - | no | yes | compile-time wiring: whether a service, listener, route, mapping or class exists, or which one |
| `runtime_settings.source` | enum | `'config'` | no | yes | compile-time wiring: selects the provider |

### Serving it from the database

- **Do nothing**: the profile configuration serves the threshold, exactly as in 1.25.
- **Instance Settings** (`nowo-tech/instance-settings-bundle` `^1.25` installed and enabled):

  ```yaml
  nowo_user_kit:
      runtime_settings:
          source: instance_settings
  ```

  The `user_kit` section appears in the settings admin (7 languages). A field left empty keeps the profile
  configuration; a stored value outside 1..86400 is clamped and a non-integer is ignored; a store that cannot be read
  falls back to the profile configuration (the warning carries the exception class only). Without the bundle the build
  fails.
- **Your own store**: alias the port to your service (no other override is needed):

  ```yaml
  services:
      Nowo\UserKitBundle\Settings\UserKitConfigProviderInterface: '@App\Settings\DbUserKitConfigProvider'
  ```

  Return a `UserKitConfig`; it validates the values again. Keep the implementation worker-safe: no memo across
  requests, or reset it on `kernel.reset`.

## AuthKit integration

If `nowo_auth_kit.user_class` is set and the **default profile** omits `user_class`, UserKit inherits the AuthKit user class automatically. It is read from the AuthKit configuration (flat `user_class` or its default profile) at prepend time, so the order of the bundles in `config/bundles.php` does not matter.

Use the same entity for both bundles so the `UserChecker` applies to login flows provided by AuthKit.

## Translations

Domain: **`NowoUserKitBundle`**

Supported bundle locales: `de`, `en`, `es`, `fr`, `it`, `nl`, `pt`.

Override keys in the application under `translations/NowoUserKitBundle.<locale>.yaml`. See [USAGE.md](USAGE.md#translation-overrides-req-i18n-001).
