# Feature Specification: UserKitBundle baseline

**Feature Branch**: `001-baseline`  
**Created**: 2026-07-14  
**Status**: Implemented

**Package**: `nowo-tech/user-kit-bundle`  
**Configuration root**: `nowo_user_kit`  
**Code inventory**: [`code-inventory.md`](code-inventory.md)  
**Integrator specification**: [`docs/SPEC-DRIVEN-DEVELOPMENT.md`](../../docs/SPEC-DRIVEN-DEVELOPMENT.md) (integrator docs: [installation](../../docs/INSTALLATION.md), [configuration](../../docs/CONFIGURATION.md), [usage](../../docs/USAGE.md))

---

## Summary

Symfony bundle for **user account state and presence**:

1. **Enable / disable** accounts via a configurable entity field; a registered **`UserChecker`** blocks authentication (including after password validation) when the account is disabled.
2. **`lastActivityAt`** updated on authenticated HTTP requests with a configurable write throttle.
3. **`online_threshold`** (seconds) to determine whether a user is still “connected” based on last activity.
4. Optional **session invalidation** when an account transitions from enabled to disabled.
5. Optional **UI preferences** (nine `preferred_*` columns, pre-paint `<html>` attributes) and **product-tour progress** — feature spec [`002-ui-preferences`](../002-ui-preferences/spec.md).
6. Optional **personal data (GDPR) SPI**: export providers, erasers and erasure guards orchestrated in one transaction — feature spec [`003-personal-data`](../003-personal-data/spec.md).
7. Optional **session registry and limits** (1.9.0+): list / sign out sessions and devices, "My sessions" and admin pages, concurrent-session limits — feature spec [`004-sessions`](../004-sessions/spec.md) (FR-SES-003 … FR-SES-010).

Complements **AuthKitBundle** (login/register/reset UI and routes) without requiring it. Complements **LoginThrottleBundle** (rate limiting) — different concern: account status vs. brute-force throttling.

---

## User Scenarios

### US-01 — Block login for disabled user (P1)

**Given** `nowo_user_kit.account_status.enabled: true` and a user with `enabled: false`,  
**When** they submit valid credentials on a `form_login` firewall,  
**Then** Symfony `UserChecker` throws `DisabledException` (or custom exception implementing the same contract), login fails, and no authenticated token is created.

### US-02 — Allow login for enabled user (P1)

**Given** the same configuration and a user with `enabled: true`,  
**When** credentials are valid,  
**Then** authentication proceeds normally (no interference from UserKit beyond the checker).

### US-03 — Configure enabled field name (P1)

**Given** `nowo_user_kit.account_status.field: isActive` on an entity exposing `isActive(): bool`,  
**When** the checker runs,  
**Then** it reads the configured property/method instead of assuming `enabled`.

### US-04 — Track last activity (P1)

**Given** `nowo_user_kit.last_activity.enabled: true` and an authenticated user on an HTTP request,  
**When** the request is handled and the throttle interval has elapsed since the last DB write,  
**Then** `lastActivityAt` (or configured field) is persisted with the current timestamp.

### US-05 — Throttle activity writes (P2)

**Given** `nowo_user_kit.last_activity.update_throttle: 30` (seconds),  
**When** multiple requests arrive within 30 seconds,  
**Then** at most one DB update for last activity occurs in that window.

### US-06 — Detect online status (P1)

**Given** `nowo_user_kit.last_activity.online_threshold: 60`,  
**When** `UserPresenceResolver::isOnline($user)` is called and `now - lastActivityAt <= 60`,  
**Then** it returns `true`; otherwise `false`. Null/missing last activity returns `false`.

### US-07 — Invalidate sessions on disable (P2)

**Given** `nowo_user_kit.account_status.invalidate_sessions_on_disable: true`,  
**When** a user is persisted with `enabled` changing from `true` to `false`,  
**Then** active sessions for that user are invalidated (Symfony session handler and/or remember-me tokens per documented strategy).

