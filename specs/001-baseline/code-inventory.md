# Code inventory — traceability

**Baseline spec**: [`spec.md`](spec.md)  
**Package**: `nowo-tech/user-kit-bundle`  
**Last audited**: 2026-12-17 (1.26.0: 236/236 against `git ls-files src`; `Settings/` and the pause views added)  
**Status**: Implemented (FrankenPHP worker / no-kernel-reset audit ✅)

## Symfony config (`src/Resources/config/`)

| Source file | Spec section | Requirement IDs | Status |
| --- | --- | --- | --- |
| `Resources/config/services.yaml` | DI wiring | FR-SEC-002, FR-PRES-001 | Mapped |
| `Resources/config/packages/nowo_user_kit.yaml` | Default config template (profiles) | FR-CFG-002 | Mapped |
| `Profile/ProfileRegistry.php` | Named profile resolution | FR-CFG-001 | Mapped |
| `Profile/ProfileSettings.php` | Profile value object | FR-CFG-001 | Mapped |
| `Profile/UnknownProfileException.php` | Unknown profile name (default or runtime) | FR-CFG-001 | Mapped |
| `Resources/config/personal_data.yaml` | GDPR SPI services, loaded when `personal_data.enabled` is true | 003 FR-001, 003 FR-002 | Mapped |

## PHP — bundle core

| Source file | Spec section | Requirement IDs | Status |
| --- | --- | --- | --- |
| `NowoUserKitBundle.php` | Bundle entry | FR-BUNDLE-001 | Mapped |
| `DependencyInjection/Configuration.php` | Config tree | FR-CFG-001 | Mapped |
| `DependencyInjection/NowoUserKitExtension.php` | DI extension | FR-CFG-002 | Mapped |
| `DependencyInjection/Compiler/AccountStatusUserCheckerPass.php` | Wires `AccountStatusUserChecker` into every security-enabled firewall | FR-SEC-001 | Mapped |

## PHP — contracts & traits

| Source file | Spec section | Requirement IDs | Status |
| --- | --- | --- | --- |
| `Model/AccountStatusInterface.php` | Entity contract | FR-CONTRACT-001 | Mapped |
| `Model/LastActivityInterface.php` | Entity contract | FR-CONTRACT-002 | Mapped |
| `Model/EnabledUserTrait.php` | Doctrine trait | FR-TRAIT-001 | Mapped |
| `Model/LastActivityTrait.php` | Doctrine trait | FR-TRAIT-002 | Mapped |

## PHP — security & presence

| Source file | Spec section | Requirement IDs | Status |
| --- | --- | --- | --- |
| `Security/AccountStatusUserChecker.php` | UserChecker | FR-SEC-001 | Mapped |
| `EventSubscriber/LastActivitySubscriber.php` | Request subscriber | FR-PRES-001, FR-RUNTIME-001 | Mapped |
| `Presence/UserPresenceResolver.php` | Online detection | FR-PRES-002 | Mapped |
| `EventListener/AccountDisabledListener.php` | Session invalidation | FR-SES-001 | Mapped |
| `Session/SessionInvalidatorInterface.php` | Extension point | FR-SES-002 | Mapped |
| `Session/DefaultSessionInvalidator.php` | Default strategy | FR-SES-002 | Mapped |

## PHP — Twig

| Source file | Spec section | Requirement IDs | Status |
| --- | --- | --- | --- |
| `Twig/UserPresenceExtension.php` | Twig helper | FR-PRES-002, US-09 | Mapped |

## PHP — UI preferences & product tour (spec [`002-ui-preferences`](../002-ui-preferences/spec.md))

| Source file | Spec section | Requirement IDs | Status |
| --- | --- | --- | --- |
| `Model/UiPreferencesInterface.php` | Generic UI / display preferences contract | 002 FR-001, 002 FR-003 | Mapped |
| `Model/UiPreferencesTrait.php` | `preferred_*` columns (embeddable or entity), defaults, normalising setters | 002 FR-001 … 002 FR-004 | Mapped |
| `Model/UiPreferences.php` | Ready-made embeddable for UI preferences | 002 FR-001, 002 FR-007 | Mapped |
| `Model/ProductTourProgressInterface.php` | Product-tour seen tracking contract | 002 FR-005 | Mapped |
| `Model/ProductTourProgressTrait.php` | `product_tour_seen_at` / `product_tour_seen_pages` columns and catalog helpers | 002 FR-005 | Mapped |
| `Model/ProductTourProgress.php` | Ready-made embeddable for product-tour progress | 002 FR-005, 002 FR-007 | Mapped |
| `Model/ModelResolver.php` | Finds a kit model on the user itself or on an embedded property | 002 FR-006, 003 FR-005 | Mapped |
| `Model/Preference/PreferenceChoiceTrait.php` | Shared helpers of the string-backed preference enums | 002 FR-003 | Mapped |
| `Model/Preference/Theme.php` | Colour theme (`data-theme`) | 002 FR-002, 002 FR-003 | Mapped |
| `Model/Preference/ContentWidth.php` | Content width (`content` / `full`) | 002 FR-002, 002 FR-003 | Mapped |
| `Model/Preference/UiDensity.php` | UI density (`data-ui-density`) | 002 FR-002, 002 FR-003 | Mapped |
| `Model/Preference/Motion.php` | Motion preference (`data-motion`) | 002 FR-002, 002 FR-003 | Mapped |
| `Model/Preference/FontScale.php` | Root font scale (`data-font-scale`) | 002 FR-002, 002 FR-003 | Mapped |
| `Model/Preference/Contrast.php` | Contrast (`data-contrast`) | 002 FR-002, 002 FR-003 | Mapped |
| `Model/Preference/SidebarMode.php` | Desktop sidebar default (expanded / rail / collapsed) | 002 FR-002, 002 FR-003 | Mapped |
| `Model/Preference/FooterMode.php` | Footer scroll / fixed | 002 FR-002, 002 FR-003 | Mapped |
| `Preference/UiPreferencesHtmlAttributes.php` | Builds the `<html>` `data-*` attributes for the pre-paint theme script | 002 FR-006 | Mapped |
| `Twig/UiPreferencesExtension.php` | `user_ui_html_attributes(user, {resolved})` Twig function | 002 FR-006 | Mapped |

## PHP — personal data / GDPR (spec [`003-personal-data`](../003-personal-data/spec.md))

| Source file | Spec section | Requirement IDs | Status |
| --- | --- | --- | --- |
| `PersonalData/PersonalDataExportProviderInterface.php` | Export section provider contract (art. 15 / 20) | 003 FR-001 | Mapped |
| `PersonalData/PersonalDataExporter.php` | Versioned export document, value normalisation, duplicate-key guard | 003 FR-002, 003 FR-003 | Mapped |
| `PersonalData/PersonalDataEraserInterface.php` | Eraser contract (art. 17) | 003 FR-001 | Mapped |
| `PersonalData/PersonalDataEraser.php` | Runs guards, then all supporting erasers in one transaction | 003 FR-004 | Mapped |
| `PersonalData/ErasureGuardInterface.php` | Erasure veto contract (host domain rules) | 003 FR-001 | Mapped |
| `PersonalData/ErasureRequest.php` | Erased user, actor and host context | 003 FR-004 | Mapped |
| `PersonalData/ErasureVeto.php` | Veto code + details | 003 FR-004 | Mapped |
| `PersonalData/ErasureVetoedException.php` | Thrown when a guard vetoes (nothing erased) | 003 FR-004 | Mapped |
| `PersonalData/Provider/AccountStatusExportProvider.php` | Built-in `account_status` section | 003 FR-005 | Mapped |
| `PersonalData/Provider/LastActivityExportProvider.php` | Built-in `last_activity` section | 003 FR-005 | Mapped |
| `PersonalData/Provider/UiPreferencesExportProvider.php` | Built-in `ui_preferences` section | 003 FR-005 | Mapped |
| `PersonalData/Provider/ProductTourExportProvider.php` | Built-in `product_tour` section | 003 FR-005 | Mapped |
| `PersonalData/Eraser/LastActivityEraser.php` | Clears `lastActivityAt` | 003 FR-006 | Mapped |
| `PersonalData/Eraser/UiPreferencesEraser.php` | Resets the UI preference columns | 003 FR-006 | Mapped |
| `PersonalData/Eraser/ProductTourEraser.php` | Clears product-tour progress | 003 FR-006 | Mapped |

## Sessions — session registry and limits (spec [`004-sessions`](../004-sessions/spec.md), since 1.9.0)