### US-08 — Optional AuthKit integration (P2)

**Given** both AuthKit and UserKit are installed,  
**When** an integrator follows the installation guide,  
**Then** no duplicate login logic is required; UserKit checker applies to the same `user_class` configured in `nowo_auth_kit.user_class`.

### US-09 — Twig presence helper (P3)

**Given** Twig integration is enabled,  
**When** `user_is_online(user)` is used in a template,  
**Then** it delegates to `UserPresenceResolver` with configured threshold.

---

## Requirements

### Bundle & configuration

- **FR-BUNDLE-001**: `NowoUserKitBundle` with extension alias `nowo_user_kit`.
- **FR-CFG-001**: `Configuration` tree:
  - `user_class` — FQCN (required when bundle enabled; may default from `nowo_auth_kit.user_class` if that parameter exists — optional bridge, not a Composer dependency).
  - `account_status`:
    - `enabled` (bool, default `true`) — master switch for UserChecker.
    - `field` (string, default `enabled`) — entity property for account status.
    - `invalidate_sessions_on_disable` (bool, default `false`).
  - `last_activity`:
    - `enabled` (bool, default `false`).
    - `field` (string, default `lastActivityAt`).
    - `online_threshold` (int seconds, default `300`, min `1`).
    - `update_throttle` (int seconds, default `30`, min `0`).
- **FR-CFG-002**: Default YAML template under `Resources/config/packages/nowo_user_kit.yaml`.

### Contracts (application entity)

- **FR-CONTRACT-001**: `AccountStatusInterface` — `isEnabled(): bool` (optional; bundle may use PropertyAccessor when interface absent).
- **FR-CONTRACT-002**: `LastActivityInterface` — `getLastActivityAt(): ?\DateTimeInterface`, `setLastActivityAt(\DateTimeInterface): void` (optional with configurable field).
- **FR-TRAIT-001**: `EnabledUserTrait` — Doctrine column + accessors for `enabled` (default `true`).
- **FR-TRAIT-002**: `LastActivityTrait` — nullable `lastActivityAt` column + accessors.

### Security

- **FR-SEC-001**: `AccountStatusUserChecker` implements Symfony `UserCheckerInterface`:
  - `checkPreAuth` — if account disabled, throw `DisabledException` (covers `Security::login()` used by AuthKit magic/social/QR).
  - `checkPostAuth` — same disabled check for standard authenticator flows.
- **FR-SEC-002**: Auto-register checker tag `security.user_checker` when `account_status.enabled: true`.
- **FR-SEC-003**: Document firewall requirement: integrator must not disable user checkers on the firewall (Symfony default includes them).

### Presence

- **FR-PRES-001**: `LastActivitySubscriber` on `KernelEvents::REQUEST` (priority documented) — only main requests behind a security-enabled firewall, only fully authenticated users, respects throttle; throttle map is bounded and EntityManager failures are logged (FrankenPHP worker / no kernel reset — see `docs/FRANKENPHP-WORKER-AUDIT.md`).
- **FR-PRES-002**: `UserPresenceResolver` — `isOnline(object $user): bool` using configured threshold and field.
- **FR-RUNTIME-001**: Bundle services are safe under FrankenPHP worker with `FRANKENPHP_RESET_KERNEL` unset/false (scenario B audit pass); PHPStan includes `ruleset-worker-no-kernel-reset`.

### Session invalidation

- **FR-SES-001**: `AccountDisabledListener` on Doctrine `onFlush` or `postUpdate` — detect `enabled` true→false transition.
- **FR-SES-002**: Strategy interface `SessionInvalidatorInterface` with default implementation documented for Symfony session storage; extensible for Redis/database sessions.

### Session registry (spec 004)

Opt-in (`nowo_user_kit.sessions.enabled`, since 1.9.0); full specification in [`004-sessions`](../004-sessions/spec.md).