FR-SES-003 … FR-SES-010 are defined in [`spec.md`](spec.md#session-registry-spec-004) and map to 004 FR-001 … FR-008.

| Source file | Spec section | Requirement IDs | Status |
| --- | --- | --- | --- |
| `DependencyInjection/SessionsConfiguration.php` | `nowo_user_kit.sessions` config tree (safe defaults: off, IP truncated, pages off, roles never empty) | FR-SES-003, FR-SES-009 | Mapped |
| `DependencyInjection/SessionsLoader.php` | Registers the registry services when `sessions.enabled`; prepends Doctrine mapping and the FormKit profile | FR-SES-009 | Mapped |
| `DependencyInjection/Compiler/SessionsPass.php` | Compile-time guards (SecurityBundle + Doctrine, shared cache pool) and remember-me cookie wiring | FR-SES-004, FR-SES-009 | Mapped |
| `DependencyInjection/Compiler/TwigPathsPass.php` | `@NowoUserKitBundle` namespace with the `templates/bundles/NowoUserKitBundle` override first | FR-SES-005 | Mapped |
| `Sessions/UserSessionManager.php` | Public API: list, sign out one / others / everywhere / a device | FR-SES-003, FR-SES-005, FR-SES-007 | Mapped |
| `Sessions/SessionUserResolver.php` | Owner reference (root entity class + identifier) | FR-SES-003 | Mapped |
| `Sessions/RegistrySessionInvalidator.php` | `SessionInvalidatorInterface` backed by the registry (account disabled) | FR-SES-007 | Mapped |
| `Sessions/Entity/UserSession.php` | Registry row: HMAC of the session id, owner, client, timestamps, revocation | FR-SES-003 | Mapped |
| `Sessions/Doctrine/UserSessionStore.php` | Registry table: ORM reads, one parameterised DBAL statement per write, capped lists | FR-SES-003, FR-SES-004 | Mapped |
| `Sessions/Doctrine/TablePrefixListener.php` | `sessions.doctrine.table_prefix` on bundle-owned tables / indexes only (REQ-ORM-002) | FR-SES-009 | Mapped |
| `Sessions/Client/SessionClientFactory.php` | Client of a request with data minimisation (browser / OS names, truncated or hashed IP) | FR-SES-003 | Mapped |
| `Sessions/Client/DeviceIdResolverInterface.php` | Optional host hook: device id stored with the session (`revokeDevice()`); deprecated since 1.15 | FR-SES-003, FR-SES-007 | Mapped |
| `Sessions/Client/DeviceIdProviderInterface.php` | Framework-free device id hook (`DeviceContext`), 1.15 | FR-SES-003, FR-SES-007 | Mapped |
| `Sessions/SessionHashesInterface.php`, `Sessions/Model/SessionRef.php`, `Sessions/Model/DeviceContext.php` | Framework-free session ports and VOs (REQ-ARCH-001 rule 3), 1.15 | FR-SES-003, FR-SES-007 | Mapped |
| `Sessions/Model/SessionClient.php` | Value object: browser, OS, device id, stored IP form | FR-SES-003 | Mapped |
| `Sessions/Model/SessionUser.php` | Value object: owner class + id | FR-SES-003 | Mapped |
| `Sessions/Model/SessionLimit.php` | Value object: limit of one user (null = unlimited) | FR-SES-006 | Mapped |
| `Sessions/Model/SessionLimitPolicy.php` | Enum `evict_oldest` / `reject_new` | FR-SES-006 | Mapped |
| `Sessions/Model/RevocationReason.php` | Enum of revocation reasons (stored, event, flash key) | FR-SES-004, FR-SES-008 | Mapped |
| `Sessions/EventListener/SessionRegistryListener.php` | Registers sessions at sign-in, touches them, signs revoked / missing / idle sessions out before the firewall, applies the limit, deletes the row at logout | FR-SES-003, FR-SES-004, FR-SES-006 | Mapped |
| `Sessions/EventListener/PasswordChangeListener.php` | Password field change of a profile user signs the other sessions out (`preUpdate` → `postFlush`) | FR-SES-007 | Mapped |
| `Sessions/Revocation/RevocationStoreInterface.php` | Revocation lookup contract (`sessions.revocation.store`) | FR-SES-004 | Mapped |
| `Sessions/Revocation/DatabaseRevocationStore.php` | Default store: registry row lookup, missing row fails closed | FR-SES-004 | Mapped |
| `Sessions/Revocation/CacheRevocationStore.php` | Shared PSR-6 marker per revoked session hash | FR-SES-004 | Mapped |
| `Sessions/Limit/SessionLimitResolverInterface.php` | Per-user limit hook (called at sign-in only) | FR-SES-006 | Mapped |
| `Sessions/Limit/ConfiguredSessionLimitResolver.php` | Default resolver: `limit.max_sessions` / `limit.policy` for everyone | FR-SES-006 | Mapped |
| `Sessions/Security/SessionLimitReachedException.php` | Authentication failure of the `reject_new` policy (translated message) | FR-SES-006 | Mapped |
| `Sessions/Security/SessionsAccessCheckerInterface.php` | Page access contract (REQ-UI-002) | FR-SES-009 | Mapped |
| `Sessions/Security/RoleSessionsAccessChecker.php` | Default checker: `access_roles` / `manage_roles`, anonymous denied | FR-SES-009 | Mapped |
| `Sessions/Security/AllowAllSessionsAccessChecker.php` | Debug-only checker (`allow_unauthenticated`, refused without kernel.debug) | FR-SES-009 | Mapped |
| `Sessions/Security/AccessGuard.php` | Applies the checker; trusts the token only when a firewall matched | FR-SES-009 | Mapped |
| `Sessions/Controller/SessionsController.php` | "My sessions" and administration pages, CSRF-only POST actions, `no-store` | FR-SES-005 | Mapped |
| `Sessions/Routing/SessionsRouteLoader.php` | Opt-in route loader `nowo_user_kit_sessions` (REQ-SF-004 rule 7) | FR-SES-009 | Mapped |
| `Sessions/Ui/SessionsPages.php` | UiKit page contract: templates, layout, `ListPage` view models, confirm dialogs | FR-SES-005 | Mapped |
| `Sessions/Ui/SessionRow.php` | Row view model (no session hash, displayable network only) | FR-SES-005 | Mapped |
| `Sessions/Twig/SessionsTwigExtension.php` | `user_kit_sessions_admin_path(user)` Twig function | FR-SES-005 | Mapped |
| `Sessions/Event/UserSessionStartedEvent.php` | Audit: session registered | FR-SES-008 | Mapped |
| `Sessions/Event/UserSessionsRevokedEvent.php` | Audit: sessions revoked (actor, reason, count) | FR-SES-008 | Mapped |
| `Sessions/Event/SessionLimitReachedEvent.php` | Audit / hook: sign-in hit the limit | FR-SES-006, FR-SES-008 | Mapped |
| `Sessions/Event/UserSessionsPurgedEvent.php` | Audit: retention purge | FR-SES-008 | Mapped |
| `Sessions/Command/PurgeSessionsCommand.php` | Retention purge of rows not seen for `idle_lifetime` + `touch_interval` | FR-SES-003 | Mapped |
| `Sessions/PersonalData/SessionsExportProvider.php` | GDPR export section `sessions` (hash never exported) | FR-SES-010 | Mapped |
| `Sessions/PersonalData/SessionsEraser.php` | GDPR eraser: signs every session out and deletes the rows | FR-SES-010 | Mapped |
| `Sessions/Epoch/SessionEpochStoreInterface.php` | Remember-me epoch store contract (spec [005](../005-session-host-hooks/spec.md)) | 005 FR-002 | Mapped |
| `Sessions/Epoch/DoctrineSessionEpochStore.php` | Default epoch store (DBAL, `user_kit_session_epoch`) | 005 FR-002 | Mapped |
| `Sessions/Epoch/Entity/UserSessionEpoch.php` | Epoch row mapping (only with the default store) | 005 FR-002 | Mapped |
| `Sessions/Epoch/RememberMeEpoch.php` | Bumps the epoch, re-issues the kept session's remember-me cookie | 005 FR-002 | Mapped |
| `Sessions/Epoch/EpochRememberMeHandler.php` | Wraps the built-in remember-me handlers; refuses cookies older than the epoch | 005 FR-002 | Mapped |
| `Sessions/Event/UserSessionsDeletedEvent.php` | Audit: every row of a user deleted | 005 FR-005 | Mapped |
| `Sessions/EventListener/UserRemovalListener.php` | `user_removal.delete_sessions`: rows of removed profile users | 005 FR-005 | Mapped |
| `Resources/views/sessions/index.html.twig` | "My sessions" (UiKit list scaffold, row cells only) | FR-SES-005 | Mapped |
| `Resources/views/sessions/admin.html.twig` | Administration of one user's sessions (UiKit list scaffold) | FR-SES-005 | Mapped |
| `Resources/views/sessions/_cells.html.twig` | Shared row cells (device, network, signed in, last active) | FR-SES-005 | Mapped |

## Owner images (1.18)

| Source file | Spec section | Requirement IDs | Status |
| --- | --- | --- | --- |
| `DependencyInjection/OwnerImagesConfiguration.php` | `owner_images` config tree | FR-IMG-003, FR-CFG-001 | Mapped |
| `DependencyInjection/OwnerImagesLoader.php` | Services only when enabled | FR-IMG-003 | Mapped |
| `OwnerImage/OwnerImagesInterface.php` | Public port | FR-IMG-001 | Mapped |
| `OwnerImage/OwnerImages.php` | Default service | FR-IMG-001 | Mapped |
| `OwnerImage/OwnerImageKind.php` | One kind (VO) | FR-IMG-001 | Mapped |
| `OwnerImage/OwnerImageKinds.php` | Configured kinds | FR-IMG-001 | Mapped |
| `OwnerImage/OwnerImageView.php` | Stored image (VO) | FR-IMG-001 | Mapped |
| `OwnerImage/OwnerImageRefused.php` | Refusal reason (VO) | FR-IMG-001 | Mapped |
| `OwnerImage/OwnerImageChangedEvent.php` | After-change event | FR-IMG-001 | Mapped |
| `OwnerImage/OwnerImageSubjectInterface.php` | Optional subject contract | FR-IMG-001 | Mapped |
| `OwnerImage/OwnerImageSubjects.php` | Subject id + initials | FR-IMG-001 | Mapped |
| `OwnerImage/OwnerImageTarget.php` | Writable target (VO) | FR-IMG-002 | Mapped |
| `OwnerImage/Access/OwnerImageAccessInterface.php` | Access SPI | FR-IMG-002 | Mapped |
| `OwnerImage/Access/DefaultOwnerImageAccess.php` | Default access | FR-IMG-002 | Mapped |
| `OwnerImage/Pointer/OwnerImagePointerStoreInterface.php` | Pointer store SPI | FR-IMG-002 | Mapped |
| `OwnerImage/Pointer/LockingOwnerImagePointerStoreInterface.php` | Locking pointer store SPI | FR-IMG-002 | Mapped |
| `OwnerImage/Pointer/DbalOwnerImagePointerStore.php` | Default pointer store (DBAL) | FR-IMG-002 | Mapped |
| `OwnerImage/Pointer/ColumnOwnerImagePointerStore.php` | 1.20 `pointer_store: column` (owner's row, identity-map aware) | FR-IMG-004 | Mapped |
| `OwnerImage/Pointer/ColumnPointer.php` | 1.20 one kind's pointer column (resolved per call) | FR-IMG-004 | Mapped |
| `OwnerImage/Audit/OwnerImageAuditListener.php` | 1.20 AuditKit bridge (rows by ids) | FR-IMG-005 | Mapped |
| `DependencyInjection/ColumnPointers.php` | 1.20 compile-time checks of `kinds.*.pointer` | FR-IMG-004 | Mapped |
| `DependencyInjection/Compiler/OwnerImageAuditPass.php` | 1.20 registers the AuditKit bridge | FR-IMG-005 | Mapped |
| `OwnerImage/Pointer/PointerCollationListener.php` | Exact collation on kind / subject_id | FR-KEY-001 | Mapped |
| `OwnerImage/Entity/OwnerImagePointer.php` | Table `user_kit_owner_image` | FR-IMG-002 | Mapped |
| `OwnerImage/Storage/OwnerImageStorageInterface.php` | Storage SPI | FR-IMG-002 | Mapped |
| `OwnerImage/Storage/StorageKit/StorageKitOwnerImageStorage.php` | StorageKit adapter | FR-IMG-002 | Mapped |
| `OwnerImage/Storage/StorageKit/OwnerImageFileContext.php` | File context per kind | FR-IMG-002 | Mapped |
| `OwnerImage/Form/OwnerImageType.php` | Form field | FR-IMG-003 | Mapped |
| `OwnerImage/Twig/OwnerImageExtension.php` | Twig helpers | FR-IMG-003 | Mapped |
| `OwnerImage/EventListener/OwnerImageMemoListener.php` | Memo cleared at boundaries | FR-IMG-003, FR-RUNTIME-001 | Mapped |
| `OwnerImage/PersonalData/OwnerImageExportProvider.php` | GDPR export section | FR-IMG-003, 003 FR-001 | Mapped |
| `OwnerImage/PersonalData/OwnerImageEraser.php` | GDPR eraser | FR-IMG-003, 003 FR-002 | Mapped |

## Ports, transactions and load readiness (1.15–1.19)

| Source file | Spec section | Requirement IDs | Status |
| --- | --- | --- | --- |
| `PersonalData/PersonalDataExporterInterface.php` | Exporter port | FR-PORT-001, 003 FR-001 | Mapped |
| `PersonalData/PersonalDataErasureInterface.php` | Erasure port | FR-PORT-001, 003 FR-002 | Mapped |
| `Presence/UserPresenceResolverInterface.php` | Presence port | FR-PORT-001, FR-PRES-001 | Mapped |
| `Sessions/UserSessionsInterface.php` | Session registry API port | FR-PORT-001, FR-SES-005 | Mapped |
| `Sessions/Owner/SessionOwnerResolverInterface.php` | Owner reference resolver | FR-PORT-001, FR-SES-003 | Mapped |
| `Sessions/Owner/UnresolvedSessionOwnerException.php` | Owner cannot be mapped | FR-PORT-001 | Mapped |
| `Resources/config/doctrine/model/UiPreferences.orm.xml` | XML mapping (DDD hosts) | FR-PORT-001, 002 FR-001 | Mapped |
| `Resources/config/doctrine/model/ProductTourProgress.orm.xml` | XML mapping (DDD hosts) | FR-PORT-001, 002 FR-005 | Mapped |
| `Sessions/Model/SessionState.php` | State of one session | FR-SES-011 | Mapped |
| `Sessions/Model/SessionStatus.php` | Status enum | FR-SES-011 | Mapped |
| `Sessions/Model/DeviceContextValues.php` | Per-request values (WeakMap) | FR-SES-011, FR-RUNTIME-001 | Mapped |
| `Sessions/FirewallContext.php` | Firewall context marker | FR-SES-011 | Mapped |
| `Security/PendingAuthentication.php` | Pending vs final sign-in | FR-SES-011 | Mapped |
| `Security/PendingAuthenticationTokenInterface.php` | Pending sign-in token contract | FR-SES-011 | Mapped |
| `Sessions/Transaction/CommitQueue.php` | After-commit effects | FR-SES-011, FR-TX-001 | Mapped |
| `Sessions/Transaction/TransactionBoundaryMiddleware.php` | DBAL middleware | FR-SES-011 | Mapped |
| `Sessions/Transaction/TransactionBoundaryDriver.php` | DBAL driver wrapper | FR-SES-011 | Mapped |
| `Sessions/Transaction/TransactionBoundaryConnection.php` | Outermost transaction hooks | FR-SES-011 | Mapped |
| `Sessions/Doctrine/OwnerCollationListener.php` | Exact collation on owner columns | FR-KEY-001 | Mapped |
| `Doctrine/UserKitExactKeyColumns.php` | Declares the owner columns of the session, remember-me epoch and owner-image pointer tables as exact-key columns for MigrationsKit's `nowo:migrations:check-key-collations` (prefix-aware, inactive when the feature is off; `public_id` / `session_hash` deliberately not declared) | FR-KEY-002 | Mapped |
| `Transaction/UserKitTransactionRunner.php` | Unit-of-work runner | FR-TX-001 | Mapped |
| `Transaction/FlushObserver.php` | Flush detection per unit | FR-TX-001 | Mapped |
| `Transaction/ClosedManagerRecovery.php` | Closed managers of the request | FR-TX-001, FR-RUNTIME-001 | Mapped |
| `Transaction/UserKitNamedLock.php` | Named lock (stateless) | FR-TX-001 | Mapped |
| `Transaction/UserKitRows.php` | Savepoint inserts | FR-TX-001 | Mapped |
| `Transaction/UserKitStorageFailure.php` | Transient storage failure | FR-TX-001 | Mapped |
| `Transaction/UserKitConflict.php` | Write conflict | FR-TX-001 | Mapped |
| `EventSubscriber/StorageFailureSubscriber.php` | Maps UserKit failures to responses | FR-TX-001 | Mapped |
| `EventSubscriber/UnitOfWorkBoundarySubscriber.php` | Replaces a closed manager at boundaries | FR-TX-001, FR-RUNTIME-001 | Mapped |

## Id-based access ports and conflict wiring (1.21–1.23)

| Source file | Spec section | Requirement IDs | Status |
| --- | --- | --- | --- |
| `DependencyInjection/Compiler/ConflictResponsePass.php` | Wires the conflict answer policy and code once every extension is loaded | FR-TX-002 | Mapped |
| `Sessions/Access/SessionAccessInterface.php` | Session access by ids (port) | FR-ACC-001 | Mapped |
| `Sessions/Access/SessionAccess.php` | Default session access by ids | FR-ACC-001 | Mapped |
| `Sessions/Access/SessionActor.php` | Actor by ids: owner reference plus role names | FR-ACC-001 | Mapped |
| `Sessions/Security/SessionsIdAccessCheckerInterface.php` | Ids-only twin of the sessions access checker | FR-ACC-001 | Mapped |
| `Sessions/Security/UnavailableSessionsAccessChecker.php` | Fail-closed stand-in for a missing checker while pages are off | FR-ACC-001 | Mapped |
| `Sessions/Event/SessionIdAccessCheckEvent.php` | Narrow-only event after a session access grant | FR-ACC-001 | Mapped |
| `OwnerImage/Access/OwnerImageAccessCheckerInterface.php` | Owner image access by subject ids (port) | FR-ACC-002 | Mapped |
| `OwnerImage/Access/OwnerImageAccessChecker.php` | Default owner image access by ids | FR-ACC-002 | Mapped |
| `OwnerImage/Access/OwnerImageIdAccessInterface.php` | Ids-only twin of the owner image access SPI | FR-ACC-002 | Mapped |
| `OwnerImage/Event/OwnerImageIdAccessCheckEvent.php` | Narrow-only event with the granted subject ids | FR-ACC-002 | Mapped |
| `PersonalData/Event/AccountErasedEvent.php` | Dispatched once per committed erasure, after the commit (1.22.0) | 003 FR-007 | Mapped |

## Account pause (spec [`008-account-pause`](../008-account-pause/spec.md), 1.25.0)

| Source file | Spec section | Requirement IDs | Status |
| --- | --- | --- | --- |
| `Attribute/AllowedWhilePaused.php` | Controller attribute: route allowed while paused | 008 FR-008 | Mapped |
| `DependencyInjection/AccountPauseConfiguration.php` | `account_pause` / `account_pause_ui` config trees | 008 FR-001, FR-012 | Mapped |
| `DependencyInjection/AccountPauseLoader.php` | Services only when a profile enables the pause | 008 FR-001, FR-010 | Mapped |
| `DependencyInjection/Compiler/AccountPausePass.php` | Build-time refusals (no-op invalidator, recent auth) | 008 FR-005, FR-012 | Mapped |
| `Model/PausableAccountInterface.php` | Pause columns read model | 008 FR-001 | Mapped |
| `Model/PausableAccountTrait.php` | ORM columns `paused_at`, `paused_until` | 008 FR-001 | Mapped |
| `Pause/AccountPauseGuard.php` | `assertActive()` guard | 008 FR-002 … FR-015 | Mapped |
| `Pause/AccountPauseManager.php` | Default manager | 008 FR-002 … FR-015 | Mapped |
| `Pause/AccountPauseManagerInterface.php` | Public service port | 008 FR-002 … FR-015 | Mapped |
| `Pause/AccountPauseSettings.php` | Per-profile settings | 008 FR-002 … FR-015 | Mapped |
| `Pause/AccountPauseState.php` | Status states (enum) | 008 FR-002 … FR-015 | Mapped |
| `Pause/AccountPauseStatus.php` | Status computed on read (VO) | 008 FR-002 … FR-015 | Mapped |
| `Pause/AccountPauseStoreInterface.php` | Store port | 008 FR-002 … FR-015 | Mapped |
| `Pause/Command/SweepPausesCommand.php` | `nowo:user-kit:pause:sweep` | 008 FR-002 … FR-015 | Mapped |
| `Pause/Controller/AccountPauseController.php` | Pause / resume pages | 008 FR-002 … FR-015 | Mapped |
| `Pause/Doctrine/DoctrineAccountPauseStore.php` | Default store (conditional DQL updates) | 008 FR-002 … FR-015 | Mapped |
| `Pause/Event/AccountPauseEndedEvent.php` | Event after commit | 008 FR-002 … FR-015 | Mapped |
| `Pause/Event/AccountPausedEvent.php` | Event after commit | 008 FR-002 … FR-015 | Mapped |
| `Pause/Event/AccountResumedEvent.php` | Event after commit | 008 FR-002 … FR-015 | Mapped |
| `Pause/Event/PausedRequestBlockedEvent.php` | Blocked request event | 008 FR-002 … FR-015 | Mapped |
| `Pause/Exception/AccountAlreadyPausedException.php` | `PAUSE_002` | 008 FR-002 … FR-015 | Mapped |
| `Pause/Exception/AccountPauseUnavailableException.php` | Not pausable / not self-service | 008 FR-002 … FR-015 | Mapped |
| `Pause/Exception/AccountPausedException.php` | `PAUSE_001` | 008 FR-002 … FR-015 | Mapped |
| `Pause/Exception/InvalidPauseDurationException.php` | Duration outside the set | 008 FR-002 … FR-015 | Mapped |
| `Pause/ExpiredPause.php` | Expired pause found by the sweep (VO) | 008 FR-002 … FR-015 | Mapped |
| `Pause/Http/PausedAccountListener.php` | Request gate and exception answers | 008 FR-002 … FR-015 | Mapped |
| `Pause/PauseDuration.php` | Duration from the configured set (VO) | 008 FR-002 … FR-015 | Mapped |
| `Pause/PauseRecord.php` | Stored columns (VO) | 008 FR-002 … FR-015 | Mapped |
| `Pause/PauseSubject.php` | Profile + user id (VO) | 008 FR-002 … FR-015 | Mapped |
| `Pause/PausedRequest.php` | Request seen by the policy port (VO) | 008 FR-002 … FR-015 | Mapped |
| `Pause/PausedRequestPolicyInterface.php` | Host policy port | 008 FR-002 … FR-015 | Mapped |
| `Pause/PersonalData/AccountPauseEraser.php` | GDPR eraser | 008 FR-002 … FR-015 | Mapped |
| `Pause/PersonalData/AccountPauseExportProvider.php` | GDPR export section | 008 FR-002 … FR-015 | Mapped |
| `Pause/RecentAuthenticationCheckerInterface.php` | Recent-auth port | 008 FR-002 … FR-015 | Mapped |
| `Pause/Routing/AccountPauseRouteLoader.php` | Route loader | 008 FR-002 … FR-015 | Mapped |
| `Pause/Security/AccountPauseVoter.php` | `ACCOUNT_ACTIVE` voter | 008 FR-002 … FR-015 | Mapped |
| `Pause/Security/AccountPausedAuthException.php` | Sign-in refusal (`block_sign_in`) | 008 FR-002 … FR-015 | Mapped |
| `Pause/Ui/AccountPausePages.php` | UiKit view models and FormKit forms | 008 FR-002 … FR-015 | Mapped |
| `Pause/Utc.php` | UTC clock helpers (internal) | 008 FR-002 … FR-015 | Mapped |

## Runtime settings (REQ-RUNTIME-004, 1.26.0)

| Source file | Spec section | Requirement IDs | Status |
| --- | --- | --- | --- |
| `Settings/UserKitConfigProviderInterface.php` | The port: `current(): UserKitConfig`, a worker-safe snapshot of the runtime settings | FR-RT-001 | Mapped |
| `Settings/UserKitConfig.php` | Runtime settings value object (online threshold clamped to 1..86400 s) | FR-RT-001 | Mapped |
| `Settings/ConfiguredUserKitConfigProvider.php` | Default provider: the profile configuration (the 1.25 behaviour) | FR-RT-001 | Mapped |
| `Settings/InstanceSettingsUserKitConfigProvider.php` | Provider of `runtime_settings.source: instance_settings`: the `user_kit` Instance Settings section over the configuration | FR-RT-001 | Mapped |
| `Settings/UserKitRuntimeSettingsSection.php` | The `user_kit` Instance Settings section (fields, ranges, 7 languages) | FR-RT-001 | Mapped |
| `Settings/UserKitSettings.php` | Catalogue of every configuration key: type, default, secret flag, `source: port` / `config`, exclusion class | FR-RT-001 | Mapped |

## Account pause views (spec [`008-account-pause`](../008-account-pause/spec.md), 1.25.0)

| Source file | Spec section | Requirement IDs | Status |
| --- | --- | --- | --- |
| `Resources/views/pause/pause.html.twig` | "Pause my account" page (duration choice) | 008 FR-002 … FR-015 | Mapped |
| `Resources/views/pause/resume.html.twig` | Paused-user gate (resume page) | 008 FR-002 … FR-015 | Mapped |

## Translations

| Source file | Spec section | Requirement IDs | Status |
| --- | --- | --- | --- |
| `Resources/translations/NowoUserKitBundle.en.yaml` | i18n | FR-I18N-001 | Mapped |
| `Resources/translations/NowoUserKitBundle.es.yaml` | i18n | FR-I18N-001 | Mapped |
| `Resources/translations/NowoUserKitBundle.it.yaml` | i18n | FR-I18N-001 | Mapped |
| `Resources/translations/NowoUserKitBundle.fr.yaml` | i18n | FR-I18N-001 | Mapped |
| `Resources/translations/NowoUserKitBundle.pt.yaml` | i18n | FR-I18N-001 | Mapped |
| `Resources/translations/NowoUserKitBundle.de.yaml` | i18n | FR-I18N-001 | Mapped |
| `Resources/translations/NowoUserKitBundle.nl.yaml` | i18n | FR-I18N-001 | Mapped |

## Coverage summary

| Category | Files | Mapped |
| --- | ---: | ---: |
| Symfony config & profiles | 6 | 6 |
| PHP — bundle core | 4 | 4 |
| PHP — contracts & traits | 4 | 4 |
| PHP — security & presence | 6 | 6 |
| PHP — Twig | 1 | 1 |
| PHP — UI preferences & product tour (002) | 18 | 18 |
| PHP — personal data / GDPR (003) | 15 | 15 |
| Sessions — session registry and limits (004, 005) | 53 | 53 |
| Owner images (1.18, 1.20) | 32 | 32 |
| Ports, transactions and load readiness | 29 | 29 |
| Id-based access ports and conflict wiring (1.21–1.23) | 12 | 12 |
| Translations | 7 | 7 |
| Account pause (1.25, spec 008) | 39 | 39 |
| Account pause views (1.25) | 2 | 2 |
| Runtime settings (1.26) | 6 | 6 |
| **Total production sources** | **236** | **236** |

Audit command (production count): `git ls-files src | wc -l` → **236** (2026-12-17, 1.26.0; 189 on 2026-11-27). Feature specs `002-ui-preferences` and `003-personal-data` are inventoried here (FR ids prefixed with the spec number); `004-sessions` through the baseline FR-SES-003 … FR-SES-010 ids.

## Inventory refresh (2026-12-17)

- 1.26.0 runtime settings port: 6 `Settings/` files mapped (FR-RT-001); the two account pause views (1.25.0) mapped; total 236/236.

## Inventory refresh (2026-12-14)

- 1.25.0 account pause: 39 source files mapped under one new category (spec 008).

## Inventory refresh (2026-11-22)

- 1.21–1.23 sources (conflict response pass, id-based session and owner image access ports with their events, `AccountErasedEvent`): 12 files mapped under one new category (`FR-TX-002`, `FR-ACC-001`, `FR-ACC-002`, `003 FR-007`).

## Inventory refresh (2026-11-16)

- 1.15–1.19 sources (owner images, framework-free ports, XML mappings, load-readiness transaction runner, session commit queue, collation listeners): 55 files mapped under two new categories (`FR-IMG-*`, `FR-PORT-001`, `FR-TX-001`, `FR-SES-011`, `FR-KEY-001`).

## Inventory refresh (2026-11-02)

- 1.10.0 session host hooks (spec `005-session-host-hooks`): 7 new files (`Sessions/Epoch/**`, `UserSessionsDeletedEvent`, `UserRemovalListener`) mapped under the Sessions category; changed files keep their rows.

## Inventory refresh (2026-11-01)

- 1.9.0 session registry: 44 files (`src/Sessions/**`, `SessionsConfiguration`, `SessionsLoader`, `SessionsPass`, `TwigPathsPass`, the three `sessions/*.html.twig` views) mapped under the new Sessions category (REQ-SPECKIT-003 re-audit).

## Inventory refresh (2026-09-25)

- FrankenPHP worker audit (`docs/FRANKENPHP-WORKER-AUDIT.md`); `LastActivitySubscriber` throttle/EM/firewall hardening; PHPStan `ruleset-worker-no-kernel-reset`.

## Inventory refresh (2026-07-29 remedia)

- `Profile/UnknownProfileException.php`