- **FR-SES-003** (004 FR-001): one registry row per authenticated stateful session — HMAC of the session id only, owner, browser / OS names, IP as configured, optional device id; touched at most once per `touch_interval`, deleted at logout, purged by `nowo:user-kit:sessions:purge` after `idle_lifetime` + `touch_interval`.
- **FR-SES-004** (004 FR-002): a revoked, missing or idle session is signed out on its next request, before the firewall, with any session handler (`database` or shared `cache` revocation store); remember-me cookies cleared.
- **FR-SES-005** (004 FR-003): "My sessions" (list, *This session*, sign out one / all others) and the administration page (one user's sessions, sign out one / everywhere) — UiKit list scaffold, FormKit CSRF-only actions, confirm dialogs, `no-store`; `@NowoUserKitBundle` Twig namespace with host overrides.
- **FR-SES-006** (004 FR-004): concurrent-session limit at sign-in (`evict_oldest` / `reject_new`), per-user limits through a resolver service.
- **FR-SES-007** (004 FR-005): automatic sign-outs — password change (other sessions), account disabled (`RegistrySessionInvalidator`), device (`revokeDevice()`).
- **FR-SES-008** (004 FR-006): audit events after every mutation (`UserSessionStartedEvent`, `UserSessionsRevokedEvent`, `SessionLimitReachedEvent`, `UserSessionsPurgedEvent`).
- **FR-SES-009** (004 FR-007): configuration and wiring — services only when enabled, opt-in route loader (REQ-SF-004 rule 7), REQ-UI-002 access checkers (role lists never empty, `allow_unauthenticated` debug-only), compile-time guards, table prefix (REQ-ORM-002).
- **FR-SES-010** (004 FR-008): GDPR `sessions` export section and eraser when `personal_data.enabled`.

### Owner images (1.18, opt-in `owner_images.enabled`)

- **FR-IMG-001**: `OwnerImagesInterface` (default `OwnerImages`) stores, replaces and removes one square image per subject and kind (`OwnerImageKind` / `OwnerImageKinds`: user avatar, organisation logo, …), returns an `OwnerImageView` or an `OwnerImageRefused` reason, and dispatches `OwnerImageChangedEvent` after the change; subjects resolve through `OwnerImageSubjectInterface` / `OwnerImageSubjects`.
- **FR-IMG-002**: SPIs — `Access\OwnerImageAccessInterface` (default `DefaultOwnerImageAccess`: a user changes only their own image; `OwnerImageTarget`), `Pointer\OwnerImagePointerStoreInterface` / `LockingOwnerImagePointerStoreInterface` (default `DbalOwnerImagePointerStore`, table `user_kit_owner_image`, `OwnerImagePointer`) and `Storage\OwnerImageStorageInterface` (StorageKit 1.6+ adapter `StorageKitOwnerImageStorage`, one `OwnerImageFileContext` per kind).
- **FR-IMG-003**: presentation and data — `OwnerImageType` form field, `OwnerImageExtension` Twig helpers with a request memo cleared by `OwnerImageMemoListener` at every boundary, GDPR `OwnerImageExportProvider` / `OwnerImageEraser`; wiring by `OwnerImagesConfiguration` / `OwnerImagesLoader` only when enabled.
- **FR-IMG-004** (1.20): `owner_images.pointer_store: column` — each kind's pointer in a column of the owner's root entity (`kinds.*.pointer: {entity, field, subject_field}`), checked at build time (`ColumnPointers`) and again against the Doctrine mapping at run time; identity-map aware (managed entities answer reads and get the written value with no pending change), DBAL writes by identifier and exact subject id under a row lock, never another owner's row (house rule LQ, two rows of one subject write nothing). The default store is unchanged.
- **FR-IMG-005** (1.20): `owner_images.audit` — optional AuditKit bridge (`OwnerImageAuditPass`, `OwnerImageAuditListener`): one action log row per uploaded / replaced / removed image, recorded by ids through `ActionLogIdRecorderInterface` (replay safe); `user_id_field` maps subject ids to user identifiers for an action log of user relations.

### Ports, transactions and load readiness (1.15–1.19)

- **FR-PORT-001** (REQ-ARCH-001 rule 1): application services type-hint `UserSessionsInterface`, `PersonalDataExporterInterface`, `PersonalDataErasureInterface`, `UserPresenceResolverInterface` and `Sessions\Owner\SessionOwnerResolverInterface` (`UnresolvedSessionOwnerException` when no owner can be derived); UI preferences and product tour ship XML mappings for DDD hosts.
- **FR-TX-001** (1.19, load readiness): every UserKit write unit runs through `UserKitTransactionRunner` (one attempt, one transaction; `FlushObserver`, `ClosedManagerRecovery`, `UserKitNamedLock`, `UserKitRows` savepoint inserts); storage errors surface as `UserKitStorageFailure` / `UserKitConflict`, mapped by `StorageFailureSubscriber`, and `UnitOfWorkBoundarySubscriber` replaces a closed manager at every request / message / command boundary.
- **FR-SES-011**: session state and commit safety — `SessionState` / `SessionStatus` describe a session from outside, `FirewallContext` tells which firewall a request belongs to, `PendingAuthentication` / `PendingAuthenticationTokenInterface` keep incomplete sign-ins (second factor) out of the registry, `DeviceContextValues` holds per-request values in a WeakMap, and `Transaction\CommitQueue` (+ the DBAL `TransactionBoundaryMiddleware` / `Driver` / `Connection`) defers markers and events until the outermost transaction commits.
- **FR-KEY-001** (REQ-SEC-006): `Sessions\Doctrine\OwnerCollationListener` and `OwnerImage\Pointer\PointerCollationListener` give the owner / subject id columns an exact (binary NO PAD) collation on MySQL / MariaDB.
- **FR-KEY-002** (REQ-SEC-006, 1.24): `Doctrine\UserKitExactKeyColumns` is the bundle's own declaration of the identity columns it compares with `=` (`user_type` / `user_id` of the session registry and of the remember-me epoch, `kind` / `subject_id` of the owner-image pointer table) for MigrationsKit's `ExactKeyColumnsInterface`, so `nowo:migrations:check-key-collations` asserts the exact collation instead of trusting it; MigrationsKit tags it by autoconfiguration (a host registers nothing and can drop its `ignore_columns` entries). Table names follow `sessions.doctrine.table_prefix` (the pointer table has no prefix); columns of a feature that is off are declared inactive with the gating setting. `public_id`, `session_hash`, `browser`, `os`, `ip`, `device_id` and `revoked_reason` are deliberately not declared. Stateless and database-free.
- **FR-TX-002** (1.21.0, REQ-RUNTIME-003 rule 6): `DependencyInjection\Compiler\ConflictResponsePass` wires the conflict answer of `StorageFailureSubscriber` once every extension is loaded: status and `Retry-After` from `nowo_user_kit.conflict_response.*`, each left null taken from NowoTransactionDoctrineBundle's `conflict_response` when registered, else 409 and 1; the code comes from `ConflictCode::forRequest()` (1.22.0, request commit mark).
- **FR-ACC-001** (1.23.0, DDD-host checklist B8): `Sessions\Access\SessionAccessInterface` (default `SessionAccess`, stateless) answers whether an actor (`SessionActor`: owner reference plus role names, or a bare owner reference) may see or sign out one registered session, by ids only, reading the row by its exact public id and asking the configured checker again through `Sessions\Security\SessionsIdAccessCheckerInterface` (the ids-only twin of the object checker; a checker without it answers no, fail closed); `Sessions\Event\SessionIdAccessCheckEvent` is dispatched after a grant and a listener may only narrow; `Security\UnavailableSessionsAccessChecker` stands for a missing checker while the session pages are off (answers no, fail closed).
- **FR-ACC-002** (1.23.0, DDD-host checklist B8): `OwnerImage\Access\OwnerImageAccessCheckerInterface` (default `OwnerImageAccessChecker`, stateless) answers whether a user may see or change the owner image of a subject by subject ids (byte for byte, nothing trimmed or folded) through `OwnerImage\Access\OwnerImageIdAccessInterface` (the ids-only twin of `OwnerImageAccessInterface`; the default access implements it, a configured access without it answers no); `OwnerImage\Event\OwnerImageIdAccessCheckEvent` is dispatched with the granted subject ids and a listener may only narrow.

### Runtime settings (REQ-RUNTIME-004, 1.26)

- **FR-RT-001**: `Settings\UserKitConfigProviderInterface::current(): UserKitConfig` serves the runtime settings (the online threshold, clamped to 1..86400 s); `UserPresenceResolver` asks it on every call, so a value saved in the database applies without a cache clear or a worker restart. `ConfiguredUserKitConfigProvider` (profile configuration) is the default; `runtime_settings.source: instance_settings` selects `InstanceSettingsUserKitConfigProvider` and the `user_kit` section (`UserKitRuntimeSettingsSection`), every empty field falling back to the configuration; a host may alias the port to its own provider. `UserKitSettings` catalogues every configuration key (type, default, secret, `source: port` or env-only `config`); the session limits, `update_throttle`, `conflict_response.*` and every security control stay env-only.

### Integration & i18n

- **FR-I18N-001**: Translation domain `NowoUserKitBundle` — disabled account message (minimum `en`, `es`; align with AuthKit locale set when implemented).
- **FR-DOC-001**: `docs/INSTALLATION.md`, `CONFIGURATION.md`, `USAGE.md` — AuthKit coexistence section.

### CLI (optional v1.1)

- **FR-CLI-001** *(deferred)*: `nowo:user-kit:configure-security` — verify firewall has user checker enabled (informational).

---

## Assumptions

- The host application owns the user entity and implements the contracts or uses the traits of the features it enables.
- The host application authenticates users with Symfony Security.
- Features that are opt-in stay off until the configuration enables them.

---

## Success Criteria

- **SC-001**: **236/236** production files under `src/` mapped in [`code-inventory.md`](code-inventory.md), including the `002-ui-preferences`, `003-personal-data` and `004-sessions` features (audited 2026-12-17, 1.26.0; `git ls-files src | wc -l`).
- **SC-002**: Disabled user cannot authenticate with valid password (functional test).
- **SC-003**: Enabled user authenticates without regression (functional test).
- **SC-004**: Last activity updates respect throttle (unit test).
- **SC-005**: `isOnline()` respects threshold (unit test).
- **SC-006**: 100% PHPUnit line coverage on `src/` (Nowo bundle standard).
- **SC-007**: PHPStan max level passes.
- **SC-008**: Demo Symfony 7.4 + 8.1 apps with AuthKit + UserKit integration.

---

## Explicit non-goals

- Login, registration, password reset forms or routes (AuthKitBundle).
- Brute-force / login throttling (LoginThrottleBundle).
- `createdAt`, `updatedAt`, `createdBy`, `updatedBy` on entities (AuditKitBundle).
- Admin UI to enable/disable users (application responsibility).
- Real-time WebSocket presence (only last-activity heuristic).
- Mandatory coupling to AuthKit in `composer.json`.
- Multi-factor authentication.

---

## Validation

When implemented:

- `composer qa`, `make test-coverage-100`, PHPStan.
- Demo: disable user in DB/admin, confirm login blocked; enable user, confirm login works.
- Inventory row audit vs. `find src -type f`.

---

## Version roadmap (informative)

| Version | Scope |
| ------- | ----- |
| **v1.0.0** | Account status + UserChecker + traits + i18n + docs + demo |
| **v1.1.0** | Last activity + online threshold + `UserPresenceResolver` |
| **v1.2.0** | Session invalidation on disable + optional Twig helper |

*Exact split may change during implementation; user stories US-01–US-06 are the v1.0 MVP bar.*
