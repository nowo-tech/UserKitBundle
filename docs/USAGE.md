# Usage

## Table of contents

- [Configuration profiles](#configuration-profiles)
- [Account status checker](#account-status-checker)
- [Last activity tracking](#last-activity-tracking)
- [Online presence](#online-presence)
- [Twig helper](#twig-helper)
- [Session invalidation on disable](#session-invalidation-on-disable)
- [Entity traits (optional)](#entity-traits-optional)
- [UI preferences](#ui-preferences)
  - [`<html>` data attributes](#html-data-attributes)
- [Product tour progress](#product-tour-progress)
- [Personal data export and erasure (GDPR)](#personal-data-export-and-erasure-gdpr)
  - [Export](#export)
  - [Erasure](#erasure)
  - [After the erasure commits (`AccountErasedEvent`, 1.22.0)](#after-the-erasure-commits-accounterasedevent-1220)
- [Session registry and limits](#session-registry-and-limits)
  - [How it works](#how-it-works)
  - [Pages](#pages)
  - [PHP API](#php-api)
  - [Audit events](#audit-events)
  - [Concurrent-session limit](#concurrent-session-limit)
  - [Device ids](#device-ids)
  - [Automatic sign-outs](#automatic-sign-outs)
  - [Revocations inside a transaction](#revocations-inside-a-transaction)
  - [Sessions that are not the request's own (1.11)](#sessions-that-are-not-the-requests-own-111)
  - [AuthKit hook points](#authkit-hook-points)
  - [Retention purge](#retention-purge)
  - [Personal data](#personal-data)
  - [Remember-me epoch](#remember-me-epoch)
  - [Host-defined revocation reasons](#host-defined-revocation-reasons)
  - [Signed-out JSON clients](#signed-out-json-clients)
  - [Deleting users](#deleting-users)
  - [Host with its own session UI](#host-with-its-own-session-ui)
- [Owner images (profile pictures, organization logos)](#owner-images-profile-pictures-organization-logos)
  - [Subject ids of users](#subject-ids-of-users)
  - [How it works](#how-it-works-1)
  - [Uploading from a controller](#uploading-from-a-controller)
  - [Form field](#form-field)
  - [Twig](#twig)
  - [Organization logos and other kinds](#organization-logos-and-other-kinds)
  - [Keeping the pointer on your own rows](#keeping-the-pointer-on-your-own-rows)
  - [Personal data](#personal-data-1)
  - [Audit](#audit)
  - [Worker mode](#worker-mode)
- [Account pause (1.25.0)](#account-pause-1250)
  - [Entity](#entity)
  - [Allowed routes](#allowed-routes)
  - [Guarding your own writes](#guarding-your-own-writes)
  - [Host checklist](#host-checklist)
  - [DDD host](#ddd-host)
- [Translation overrides (REQ-I18N-001)](#translation-overrides-req-i18n-001)
  - [Override in the application](#override-in-the-application)
- [Standard Symfony host](#standard-symfony-host)
- [Using it from a DDD / hexagonal application](#using-it-from-a-ddd--hexagonal-application)
  - [DDD host: XML mapping of the embeddables and trait fields](#ddd-host-xml-mapping-of-the-embeddables-and-trait-fields)
  - [DDD host: framework-free session ports](#ddd-host-framework-free-session-ports)
  - [Access checks by id (1.23.0)](#access-checks-by-id-1230)
- [AuthKit coexistence](#authkit-coexistence)
- [Forms in Twig (REQ-TWIG-005)](#forms-in-twig-req-twig-005)

## Configuration profiles

Since **1.1.0**, settings can be grouped under named **profiles** when the application has more than one user entity. Each profile maps a `user_class` to its own `account_status` and `last_activity` options.

The bundle resolves the profile automatically from the entity class at runtime. You can also pass a profile name explicitly to presence checks.

See [Configuration — Profiles](CONFIGURATION.md#profiles) for the YAML structure.

## Account status checker

When a profile has `account_status.enabled: true`, `AccountStatusUserChecker` applies to authenticated users of that profile's `user_class`.

The checker runs on **both** `checkPreAuth` and `checkPostAuth`, so disabled accounts are blocked for:

- Standard form / authenticator login (post-auth)
- AuthKit flows that call `Security::login()` — magic login, social, QR (pre-auth only)

The checker is attached automatically to **every security-enabled firewall** (no `user_checker` firewall option needed). At compile time the bundle tags it `security.user_checker.<firewall>` and points the firewall checker at Symfony’s per-firewall chain (`security.user_checker.chain.<firewall>`). If a firewall already sets its own `user_checker`, that service is kept in the same chain, so both run. Firewalls with `security: false` are untouched. Set `account_status.enabled: false` on every profile to opt out.

- Users with `enabled: false` (or the configured field) cannot authenticate — Symfony throws `DisabledException`.
- If the entity implements `AccountStatusInterface`, `isEnabled()` is used.
- Otherwise the configured property is read via the PropertyAccess component.

No application code is required beyond configuration and entity mapping.

## Last activity tracking

When a profile has `last_activity.enabled: true`, `LastActivitySubscriber` updates the configured timestamp field on authenticated HTTP requests for that user class (main request behind a security-enabled firewall). The column is written with a DQL `UPDATE` by identifier (no `flush()`): pending changes of other entities stay pending, and Doctrine lifecycle callbacks / entity listeners are not called for this write. When the field is not a mapped Doctrine column (a setter that writes another property), the subscriber writes the mapped columns that setter changed, with the same targeted `UPDATE` (since 1.14.1; it used to `flush()`). The bundle never flushes your EntityManager. The in-memory throttle is worker-safe under FrankenPHP without kernel reset; see [FRANKENPHP-WORKER-AUDIT.md](FRANKENPHP-WORKER-AUDIT.md).

Writes are throttled by `update_throttle` (seconds) to reduce database load.

## Online presence

Inject `UserPresenceResolver`:

```php
use Nowo\UserKitBundle\Presence\UserPresenceResolver;

final class UserDirectoryController
{
    public function __construct(
        private readonly UserPresenceResolver $presenceResolver,
    ) {
    }

    public function show(User $user): Response
    {
        $online = $this->presenceResolver->isOnline($user);
        // Or with an explicit profile name:
        // $online = $this->presenceResolver->isOnline($user, 'admin');

        // ...
    }
}
```

Returns `true` when `now - lastActivityAt <= online_threshold`; `false` when the timestamp is missing or the threshold is exceeded.

## Twig helper

When `twig: true` and `symfony/twig-bundle` is installed:

```twig
{% if user_is_online(user) %}
    <span class="badge bg-success">Online</span>
{% else %}
    <span class="badge bg-secondary">Offline</span>
{% endif %}

{# Optional explicit profile: #}
{# {% if user_is_online(admin, 'admin') %} ... {% endif %} #}
```

## Session invalidation on disable

When a profile sets `account_status.invalidate_sessions_on_disable: true`, `AccountDisabledListener` is registered as a Doctrine **entity listener** on that profile’s `user_class` (event `postUpdate`). When the configured enabled field changes from `true` to `false` in a flush, it calls `SessionInvalidatorInterface::invalidateSessionsForUser($user)`.

The default implementation, `DefaultSessionInvalidator`, is a **no-op**: Symfony has no generic API to find and destroy another user’s sessions, so nothing is cleared out of the box. The disabled user can no longer log in (see the checker above), but an already-open session stays valid until it expires unless you plug in a real invalidator, for example:

- **Database / Redis session store** — store the user identifier next to each session (e.g. a `user_id` column on a `PdoSessionHandler` table, or a Redis set per user) and delete those rows/keys.
- **Remember-me** — with persistent tokens, delete the user’s rows in `rememberme_token`.

```php
use Nowo\UserKitBundle\Session\SessionInvalidatorInterface;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

#[AsAlias(SessionInvalidatorInterface::class)]
final class PdoSessionInvalidator implements SessionInvalidatorInterface
{
    public function __construct(private readonly \PDO $pdo)
    {
    }

    public function invalidateSessionsForUser(object $user): void
    {
        $this->pdo->prepare('DELETE FROM sessions WHERE user_id = :id')->execute(['id' => $user->getId()]);
    }
}
```

The invalidator runs inside Doctrine `postUpdate`: do not call `flush()` from it.

Without a session store, you can still log disabled users out on their next request by making the user entity implement Symfony’s `EquatableInterface` and returning `false` from `isEqualTo()` when the refreshed user’s enabled flag differs from the one stored in the session; the firewall then drops the stale token.

## Entity traits (optional)

```php
use Nowo\UserKitBundle\Model\AccountStatusInterface;
use Nowo\UserKitBundle\Model\EnabledUserTrait;
use Nowo\UserKitBundle\Model\LastActivityInterface;
use Nowo\UserKitBundle\Model\LastActivityTrait;

#[ORM\Entity]
class User implements UserInterface, AccountStatusInterface, LastActivityInterface
{
    use EnabledUserTrait;
    use LastActivityTrait;
}
```

Customize field names via configuration (`account_status.field`, `last_activity.field`) when not using the default trait property names.

## UI preferences

Since **1.4.0**. Generic display preferences stored as columns on the user table: preferred locale, theme, content width, density, motion, font scale, contrast, sidebar and footer.

| Column | Type | Length | Nullable | PHP default | Choices (enum) |
| --- | --- | --- | --- | --- | --- |
| `preferred_locale` | string | 8 | yes | `null` (getter falls back to `en`) | free (trimmed, lower-cased) |
| `preferred_theme` | string | 8 | yes | `light` | `Theme`: `light`, `dark` |
| `preferred_content_width` | string | 8 | yes | `content` | `ContentWidth`: `narrow`, `content`, `wide`, `wider`, `full` |
| `preferred_ui_density` | string | 16 | yes | `comfortable` | `UiDensity`: `comfortable`, `compact` |
| `preferred_motion` | string | 16 | yes | `system` | `Motion`: `system`, `reduce`, `full` |
| `preferred_font_scale` | string | 8 | yes | `md` | `FontScale`: `sm`, `md`, `lg` |
| `preferred_contrast` | string | 8 | yes | `system` | `Contrast`: `system`, `more` |
| `preferred_sidebar` | string | 16 | yes | `expanded` | `SidebarMode`: `expanded`, `rail`, `collapsed` |
| `preferred_footer` | string | 16 | yes | `scroll` | `FooterMode`: `scroll`, `fixed` |

Column names are explicit (independent of the Doctrine naming strategy) and there is no database default. The enums live in `Nowo\UserKitBundle\Model\Preference\` and expose `DEFAULT`, `values()` and `normalize()`.

**Option A — ready-made embeddable** (requires the [Doctrine mapping entry](CONFIGURATION.md#doctrine-mapping-for-the-kit-embeddables)):

```php
use Nowo\UserKitBundle\Model\UiPreferences;

#[ORM\Entity]
class User
{
    #[ORM\Embedded(class: UiPreferences::class, columnPrefix: false)]
    private UiPreferences $uiPreferences;

    public function __construct()
    {
        $this->uiPreferences = new UiPreferences();
    }

    public function getUiPreferences(): UiPreferences
    {
        return $this->uiPreferences;
    }
}
```

**Option B — trait in your own embeddable or entity**, next to host-specific columns (same column names, so switching between A and B needs no migration):

```php
use Nowo\UserKitBundle\Model\UiPreferencesInterface;
use Nowo\UserKitBundle\Model\UiPreferencesTrait;

#[ORM\Embeddable]
class UserUiPreferences implements UiPreferencesInterface
{
    use UiPreferencesTrait;

    #[ORM\Column(options: ['default' => true])]
    private bool $pushNotificationsEnabled = true; // host-only column
}
```

API (from `UiPreferencesTrait`):

- `getPreferred*()` always returns a valid choice; `getPreferred*Raw()` returns the stored value (nullable).
- `setPreferred*(Enum|string|null)` trims and lower-cases strings; unknown values are stored as `null` (no exception), so raw form / AJAX input can be passed as-is. Setters return `static`.
- `applyMissingUiPreferences(string $defaultLocale = 'en')` fills null columns with the defaults (call it from a `prePersist` listener so new accounts store concrete values).
- `resetUiPreferences()` clears every column (GDPR erasure).

### `<html>` data attributes

`user_ui_html_attributes(subject, {resolved: false})` prints the attributes read by a pre-paint theme boot script. `subject` is a `UiPreferencesInterface` or a user exposing `getUiPreferences()`; guests (`null`) or users without preferences print nothing.

```twig
<html lang="{{ app.request.locale }}" {{ user_ui_html_attributes(app.user) }}>
```

| Attribute | Value |
| --- | --- |
| `data-footer-fixed` | `1`, only when the footer preference is `fixed` |
| `data-theme`, `data-user-theme` | theme |
| `data-user-density` | density |
| `data-user-motion` | motion |
| `data-user-font-scale` | font scale |
| `data-user-contrast` | contrast |
| `data-user-sidebar` | sidebar mode |
| `data-user-footer` | footer mode |
| with `resolved: true` also `data-ui-density`, `data-motion`, `data-font-scale`, `data-contrast`, `data-content-width` | the resolved values, for pages rendered without the boot script |

The boot script reads the `data-user-*` inputs and writes the resolved attributes (`data-theme`, `data-ui-density`, `data-motion`, `data-font-scale`, `data-contrast`) that CSS selects on; the names match the existing Beacon contract and the planned UiKit theme boot. Outside Twig, use the `UiPreferencesHtmlAttributes` service (`build()` returns the array, `render()` the escaped string).

## Product tour progress

Since **1.4.0**. Seen-page tracking for product tours (the tour driver and step content stay in the application):

| Column | Type | Nullable |
| --- | --- | --- |
| `product_tour_seen_at` | `datetime_immutable` | yes — set when every tour is done or suppressed |
| `product_tour_seen_pages` | `json` | yes — list of completed tour page ids |

Use the ready-made `ProductTourProgress` embeddable (`#[ORM\Embedded(class: ProductTourProgress::class, columnPrefix: false)]`) or `ProductTourProgressTrait` in your own class. Tour page ids are strings or backed enums. The host catalog is passed as `$knownPages`, or declared once by overriding `productTourPages()` in the class using the trait:

```php
#[ORM\Embeddable]
class UserUiPreferences implements UiPreferencesInterface, ProductTourProgressInterface
{
    use ProductTourProgressTrait;
    use UiPreferencesTrait;

    protected function productTourPages(): array
    {
        return ProductTourPage::cases(); // host enum
    }
}

$preferences->markPageSeen(ProductTourPage::Dashboard); // sets product_tour_seen_at once every page is seen
$preferences->hasSeenPage('dashboard');
$preferences->getEnabledPages();                         // pages whose tour should still auto-start
$preferences->syncEnabledPages($form->get('pages')->getData()); // settings form: "replay these tours"
$preferences->markProductTourSeen();                     // suppress every tour
$preferences->clearProductTourSeen();
```

Without a catalog, `markPageSeen()` / `hasSeenPage()` accept any id; `getEnabledPages()` and `syncEnabledPages()` need one and throw `LogicException` otherwise.

`ModelResolver::uiPreferences($user)` and `ModelResolver::productTour($user)` find the models on a user (the user itself, or `getUiPreferences()` / `getProductTourProgress()` / `getProductTour()`).

## Personal data export and erasure (GDPR)

> **High load (1.19.0):** the erasure runs as one unit of work of UserKit's own transaction runner; a deadlock or lock
> wait is a `UserKitStorageFailure`, answered 409 + `Retry-After` + `CONFLICT_001` since 1.21.0 (503 up to 1.20). A unique
> violation raised by your erasers is rethrown as it is since 1.21.0 (a `UserKitConflict`, 409, up to 1.20). See
> [CONCURRENCY](CONCURRENCY.md) and [HIGH-LOAD](HIGH-LOAD.md).

Since **1.5.0**, with `nowo_user_kit.personal_data.enabled: true`. The kit ships the orchestration (SPI, exporter, transactional eraser, guard hook); controllers, routes, confirmation forms and domain guards stay in the application.

| Tag (autoconfigured from the interface) | Interface | Role |
| --- | --- | --- |
| `nowo_user_kit.personal_data.export_provider` | `PersonalDataExportProviderInterface` | One section of the export document. |
| `nowo_user_kit.personal_data.eraser` | `PersonalDataEraserInterface` | Deletes / anonymises one kind of data. |
| `nowo_user_kit.personal_data.erasure_guard` | `ErasureGuardInterface` | Vetoes an erasure with a reason. |

Order is the tag priority (higher first; `#[AsTaggedItem(priority: …)]` or `tags: [{ name: …, priority: … }]`). Host services default to `0`; the built-ins use `-100` and below, so they come after host sections / erasers.

### Export

```php
use Nowo\UserKitBundle\PersonalData\PersonalDataExportProviderInterface;

final class AccountSectionProvider implements PersonalDataExportProviderInterface
{
    public function getSectionKey(): string { return 'account'; }

    public function supports(object $user): bool { return $user instanceof User; }

    public function export(object $user): array
    {
        return ['email' => $user->getEmail(), 'created_at' => $user->getCreatedAt()];
    }
}
```

`PersonalDataExporter::export($user)` returns (`exportJson()` encodes it):

```json
{
    "schema": "nowo-user-kit/personal-data",
    "version": 1,
    "exported_at": "2026-10-13T10:00:00+00:00",
    "sections": {
        "account": {"email": "jane@example.com", "created_at": "2026-01-01T00:00:00+00:00"},
        "account_status": {"enabled": true},
        "last_activity": {"last_activity_at": "2026-10-13T09:58:00+00:00"},
        "ui_preferences": {"preferred_locale": "en", "preferred_theme": "dark", "...": "..."},
        "product_tour": {"seen_at": null, "seen_pages": ["dashboard"]}
    }
}
```

Nested `DateTimeInterface` values become ATOM strings and enums their value (backed) or name. Section keys must be unique (`LogicException` otherwise); providers whose `supports()` returns false are skipped.

Built-in sections: `account_status` (`AccountStatusInterface` or the profile `account_status.field`), `last_activity` (`LastActivityInterface` or `last_activity.field`), `ui_preferences` and `product_tour` (the 1.4.0 models, found on the user or through `getUiPreferences()` / `getProductTourProgress()`).

### Erasure

```php
use Nowo\UserKitBundle\PersonalData\ErasureGuardInterface;
use Nowo\UserKitBundle\PersonalData\ErasureRequest;
use Nowo\UserKitBundle\PersonalData\ErasureVeto;

final class LastAdminGuard implements ErasureGuardInterface
{
    public function check(ErasureRequest $request): ?ErasureVeto
    {
        return $this->isLastAdmin($request->user) ? new ErasureVeto('last_admin') : null;
    }
}
```

```php
// Pre-flight for the privacy page: list<ErasureVeto> (nothing erased)
$vetoes = $eraser->check($user, $actor);

try {
    $erased = $eraser->erase($user, $actor, ['scope' => 'self']); // list of eraser keys that ran
} catch (ErasureVetoedException $e) {
    $this->addFlash('error', 'privacy.'.$e->getReasons()[0]);
}
```

`erase()` runs every guard first (any veto throws `ErasureVetoedException` with all vetoes, before anything changes), then every supporting eraser in priority order inside **one** Doctrine transaction on the connection of the user class's entity manager (since 1.19.0 a unit of work of UserKit's own transaction runner, `wrapInTransaction()` before), flushed once. An exception from an eraser rolls everything back: the database writes, the `remove()` calls of earlier erasers (cancelled) and the changes of the user entity (detached; a changed collection closes the manager until the next request). Erasers must not call `flush()` or open transactions; DBAL statements on the same connection join the transaction.

`ErasureRequest` carries `user`, `actor` (nullable) and `context` (free array); `isSelfService()` is true without an actor or when the actor is the user. Since **1.12** it also carries `originalIdentifier`: `getUserIdentifier()` captured before the first eraser runs, so an eraser that anonymises the e-mail does not hide the person from later erasers keyed by it; use `$request->identifier()` (the original identifier, else the current one). The `sessions` eraser passes it on as `context['original_identifier']` of its `UserSessionsRevokedEvent` (AuthKit's account switcher uses it). `ErasureVeto` has `reason` (stable code), `message` and `details` (e.g. the blocking projects).

Built-in erasers: `last_activity` (`clearLastActivityAt()`, provided by `LastActivityTrait` since 1.5.0), `ui_preferences` (`resetUiPreferences()` from `UiPreferencesTrait`), `product_tour` (`clearProductTourSeen()`). Account status is not changed by the kit: disabling / anonymising the account itself is a host eraser.

### After the erasure commits (`AccountErasedEvent`, 1.22.0)

Some work must not run inside the erasure transaction: another bundle that writes in transactions of its own and
refuses to run inside a foreign one, a remote API, a message to another service. Listen to
`Nowo\UserKitBundle\PersonalData\Event\AccountErasedEvent` instead of writing an eraser for it. UserKit dispatches it
**once per committed erasure, after the commit**:

| Where `erase()` runs | When the event fires |
| --- | --- |
| No transaction open (UserKit opens and commits its own) | Before `erase()` returns, after the commit |
| Inside your transaction (the erasure is a savepoint of it) | After your outermost commit, at the next boundary: Doctrine `postFlush`, `kernel.response`, `kernel.terminate`, `console.terminate`, the end of a Messenger message, `kernel.reset` |
| Your transaction rolls back, its commit fails, the connection is lost | Never |
| A savepoint enclosing the erasure is rolled back (a nested unit of yours fails) and your transaction commits the rest | Never |
| A nested unit (savepoint) is retried inside your open transaction | Once, for the attempt that survived, after your outermost commit |
| Your unit of work is replayed after a transient failure (transaction-doctrine runner, deadlock retry) | Once, for the attempt that committed |
| An eraser or a guard fails | Never (nothing was erased) |

Payload (personal data kept to what correlation needs):

| Property | Content |
| --- | --- |
| `user` | Deprecated since 1.23.0 (read `userType` / `userId`). The erased entity as the erasers left it (anonymised, possibly removed). Read your own correlation id from it (a UUID), never personal fields. |
| `userType`, `userId` | Doctrine root class and identifier, read **before** the erasers ran (the session registry's owner reference; the security identifier for a user that is not a mapped entity; null when neither is usable). The id is personal data too when it is the e-mail or another personal value (e.g. the e-mail as primary key): treat it like `originalIdentifier` then. |
| `originalIdentifier` | `getUserIdentifier()` before any eraser ran, often an e-mail: personal data, for data keyed by it only. Do not log or store it. |
| `erasers` | Keys of the erasers that ran, in order (what `erase()` returned). |
| `erasedAt` | When the erasers' unit of work succeeded (the bundle clock). |
| `selfService` | True without an actor or when the actor is the user. |
| `actorType`, `actorId` | Since 1.23.0: the actor's Doctrine root class and identifier, read before the erasers ran; null without an actor or when it cannot be mapped. |
| `occurredAt` | Since 1.23.0: the same instant as `erasedAt` (the name every UserKit event uses). |
| `context` | The free array passed to `erase()`: put the tenant or a reason code there (e.g. `['tenant' => 'acme', 'reason' => 'user_request']`). Never stored nor logged by the bundle; keep secrets out of it. |

Example: a host listener that anonymises another bundle's references to the person once the erasure is committed. The
other bundle runs its own transaction, which is allowed here: no transaction is open when the listener runs.

```php
use App\Entity\User;
use App\Privacy\ActorReferences; // your service, or another bundle's port
use Nowo\UserKitBundle\PersonalData\Event\AccountErasedEvent;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

#[AsEventListener]
final readonly class AnonymiseActorReferencesAfterErasure
{
    public function __construct(private ActorReferences $references)
    {
    }

    public function __invoke(AccountErasedEvent $event): void
    {
        if (!$event->user instanceof User) {
            return;
        }

        // Idempotent: run again, it replaces nothing.
        $this->references->anonymise($event->user->getUuid(), tenant: $event->context['tenant'] ?? null);
    }
}
```

Failures: a listener that throws is **logged** (error level, with the exception) and the **next listener still runs**.
The erasure stays committed and `erase()` neither throws nor returns anything else because of a listener (a listener
that runs at a later boundary cannot break that boundary either). So make listeners idempotent, and hand off to a
durable message (Messenger) what you cannot afford to lose if the process dies right after the commit or the listener
fails. Every listener runs: stopping propagation is not supported.

Do not flush the user's entity manager from a listener: a held event may be dispatched from Doctrine's `postFlush` of
that manager (flushing there is not supported by Doctrine). Write through your own entity manager or connection in a
transaction of its own, or dispatch a message.

Savepoints: UserKit follows the savepoint statements DBAL sends (`SAVEPOINT`, `RELEASE SAVEPOINT`,
`ROLLBACK TO SAVEPOINT`, and SQL Server's `SAVE` / `ROLLBACK TRANSACTION`), so an erasure undone by the rollback of an
enclosing savepoint fires nothing. A savepoint statement you send yourself through `executeQuery()` or a prepared
statement is not seen: send it with `executeStatement()` (as DBAL does), or roll back the whole transaction. A rollback
to a savepoint UserKit did not see drops every held effect of that transaction (logged as a warning). Leading and
trailing SQL comments (a query-comment middleware's tags) are ignored; a Doctrine middleware that rewrites SQL otherwise
must sit outside UserKit's (UserKit's closer to the driver), or UserKit does not recognise the savepoints.

Several connections: the event follows the connection of the user's entity manager only. When the erasure runs in
UserKit's own transaction it is dispatched as soon as that commits, even if your code holds a transaction open on
another connection at that moment.

If an earlier committed effect of UserKit's queue (a session revocation mark) fails while `erase()` releases it, the
event of the committed erasure is still dispatched and that failure is rethrown afterwards, as before. If the queue
stops following the erasure's transaction while the erasers run (it ended unseen), the event is not dispatched and an
error is logged with `userType` (not the id, which may be personal data).

Worker mode (FrankenPHP, kernel reset off): nothing is kept on a service. An event waiting for your commit is held by
UserKit's internal commit queue, which drops it at `kernel.reset` when that transaction never committed and dispatches
it there when it committed but no boundary ran yet; nothing leaks into the next request. UserKit never clears, resets
or closes your entity manager for it, and the 409 answers of lock conflicts are unchanged.

`erase()` refuses (`LogicException`, before anything is erased) to run inside a transaction whose commit UserKit cannot
follow: a connection outside the Doctrine registry, or a `PersonalDataEraser` you built by hand with an event
dispatcher but without the commit queue. With the bundle's wiring every Doctrine connection is followed.

Standard and DDD hosts: the event is a plain readonly class with no framework type in it; a DDD host maps it to its own
application event in an adapter listener (see [DDD host](#using-it-from-a-ddd--hexagonal-application)).

## Session registry and limits

> **High load (1.19.0):** the registry's writes are retried after a deadlock or lock wait, and sign-ins under a
> concurrent-session limit are serialised per user. See [HIGH-LOAD](HIGH-LOAD.md).

Since **1.9.0**, opt-in (`sessions.enabled: true`, see [CONFIGURATION](CONFIGURATION.md#session-registry-sessions)).
One row per signed-in browser session: users see where they are signed in and sign sessions out, administrators do the
same for any user, and an optional concurrent-session limit applies at sign-in. Revocation works with **any session
handler** (files, Redis, database, Memcached…): the registry is the source of truth, the session only carries a small
marker.

### How it works

```mermaid
sequenceDiagram
    participant B as Browser
    participant L as SessionRegistryListener
    participant R as Registry (user_kit_session)
    B->>L: POST /login (credentials OK)
    L->>R: reject_new? count live sessions (CheckPassportEvent)
    L->>R: evict_oldest? revoke oldest; insert row (LoginSuccessEvent)
    B->>L: GET /page (before the firewall)
    L->>R: revoked / gone / idle? → invalidate session, drop remember-me, flash
    B->>L: GET /page (after the firewall)
    L->>R: touch last_seen_at (at most once per touch_interval)
    Note over B,R: Revoking (page, API, password change…) marks the row;<br/>the session ends on its next request
```

- **Sign-in** (`LoginSuccessEvent`, stateful firewalls only): the previous row of the session goes, the limit is
  applied, the new session is registered (browser / OS names, network, optional device id).
- **Each request, before the firewall**: a session whose row is revoked (or gone), or that stayed idle longer than
  `idle_lifetime`, is signed out — session invalidated, token dropped, remember-me cookies removed from the request and
  cleared on the response, `sessions.signed_out.<reason>` flash (on `_stateless` routes too). The request goes on as a guest, so your firewall
  answers as usual (login redirect, 401…).
- **Each request, after the firewall**: `last_seen_at` is written at most once per `touch_interval`. A session that was
  signed in before the feature was enabled is registered on its next request.
- **Logout** (`LogoutEvent`): the row is deleted.
- Stateless firewalls are ignored. `_stateless` routes of a stateful firewall are **checked** (revocation, idle
  expiry) before the firewall, without counting as a session use, but never write the session: activity there does
  not refresh `last_seen_at`. While impersonating (`_switch_user`) the original user's session is the one tracked.
- One marker per firewall context and one row per (session, owner): a session signed in on two firewalls with
  separate contexts shows up for both owners, and revoking either row ends the whole session.
- Remember-me cookies: the cookie of every firewall is read from its `remember_me` configuration (name, path,
  domain, secure, SameSite) and cleared with those options; `sessions.remember_me_cookies` adds extra ones.

### Pages

Enable `sessions.web_ui.enabled` and import the routes (see [CONFIGURATION](CONFIGURATION.md#routes-and-access-control)):

- **My sessions** (`{path_prefix}`): device (browser on OS), network, signed in, last active, *This session* badge;
  *Sign out* on every other row and *Sign out all other sessions* in the header.
- **Administration** (`{admin_path_prefix}/{profile}/{user}`): one user's sessions, *Sign out* per row and
  *Sign out everywhere*. Link to it from your user page:

```twig
{% set sessions_url = user_kit_sessions_admin_path(user) %}
{% if sessions_url %}<a href="{{ sessions_url }}">{{ 'Sessions'|trans }}</a>{% endif %}
```

Both pages are UiKit list scaffolds; every action is a POST with a FormKit CSRF-only form (one token per action and
row) behind the UiKit confirm dialog, checked server-side (invalid or missing token → 403). Templates, view models and
overrides: [TEMPLATES](TEMPLATES.md).

### PHP API

`Nowo\UserKitBundle\Sessions\UserSessionManager` (public service):

```php
use Nowo\UserKitBundle\Sessions\Model\RevocationReason;
use Nowo\UserKitBundle\Sessions\UserSessionManager;

final class AccountSecurity
{
    public function __construct(private readonly UserSessionManager $sessions) {}

    public function afterTwoFactorChange(User $user, Request $request): void
    {
        // Everything but the current browser.
        $this->sessions->revokeOthers($user, $this->sessions->sessionHash($this->sessions->sessionRef($request)));
    }

    public function suspend(User $user, User $admin): void
    {
        $this->sessions->revokeAll($user, $admin);                              // reason "admin"
        // or: $this->sessions->revokeAll($user, null, RevocationReason::AccountChanged);
    }
}
```

| Method | Effect |
| --- | --- |
| `listFor($user)` | Live sessions (`Sessions\Entity\UserSession`), most recent first (≤ 200). |
| `revoke($user, $publicId, $actor = null, ?string $customReason = null, array $context = [], bool $invalidateRememberMe = false)` | One session (reason `signed_out`, or `admin` when `$actor` is someone else); with `invalidateRememberMe`, bumps the remember-me epoch too (see [Remember-me epoch](#remember-me-epoch)). |
| `revokeOthers($user, $currentHash, $actor = null, ?string $customReason = null, array $context = [])` | Every session but `$currentHash` (reason `others`); bumps the remember-me epoch when enabled. |
| `revokeAll($user, $actor = null, $reason = Everywhere, $except = null, ?string $customReason = null, array $context = [])` | Every session (reason `everywhere`, `admin` when `$actor` is someone else, or yours); bumps the remember-me epoch when enabled. |
| `revokeDevice($user, $deviceId, $except = null, $actor = null, ?string $customReason = null, array $context = [], bool $invalidateRememberMe = false)` | The sessions of one device (reason `device`); `invalidateRememberMe` as for `revoke()`. |
| `sessionRef($requestOrSession)` | HTTP-edge adapter (1.15): `SessionRef` of the current session, or null before it is registered. |
| `sessionHash(SessionRef\|string\|null $session)` | Registry hash of a `SessionRef` or raw session id (null for null); framework-free port `Sessions\SessionHashesInterface` (1.15). |
| `currentHash($requestOrSession)` | **Deprecated since 1.15** (removed in 2.0): `sessionHash(sessionRef($requestOrSession))`. |
| `limitFor($user)` | `SessionLimit` from the configured resolver (`maxSessions`, `policy`, `maxTrustedDevices`, `extra`). |
| `invalidatesRememberMe()` | Whether the epoch is enabled (revokeAll / revokeOthers, and revoke / revokeDevice with `invalidateRememberMe`, void remember-me cookies). |
| `forgetUser($user)` / `forgetOwner(SessionUser $owner, $user = null)` | Revoke, then delete every row of a user; the epoch is bumped, not deleted. |
| `forgetEpoch(SessionUser $owner)` | Delete the epoch, only once the user is gone (old cookies would work again). |

`RegistrySessionInvalidator` implements the existing `SessionInvalidatorInterface`: with `sessions.enabled` it becomes
the default invalidator (unless you aliased your own), so `account_status.invalidate_sessions_on_disable` really signs
a disabled account out.

### Audit events

Every mutation dispatches an event **after** the rows are written (the session id is never part of an event):

| Event | When |
| --- | --- |
| `Sessions\Event\UserSessionStartedEvent` | A session was registered (`atLogin` true at sign-in). |
| `Sessions\Event\UserSessionsRevokedEvent` | Sessions were revoked: `owner`, `actorRef` (the actor's owner reference; null for automatic ones), `reason`, `publicIds`, `occurredAt` (`user` / `actor` objects: deprecated since 1.23.0). Explicit user actions dispatch it even when nothing matched. For `password_changed` inside a transaction: after the outermost commit, see [Revocations inside a transaction](#revocations-inside-a-transaction). |
| `Sessions\Event\SessionLimitReachedEvent` | A sign-in hit the limit (`isRejected()`, `evicted` public ids). |
| `Sessions\Event\UserSessionsPurgedEvent` | The retention purge ran (`before`, `deleted`, `revokedBefore`). |
| `Sessions\Event\UserSessionsDeletedEvent` | Every row of a user was deleted (`forgetUser()` / user removal): `owner`, `user` (null after a Doctrine removal), `deleted`. |

`UserSessionsRevokedEvent` also carries `customReason`, `context` (host data of the call; never stored or logged by
the bundle) and `rememberMeInvalidated`; `reasonCode()` is the value stored on the rows.

Since 1.23.0 (DDD-host checklist B4) every event carries ids and `occurredAt` (the instant from the bundle's clock): the
owner is `owner` (a `SessionUser`: user class and id), the actor of a revocation `actorRef` (`byOther()` tells an
administrator's action from the user's own). The `user` / `actor` objects are deprecated; they stay filled until a 2.0.

```php
#[AsEventListener]
final class AuditSessionRevocations
{
    public function __construct(private readonly UserActionRecorder $audit) {}

    public function __invoke(UserSessionsRevokedEvent $event): void
    {
        $this->audit->record('sessions.revoked', $event->actorRef?->id, $event->owner->id, ['reason' => $event->reason->value, 'count' => $event->count(), 'at' => $event->occurredAt]);
    }
}
```

### Concurrent-session limit

`sessions.limit.max_sessions` / `policy` apply to everyone; for per-user limits implement
`SessionLimitResolverInterface` and set `sessions.limit.resolver` (called at sign-in only, never per request):

```php
final class PlanSessionLimits implements SessionLimitResolverInterface
{
    public function resolve(object $user): SessionLimit
    {
        return $user instanceof User && $user->isOnFreePlan()
            ? new SessionLimit(1, SessionLimitPolicy::RejectNew)
            : SessionLimit::unlimited();
    }
}
```

- `evict_oldest`: the sign-in succeeds; the least recently active sessions are revoked (reason `evicted`, their browsers
  see "You were signed out because you signed in elsewhere").
- `reject_new`: after the credentials are checked, the authenticator fails with `SessionLimitReachedException` (an
  already translated message, shown by `error.messageKey|trans(error.messageData, 'security')`). Signing in again from
  an already registered browser replaces its own session and is not refused. A `SessionLimitReachedEvent` listener may
  e-mail the user a signed link that calls `revokeAll()`, and replace the message with `setMessage()`.

Two sign-ins at exactly the same time may both pass the check (no lock); the next sign-in applies the limit again.

**Trusted devices.** UserKit keeps no trusted devices, so it does not enforce `maxTrustedDevices`: the value travels in
`SessionLimit` so that one resolver serves both limits. Return it from your resolver (or set
`limit.max_trusted_devices`) and check it where the host (or AuthKit) trusts a new device; `extra` carries any other
host-defined value:

```php
return new SessionLimit(5, SessionLimitPolicy::EvictOldest, maxTrustedDevices: 3, extra: ['plan' => 'pro']);

// where a device is about to be trusted:
$limit = $this->sessions->limitFor($user);
if ($limit->limitsTrustedDevices() && $this->devices->countTrusted($user) >= $limit->maxTrustedDevices) {
    // refuse, or untrust the oldest device and call $this->sessions->revokeDevice($user, $oldestId)
}
```

### Device ids

Implement `Sessions\Client\DeviceIdProviderInterface` (for example from a device-fingerprinting bundle) and set
`sessions.client.device_id_resolver`; then `revokeDevice($user, $deviceId)` ends that device's sessions (e.g. when its
trust is revoked). A device id is never a credential.

```php
use Nowo\UserKitBundle\Sessions\Client\DeviceIdProviderInterface;
use Nowo\UserKitBundle\Sessions\Model\DeviceContext;

final class DeviceCookieId implements DeviceIdProviderInterface
{
    public function deviceIdFor(DeviceContext $context): ?string
    {
        // Also: $context->header('X-Device-Id'), $context->clientIp, $context->userAgent.
        return $context->cookie('device_id');
    }
}
```

`DeviceContext` is a framework-free view of the request (client IP with trusted proxies applied, user agent, first
value of each header, cookies). It never holds the session cookie, the remember-me cookies (every firewall's and
`sessions.remember_me_cookies`, since 1.16) nor the `Authorization`, `Cookie` and `Proxy-Authorization` headers: a
provider that needs a credential is not a device id provider. Since 1.16 the header and cookie **values** are kept
outside the object's properties, so VarDumper / `dump()`, `var_export()`, `print_r()`, `(array)` and `json_encode()`
show the header and cookie names at most, never their values (1.15 showed the values through VarDumper,
`var_export()` and `(array)`). A `clone` of a context has no headers, cookies or attributes. The `Request`-typed `DeviceIdResolverInterface` still works and
is **deprecated since 1.15** (removed in 2.0); a service implementing both is called through `DeviceIdProviderInterface`.

**Request attributes (opt-in, 1.16).** `DeviceContext` carries no request attribute unless you name it in
`sessions.client.context_attributes` (default: none; exact names). A named attribute reaches the provider with its
**raw** value, objects included, through `$context->attribute('name')` (and `hasAttribute()`), for example the
`_device` attribute DeviceIntelligence sets:

```yaml
nowo_user_kit:
    sessions:
        client:
            device_id_resolver: App\Session\DeviceIdProvider
            context_attributes: ['_device']
```

```php
public function deviceIdFor(DeviceContext $context): ?string
{
    $device = $context->attribute('_device');

    // DeviceIntelligence 1.9: Request\DeviceContext::device() is a Device, its public `id` a DeviceId, `value` the string.
    return $device instanceof \Nowo\DeviceIntelligenceBundle\Request\DeviceContext ? $device->device()->id->value : null;
}
```

Name only what your provider needs (your responsibility). Entries must be strings (anything else fails the container
build). The values are kept outside the context's properties, so dumps, `var_export()`, `(array)` and `json_encode()`
never show them; a clone has none and the context still cannot be serialized. The attribute must already be on the request when the session is registered or touched (DeviceIntelligence
sets `_device` on `kernel.request`).

### Automatic sign-outs

- **Password change** (`sessions.password_change.revoke_sessions`, default on): a Doctrine `preUpdate` on the profile
  user classes notices the password field change (account page, reset by e-mail, admin, CLI); after the flush every
  other session of that user is revoked (reason `password_changed`); the session that changed it stays.
  Inside a longer transaction, see [Revocations inside a transaction](#revocations-inside-a-transaction).
- **Account disabled**: with `account_status.invalidate_sessions_on_disable: true`, every session (reason
  `account_disabled`).
- **Anything else** (roles removed, membership suspended…): call `revokeAll($user, null, RevocationReason::AccountChanged)`.

### Revocations inside a transaction

A rollback undoes the registry rows, but not a mark in the `cache` store or an event. So while a transaction is open on
the connection:

| | Inside a transaction | On rollback | With no transaction |
| --- | --- | --- | --- |
| Registry rows and the remember-me epoch | Written, in the transaction | Undone by the database | Written |
| Mark in the `cache` store, every reason | Waits for the outermost commit | Dropped | At once |
| `UserSessionsRevokedEvent`, `password_changed` | Waits for the outermost commit | Dropped | At once |
| `UserSessionsRevokedEvent`, any other reason | At once, in the transaction: its listeners take part in it | Stays fired | At once |

A nested commit is only a savepoint and does not count. A savepoint that rolls back while the outer transaction commits
drops the revocations it undid.

After the commit the waiting effects run on the next `postFlush` or `kernel.response`, or when you ask, unless another
transaction is open: a listener's writes must not depend on that later transaction. The end of the Messenger message,
`kernel.terminate` and `console.terminate` run them whatever is open.

```php
$connection->beginTransaction();
$user->setPassword($hash);
$entityManager->flush();
$connection->commit();
$sessions->releaseHeldRevocations(); // Optional in a request or command: for a script, or to have them right here.
```

With the registry on another connection than the users (`sessions.doctrine.entity_manager`), a password change inside a
transaction on the users' connection revokes after that transaction commits, rows included, since they could not follow
its rollback.

### Sessions that are not the request's own (1.11)

AuthKitBundle's account switcher (1.34, `multi_account`) keeps one session per signed-in account in a browser and
parks the inactive ones. Each parked session keeps its own registry row (*My sessions* lists it as another session of
the same browser), its idle expiry, limits and revocations. The API it uses, also available to hosts:

| Method | Effect |
| --- | --- |
| `sessionState($sessionId, $user)` | `SessionState` (`status`: `live`, `revoked` + `reason`, `expired`, `unknown`; `lastSeenAt`). Same verdict as the early check of that session's next request: idle longer than `idle_lifetime` + `touch_interval` is `expired`; the revocation store is consulted (1.11.1), so with the database store a session without a row is `revoked`. `unknown`: empty id, unregistrable user, or no row and no marker (cache store). Never exposes the hash |
| `sessionStates([[$sessionId, $user], …])` | The same for several sessions (one query per owner), in input order |
| `endSession($sessionId, $user)` | Signs a session out like a logout: the owner's row is deleted, no event. The caller destroys the session data |
| `rekey($session, $previousId)` | After `$session->migrate()` outside a sign-in, moves the rows of the session's markers to the new id at once |
| `adopt($request, $user)` | After a sign-in failed and the session went back to `$user`: registers it at once in the request's firewall context, see below |

**Undoing a failed sign-in.** The sign-in deleted the earlier row and marker, so until its next stateful request the
session would be out of reach of revocation and idle expiry. Once the earlier token and session attributes are back and
any transaction of the sign-in has ended, call `adopt()` with the same request:

| What happened to the earlier session | Result |
| --- | --- |
| Row deleted by the sign-in, live at that moment | A new row and marker; `UserSessionStartedEvent` with `atLogin: false` |
| Row brought back by a rollback | The row follows the new session id (same public id and creation time), no event |
| Revoked before the sign-in deleted its row, or revoked in the row a rollback brought back | Registered as revoked with that reason: its next request signs it out, no event |
| A marker of `$user` whose row is gone, and this request's sign-in did not delete it | Registered as revoked (`signed_out`), as the early check would decide |

No limit and no eviction, since it is the same session. It does nothing without a session, on a stateless route or
firewall, for a user the registry cannot own, when the marker is already right, and while a sign-in of this context is
pending. A revocation landing after the delete and before this call can be missed: see
[SECURITY](SECURITY.md#threat-model).

**Pending sign-ins (second factor).** A sign-in whose token is not final yet (AuthKit MFA: the code is still to be
entered) is not registered at `LoginSuccessEvent`. Mark such a token by implementing
`Nowo\UserKitBundle\Security\PendingAuthenticationTokenInterface`, or, from a package that cannot depend on UserKit,
by setting its attribute `nowo.authentication_pending` to `true` on a token **without roles** (a token with roles is
never pending). Nothing is registered or touched while it lasts; the first request after the token became final
registers the session as a sign-in (`evict_oldest` applies there, `UserSessionStartedEvent::$atLogin` is true).
`reject_new` runs at the first factor (after the credentials) and again at completion: parallel pending sign-ins
cannot exceed the limit, the browser over it is signed out with the limit message.

Revoking a parked session (one row, *sign out everywhere*, password change, disable) makes it `revoked`: the switcher
drops that account only. A session id is a secret: never log it or store it in clear (AuthKit seals it).

### AuthKit hook points

AuthKit needs no change for the core features: its form login / remember-me / logout go through the Symfony security
events the registry listens to, and its password reset changes the password field (automatic sign-out). Optional
integrations an AuthKit (or host) release can add on top:

- after enabling / disabling 2FA, offer "sign out the other sessions" → `revokeOthers($user, $currentHash)`;
- on `SessionLimitReachedEvent` (`reject_new`), render "you are signed in on N devices" with a signed e-mail link whose
  controller calls `revokeAll($user)`;
- when a trusted device is revoked, `revokeDevice($user, $deviceId)`.

### Retention purge

Run the purge daily (cron or Symfony Scheduler); it deletes the rows not seen for `idle_lifetime` + `touch_interval`
(expired sessions, and revoked sessions that never came back), in batches:

```bash
php bin/console nowo:user-kit:sessions:purge --batch-size=1000
```

With `sessions.purge.revoked_retention` (seconds), revoked rows follow their own rule: deleted once revoked for that
long, whatever their last activity — longer to keep a "recently signed out" audit view, or `0` to drop them on the next
run. A purged revoked row still signs its browser out (database store: a missing row fails closed).

### Personal data

With `personal_data.enabled`, the export gets a `sessions` section (browser, OS, stored IP form, device id, dates,
revocation; never the hash) and the eraser `sessions` signs every session out and deletes the rows. The remember-me
epoch row (owner type, id, a timestamp) is kept while the user exists, so old remember-me cookies stay refused.

### Remember-me epoch

By default a copied or long-lived remember-me cookie signs back in after a revocation (it starts a **new**, visible
session). With `sessions.remember_me_epoch.enabled: true`, `revokeAll()` and `revokeOthers()` (pages, password change,
account disabled, your own calls) — and `revoke()` / `revokeDevice()` called with `invalidateRememberMe: true` — move
the user's epoch to the next whole second, and every remember-me cookie issued before it is refused — also for a
browser whose registry row was already purged or garbage-collected:

- the built-in remember-me handler of every firewall is wrapped by `Sessions\Epoch\EpochRememberMeHandler`. Signature
  cookies: issue time = signed expiry − `remember_me.lifetime`; when that lies more than 60 s in the future (the cookie
  was signed under a longer lifetime than today's) the issue time is unknown and the cookie is refused once the user
  has an epoch. Persistent cookies (`token_provider`): the token's server-side `lastUsed`. A refused cookie is an
  authentication failure, so Symfony clears it;
- the epoch is the **next whole second** (cookies carry whole seconds), so a cookie issued earlier in the revocation's
  second is refused too. Keep the servers' clocks in sync (NTP): skew widens or narrows that edge;
- the kept session (`revokeOthers`, `revokeAll(..., except: $hash)`, or the caller's current session for
  `revoke()` / `revokeDevice()` with `invalidateRememberMe`) gets a fresh remember-me cookie from the epoch second on:
  on the same response when that second has passed, else on its next request. Only when its request carries the
  firewall's cookie, and only for the firewall of that request (the epoch spans firewalls: the user's cookies of other
  firewalls are refused, and those browsers sign in again);
- **sign out one device so that it sticks**: `revoke($user, $publicId, invalidateRememberMe: true)` (or
  `revokeDevice(..., invalidateRememberMe: true)`). Plain `revoke()` leaves the revoked device's remember-me cookie
  valid for a cookie-only replay (it cannot be told apart from the user's other cookies). With the flag, the cookies of
  the user's **other** devices are voided too: those devices keep their current sessions but must sign in again once
  their sessions expire. Use it for "this wasn't me" / "sign out this device"; per-device remember-me revocation (token
  series linked to the session row, persistent handler only) is planned for 1.11;
- custom `remember_me.service` handlers are not wrapped: add a changing property to `signature_properties` instead;
- the epoch lives in `user_kit_session_epoch` (one row per user), or in your `SessionEpochStoreInterface` service
  (`remember_me_epoch.store`) — e.g. a `sessionEpoch` column of your user, which you may also list in
  `remember_me.signature_properties`.

Lowering `remember_me.lifetime` partially (e.g. one year to six months) still lets a pre-change cookie issued shortly
before an epoch look newer than it is (its derived issue time is shifted by the difference but not into the future).
After lowering the lifetime because of an incident, rotate the remember-me `secret` as well (every signature cookie
becomes invalid).

### Host-defined revocation reasons

The built-in reasons (`RevocationReason`) cover the bundle's own sign-outs. Pass a host reason and free-form context to
any revoke method; the reason is stored instead of the built-in one (32 characters, `^[a-z][a-z0-9_]{0,31}$`, not a
built-in value) and the signed-out browser gets `sessions.signed_out.<reason>` when you translate it (else the generic
message):

```php
$this->sessions->revokeAll($user, $actor, RevocationReason::AccountChanged, customReason: 'link', context: ['provider' => 'github']);
```

```yaml
# translations/NowoUserKitBundle.en.yaml
sessions:
    signed_out:
        link: 'You were signed out because your account was linked to another one.'
```

`UserSessionsRevokedEvent::$reason` stays the built-in category (`account_changed` above); `customReason`, `context` and
`reasonCode()` carry the rest. Keep secrets out of `context`: listeners may log it.

### Signed-out JSON clients

By default the early check signs a revoked session out and lets the request go on as a guest, so the firewall answers
(login redirect, or your entry point). With `sessions.early_check.json_response: true`, XHR requests and requests that
prefer JSON (`Accept: application/json`, `_format: json`) get `401 {"error":"session_signed_out"}` right away; HTML
requests are unchanged.

### Deleting users

The registry table has no foreign key to your user tables. When you delete a user, either call
`UserSessionManager::forgetUser($user)` before the removal (revokes the live sessions — `UserSessionsRevokedEvent`,
reason `account_changed` — deletes every row, bumps the epoch, dispatches `UserSessionsDeletedEvent`; call
`forgetEpoch($owner)` once the user is gone), or enable `sessions.user_removal.delete_sessions`: a Doctrine
`preRemove` entity listener on each profile user class remembers the owner and the rows go after the flush that really
removed the user (a cleared unit of work or an entity persisted again cancels it), and the epoch goes too. Without either, the rows are purged
after `idle_lifetime` + `touch_interval` and their sessions are signed out (the user cannot be refreshed).

### Host with its own session UI

Hosts that render their own "Devices / sessions" screens keep `web_ui.enabled: false` (no route, no template) and use
the PHP API:

```php
final class DevicesController
{
    public function __construct(private readonly UserSessionManager $sessions) {}

    public function list(Request $request, #[CurrentUser] User $user): Response
    {
        $current = $this->sessions->sessionHash($this->sessions->sessionRef($request));
        $rows    = array_map(static fn (UserSession $s): array => [
            'id'        => $s->getPublicId(),               // opaque, safe in URLs and forms
            'browser'   => $s->getBrowser(),
            'os'        => $s->getOs(),
            'ip'        => $s->hasDisplayableIp() ? $s->getIp() : null,
            'last_seen' => $s->getLastSeenAt(),
            'current'   => $current !== null && hash_equals($s->getSessionHash(), $current),
        ], $this->sessions->listFor($user));
        // never pass the session hash (or the entity) to the template
        // ...render $rows
    }

    public function signOut(Request $request, #[CurrentUser] User $user, string $id): Response
    {
        // your CSRF check (one token id per action and row), then
        // ("this wasn't me" / "sign out this device" that sticks: also void the remember-me cookies of the user,
        //  this browser gets a fresh one; the user's other devices sign in again when their sessions expire):
        $this->sessions->revoke($user, $id, invalidateRememberMe: true);   // false → 404
    }

    public function signOutOthers(Request $request, #[CurrentUser] User $user): Response
    {
        // your CSRF check, then (also refreshes this browser's remember-me cookie with the epoch):
        $this->sessions->revokeOthers($user, $this->sessions->sessionHash($this->sessions->sessionRef($request)), customReason: 'link');
    }
}
```

Checklist for such hosts: scope every action to the signed-in user (the manager already filters by owner), one CSRF
token per action and row, `Cache-Control: no-store` on the pages, never expose `getSessionHash()`, enforce
`limitFor($user)->maxTrustedDevices` where devices are trusted, listen to `UserSessionsRevokedEvent` for the audit log,
and enable `remember_me_epoch` so "sign out everywhere" also voids remember-me cookies. Without `invalidateRememberMe`,
signing out one device does not void its remember-me cookie (see [Remember-me epoch](#remember-me-epoch)).

## Owner images (profile pictures, organization logos)

Since 1.18, opt-in (`owner_images.enabled`). Each subject gets one square image per **kind**: a user's profile picture
(`avatar`), an organization's logo (`org_logo`), its dark-theme logo (`org_logo_dark`), a project icon, and so on. The
bundle owns the port, the Twig helpers, the form field and the GDPR hooks. **StorageKitBundle 1.6.1+ (1.x or 2.x)** stores the files
by default, or you plug in your own storage.

```bash
composer require nowo-tech/storage-kit-bundle   # 1.6.1+ or 2.x, the default storage
```

```yaml
# config/packages/nowo_user_kit.yaml
nowo_user_kit:
    owner_images:
        enabled: true
        kinds:
            avatar:        { subject: user,  read: authenticated, shape: circle }
            org_logo:      { subject: other, read: public }
            org_logo_dark: { subject: other, read: public }
        access: App\Organization\OrganizationImageAccess   # needed for "other" kinds (see below)
        # user_class: App\Entity\User   # default: the user_class of your only profile (required with several)
```

### Subject ids of users

`OwnerImageSubjects::idOf($user)` gives the subject id of a user:

- a user implementing `OwnerImageSubjectInterface` says it itself (`getOwnerImageSubjectId()`);
- an instance of `owner_images.user_class` (default: the `user_class` of your only profile) gets its Doctrine
  identifier, else its user identifier;
- any other object gets **none**: it has no image of its own, may change none and its export / erasure skip owner
  images.

The bare identifier says nothing about the class, so it is used for one class only: with two user classes whose ids
overlap (`Admin#42` and `Customer#42`), a shared subject would let one change, export or erase the other's picture.
With several user classes (several profiles, a Doctrine plus an LDAP or in-memory provider), set `user_class` to the
one whose identifier is the subject id, and implement `OwnerImageSubjectInterface` on the others with ids unique
across all of them (e.g. `admin:42`). Always pass `idOf($user)` (or your interface value) as the subject of a `user`
kind: the default access compares it with the actor's.

### How it works

| Piece | Default | Replace with |
|---|---|---|
| `OwnerImagesInterface` (service `OwnerImages`) | upload / remove / forget / URLs | — (the port your code calls) |
| `Access\OwnerImageAccessInterface` | `DefaultOwnerImageAccess`: a `user` kind may be changed by that user only. Nobody may change an `other` kind. Reading follows `read` | `owner_images.access` |
| `Pointer\OwnerImagePointerStoreInterface` | `DbalOwnerImagePointerStore`: the bundle table `user_kit_owner_image` | `owner_images.pointer_store` (e.g. a column on your own rows) |
| `Storage\OwnerImageStorageInterface` | `StorageKitOwnerImageStorage` (StorageKit 1.6+) | `owner_images.storage` |

On upload, the checks run in an order that leaves nothing behind when the upload is refused:

1. The kind is known and the subject id is valid. Subject ids are 1–64 characters `[A-Za-z0-9_.:-]` (UUIDs, integers, slugs), matched byte for byte.
2. The actor may change this image: `writableTarget()` returns the bucket scope and the usage owner.
3. The storage checks and stores the image.
4. The pointer is written. If that write fails, the new file is removed.
5. The storage reference is updated, and the previous file is deleted at once.
6. `OwnerImageChangedEvent` is dispatched, carrying ids only (kind, subject, new and previous file id, actor id; since 1.23.0 `occurredAt`).

With StorageKit, each kind is a square-only StorageKit file context of the same name:

- **File checks.** PNG, JPEG or still WebP, decided by content only: SVG, GIF, HTML and animated WebP are refused. `upload.square.max_bytes` (default 2 MiB) is checked before anything is parsed. `upload.max_pixels` and the memory budget are read from the header before decoding.
- **Stored squares.** The file is re-encoded as WebP squares of 256 / 128 / 64 px, which drops EXIF, GPS and any appended payload. It is stored under a random server-side key.
- **Serving.** Files are served by StorageKit's `GET /storage/files/{uuid}/{variant}`, which asks your access service who may read. Missing and forbidden both answer 404. StorageKit's generic upload endpoint refuses these contexts.

### Uploading from a controller

Keep your own CSRF check and rate limit (StorageKit's square upload has no limiter of its own). Call `upload()` and
`remove()` outside your transaction: they delete the previous file from the bucket at once. Then pass the bytes:

```php
use Nowo\UserKitBundle\OwnerImage\OwnerImageRefused;
use Nowo\UserKitBundle\OwnerImage\OwnerImagesInterface;
use Nowo\UserKitBundle\OwnerImage\OwnerImageSubjects;

#[Route('/account/avatar', methods: ['POST'])]
public function avatar(Request $request, OwnerImagesInterface $images, OwnerImageSubjects $subjects, #[CurrentUser] User $user): Response
{
    // The subject of a "user" kind is idOf($user): the Doctrine identifier of a user_class instance, or the value of
    // OwnerImageSubjectInterface when User implements it (e.g. a UUID column that is not the primary key).
    $subjectId = $subjects->idOf($user) ?? throw $this->createAccessDeniedException();
    $form      = $this->createFormBuilder()
        ->add('image', OwnerImageType::class, ['kind' => 'avatar', 'subject_id' => $subjectId])
        ->getForm()
        ->handleRequest($request);
    if ($form->isSubmitted() && $form->isValid() && ($file = $form->get('image')->getData()) instanceof UploadedFile) {
        try {
            $images->upload($user, 'avatar', $subjectId, (string) file_get_contents($file->getPathname()), $file->getClientOriginalName());
            $this->addFlash('success', 'Saved.');
        } catch (OwnerImageRefused $e) {
            $this->addFlash('error', 'owner_image.error.' . $e->reason); // domain NowoUserKitBundle, 7 locales
        }
    }

    return $this->redirectToRoute('account_profile');
}
```

The other calls:

- `remove($actor, $kind, $subjectId)` removes the image, with the same access check.
- `forget($kind, $subjectId)` drops it without an access check and without a bucket call: the file is no longer served at once and the next StorageKit purge deletes it. Use it when you delete an organization, inside your transaction.
- `fileIds($kind, $ids)` loads the pointers of a list in one call.
- `url()` / `fileUrl()` return the URL of the smallest square at least twice the displayed width.
- `ready($actor, $kind, $id)` tells whether the actor may upload, a bucket is usable and PHP GD encodes WebP (without it StorageKit refuses every square image with `off`).
- `maxBytes()` returns the byte limit.

Refusal reasons: `type`, `size`, `pixels`, `empty`, `kind`, `forbidden`, `off`, `limit`, `storage`.

### Form field

`OwnerImageType` (options `kind`, `subject_id`, `crop_max`) is an unmapped `FileType` that accepts PNG, JPEG or WebP.
With UiKit 2.47+ it renders as the image input box (the stored image, Replace / Undo, drag and drop) with the
client-side crop step. The crop frame is a circle for `circle` kinds, at most `crop_max` px, and aims 5 % under the
storage byte limit. The server checks every upload again.

### Twig

```twig
{{ user_avatar(app.user, 'sm') }}                                  {# the avatar_kind of a user object #}
{{ owner_image('org_logo', organization.uuid, 'lg', organization.name, organization.initials, class: 'org-logo') }}
{{ owner_image_preload('avatar', members|map(m => m.uuid)) }}      {# one query for a whole list #}
{{ owner_image_url('avatar', user.uuid) }}                         {# URL or null #}
{% if owner_image_ready('org_logo', organization.uuid) %}…{% endif %}
```

- Sizes are named in `owner_images.twig.sizes`: default `xs` 24, `sm` 30, `md` 36 and `lg` 56 CSS px.
- When there is no image, the helpers print an initials bubble: `<span class="nowo-user-kit-owner-image nowo-user-kit-owner-image--{size} nowo-user-kit-owner-image--initials">`. Style it with your CSS.
- An empty `alt` hides the image from assistive technology. Use it when the name is printed next to the image.
- Subject id and initials come from `OwnerImageSubjectInterface` when your user implements it. Otherwise the subject id is the Doctrine identifier (or the user identifier) of a `user_class` instance (see [Subject ids of users](#subject-ids-of-users)), and the initials are the first letter of the user identifier. `user_avatar()` of any other user shows the initials.

### Organization logos and other kinds

Implement the access port. It works by id, so no entity is needed:

```php
final readonly class OrganizationImageAccess implements OwnerImageAccessInterface
{
    public function __construct(private Memberships $memberships, private OwnerImageSubjects $subjects) {}

    public function writableTarget(object $actor, OwnerImageKind $kind, string $subjectId): ?OwnerImageTarget
    {
        $actorId = $this->subjects->idOf($actor);
        if ($kind->isUserKind()) {
            return $actorId === $subjectId ? new OwnerImageTarget(null, $subjectId) : null;
        }

        // The organization's own bucket (StorageKit scope), counted against the organization.
        return $this->memberships->manages($actorId, $subjectId) ? new OwnerImageTarget('org-' . $subjectId, $subjectId) : null;
    }

    public function readable(?object $viewer, OwnerImageKind $kind, array $subjectIds): array
    {
        return $kind->read === OwnerImageKind::READ_PUBLIC || $viewer !== null ? $subjectIds : [];
    }
}
```

### Keeping the pointer on your own rows

Since 1.20 the bundle can keep each kind's pointer in a column of the owner's own row. There is then no pointer table,
and a list whose rows are already loaded needs no extra query. Set `pointer_store: column` and map every kind:

```yaml
nowo_user_kit:
    owner_images:
        enabled: true
        pointer_store: column
        kinds:
            avatar:
                subject: user
                shape: circle
                # The user's own column; subject_field: the field that holds the subject id (default: the identifier).
                pointer: { entity: App\Entity\User, field: avatarFileUuid, subject_field: uuid }
            org_logo:
                pointer: { entity: App\Entity\Organization, field: logoFileUuid, subject_field: uuid }
```

- `entity` is the root entity of the table. `field` is a nullable string column for the image id (at least 64
  characters). `subject_field` holds the subject id; give it a unique key. Wrong classes or properties fail the
  container build, and the store checks the Doctrine mapping again when it runs, so XML mappings are covered too.
- Reads: when `subject_field` holds one row per subject id (the single identifier, a `unique: true` column or the only
  column of a unique constraint), a loaded entity (managed and initialised) answers from the identity map, as the
  request sees it. Otherwise the database counts the rows. The other subjects are read with one query per 500 ids.
  A lazy proxy is not loaded.
- Writes: one DBAL `UPDATE` of the subject's own row, matched by its identifier and the exact subject id, inside a
  transaction (a savepoint within yours) with the row locked. The image it replaced is read under that lock. The
  application's entity manager is never flushed. The statement bypasses the ORM: no lifecycle callbacks, no entity
  listeners, and no `#[ORM\Version]` increment.
- Loaded entities are updated only when the row really changed, so a write that changes nothing leaves your pending
  value of the field alone. Outside a transaction the new value is also the entity's original value, so your next
  flush writes nothing for it. Inside your transaction the original stays the previous value, and the unit of work
  still sees the field as changed. After a commit, your next flush writes the same value again. **After a rollback,
  reload (`refresh()`) or clear the entity**: it still holds the rolled-back value.
- Tenant safety: rows are compared byte for byte after they are read. On a folding collation, `ORG-1` never reads
  or writes `org-1`'s image. A subject id that matches two rows writes nothing (`UserKitConflict`, 409). A subject
  with no row cannot get an image: the upload is refused and the new file is removed.
- Nothing is kept between calls (worker mode). The metadata and the entity manager are looked up again on every
  call, so a write unit that clears its entity manager between attempts is safe.

You can still implement `OwnerImagePointerStoreInterface` yourself and set `owner_images.pointer_store` to its
service id. Write with your own explicit transaction or DBAL statement, never by flushing someone else's unit of work.

### Personal data

With `personal_data.enabled`, the export gets a section `owner_images` (file id and URL per `user` kind). The erasure
forgets the person's own images: no bucket call inside the erasure transaction, the files are no longer served at once,
and the next StorageKit purge deletes them. Logos the person uploaded stay, because they belong to the organization.
Both only see users that have a subject id (see [Subject ids of users](#subject-ids-of-users)).

### Audit

Outside a transaction StorageKit records `file_uploaded`, `file_removed` and `file_expired` itself. Inside one (the
GDPR erasure, or a call you wrap in your own transaction) those events wait for the outermost commit on UserKit's
commit queue, which exists with `sessions.enabled`, and are dropped on rollback. Without it they are not recorded for
calls made inside a transaction; `OwnerImageChangedEvent` (upload / remove) is dispatched either way.

#### AuditKit action log (1.20)

`owner_images.audit: true` writes one row to AuditKit's action log for each `OwnerImageChangedEvent`. It needs
`nowo-tech/audit-kit-bundle` 1.15+ with `nowo_audit_kit.action_log.entity_class` set, and with
`nowo_audit_kit.action_log.flush_mode: isolated`. Otherwise the container does not compile: in AuditKit's default
`host` mode every audit row would flush your pending changes, and would close your entity manager if the row failed.

```yaml
nowo_audit_kit:
    action_log:
        entity_class: App\Entity\UserAction
        flush_mode: isolated   # required by owner_images.audit
```

```yaml
nowo_user_kit:
    owner_images:
        audit:
            enabled: true
            # Action log of user relations (AbstractActionLog) and users whose subject id is not their identifier:
            user_id_field: uuid
            actions: { uploaded: 'owner_image.{kind}.uploaded', replaced: 'owner_image.{kind}.replaced', removed: 'owner_image.{kind}.removed' }
            kinds:
                avatar: { uploaded: account.avatar_uploaded, replaced: account.avatar_uploaded, removed: account.avatar_removed }
```

| Change | Action | Actor | Subject | Context |
| --- | --- | --- | --- | --- |
| A first image | `uploaded` | the actor's id | the user's id for a `user` kind, else none | `kind`, `subject_id`, `actor_id`, `file`, `previous_file` |
| A new image over an old one | `replaced` | same | same | same |
| The image removed | `removed` | same | same | same (`file` null) |

- Rows are recorded by ids through `ActionLogIdRecorderInterface::recordIdsAndFlush()`, never with entities. A write
  unit that clears its entity manager between attempts (transaction-doctrine 1.4) never meets a detached reference,
  and a replayed attempt records its own row. Inside a transaction, the row commits or rolls back with the change.
- An id log (`AbstractIdActionLog`) stores the subject ids as they are. A log of user relations (`AbstractActionLog`)
  turns them into references to its user class, so they must be its identifiers. With `user_id_field`, the bridge
  looks the identifier up by that field, as a scalar query with an exact match. A subject id that matches no user, or
  several, is recorded without the link, but its id stays in the context.
- An organization's logo (an `other` kind) has no user subject. Its id is only in the context.
- A row that cannot be recorded (a database error, or a `user_id_field` that is not mapped) is logged as a warning
  that names only the exception class, and is not thrown: the image change is already done. A transient failure (a
  deadlock or lock wait timeout) is rethrown. On MySQL a deadlock has rolled back your whole transaction, the image
  change included, so roll back and retry (a transaction-doctrine write unit replays it).
- Erasures (`forget()`) dispatch no event and are not recorded here. The erasure has its own audit.

### Worker mode

The services are stateless. The Twig pointer memo is cleared at every request boundary (`kernel.request`,
`kernel.terminate`, after each Messenger message) and on `kernel.reset`, so a kept-alive kernel never shows an image
from an earlier request.

## Account pause (1.25.0)

Opt-in, per profile ([Configuration](CONFIGURATION.md#account-pause-account_pause), spec
[008](../specs/008-account-pause/spec.md)). The account owner pauses their own account for one of the configured
durations and may resume at any time. An administrator never pauses someone else; administrators disable the account
instead.

| Step | What happens |
| --- | --- |
| Pause | One conditional `UPDATE` of the user row sets `paused_at = now` and `paused_until = now + days × 24 h` (UTC). This only happens when the account is not paused already; otherwise the answer is `AccountAlreadyPausedException`, 409 `PAUSE_002`. After the commit, every session is revoked (the current one too, and remember-me), then `AccountPausedEvent` is dispatched |
| While paused | The owner can sign in. Only the allowed routes answer. Any other HTML request is redirected (303) to the resume page. An API request gets a 403 problem (below). `PausedRequestBlockedEvent` is dispatched for each blocked request |
| Resume | A conditional `UPDATE` clears both columns, then `AccountResumedEvent` is dispatched. The session goes on and no new sign-in is needed |
| End | At `paused_until` the account is active again, computed on read; no write or cron job is needed. With `lazy_end`, the first request after the end clears the columns and dispatches `AccountPauseEndedEvent` exactly once. `nowo:user-kit:pause:sweep` does the same for accounts that do not come back |

A disabled account stays disabled: `account_status` is checked first. Erasing personal data clears the pause.

### Entity

```php
use Nowo\UserKitBundle\Model\PausableAccountInterface;
use Nowo\UserKitBundle\Model\PausableAccountTrait;

#[ORM\Entity]
class User implements UserInterface, PausableAccountInterface
{
    use PausableAccountTrait; // paused_at, paused_until: datetime_immutable, nullable

    // ...
}
```

The getters return UTC instants. The pause is written only by the bundle: the trait has no setters, only
`clearAccountPause()`, which the eraser calls. An erasure while the account is paused ends the pause like an early
resume: `AccountResumedEvent` with no actor id (a pause that had already ended uncleared gets `AccountPauseEndedEvent`).

### Allowed routes

These always answer while the account is paused:

- the bundle's pause pages;
- `redirect_route`;
- the framework routes `_wdt`, `_wdt_stylesheet`, `_preview_error`, `_profiler*` and the firewall's `_logout_<firewall>`. This is an exact list: other routes whose name starts with `_`, such as
  API Platform's `_api_*` operations, are gated like any other.

You can allow more routes in three ways:

- list them in `account_pause.allowed_routes`, for example account deletion, data export or legal pages;
- mark a controller class or method with `#[AllowedWhilePaused]`;
- alias `PausedRequestPolicyInterface` to a service of yours. It answers `true` (allow), `false` (block) or `null`
  (use the configuration) for a `PausedRequest` (route name, path, method, firewall, profile).

```php
use Nowo\UserKitBundle\Attribute\AllowedWhilePaused;

#[AllowedWhilePaused]
#[Route('/account/delete', name: 'app_account_delete')]
public function delete(): Response { /* ... */ }
```

The gate runs only for signed-in users, after the firewall (`kernel.request` priority 5). The firewall's own logout and
sign-in check paths therefore answer first. A logout or sign-in page served by an ordinary controller must be in
`allowed_routes` or carry the attribute.

A blocked JSON request (a path under `api_path_prefixes`, an `Accept` or `Content-Type` with `json`, or `_format: json`)
gets:

```http
HTTP/1.1 403 Forbidden
Content-Type: application/problem+json
X-Pause-Code: PAUSE_001
Cache-Control: no-store, private

{"type": "urn:nowo:user-kit:problem:account-paused", "title": "Account paused", "status": 403,
 "code": "PAUSE_001", "pausedUntil": "2026-11-08T10:00:00+00:00"}
```

During an impersonation (`switch_user`) both accounts are gated: an administrator whose own account is paused reaches
only the allowed routes and the exit of the impersonation (the firewall answers the exit before the gate, whatever
`switch_user.parameter` is).

### Guarding your own writes

Profile changes must be refused while paused. UserKit's own owner images already refuse a paused actor. Guard your
own writes:

```php
use Nowo\UserKitBundle\Pause\AccountPauseGuard;

$this->pauseGuard->assertActive($user); // AccountPausedException (PAUSE_001), answered 403 / 303 like the gate
```

Or use the voter attribute: `#[IsGranted('ACCOUNT_ACTIVE')]` / `is_granted('ACCOUNT_ACTIVE')`.

Use the guard for the acting account (the signed-in user, or the actor of a message). For another account it still
refuses, but the exception carries no end date, so an answer never shows when someone else's pause ends. The voter
abstains when the subject is not an account (`is_granted('ACCOUNT_ACTIVE', $post)` is denied unless another voter
grants it).

`AccountPauseManagerInterface` gives:

- `status($user)` and `statusById($userId, $profile)`, which return an `AccountPauseStatus` with
  `isPaused()`, `pausedUntil` and `isEnded()`;
- `pause($user, $days, $actor)` and `resume($user, $actor)`. The actor must be the user (or null);
- `endIfExpired($user)` and `sweep($profile)`.

### Host checklist

- **Tokens the bundle does not own.** Listen to `AccountPausedEvent` and revoke them there: API tokens, OAuth
  refresh tokens, trusted devices, push subscriptions. The event carries ids and instants only, and runs after the
  commit.
- **Other members keep their access.** UserKit changes nothing outside the user row. If your plans or memberships
  should show the account as paused, or should not notify it, use the events.
- **Remember me.** A firewall with `remember_me` needs `sessions.remember_me_epoch.enabled: true`; otherwise the
  container build fails, because the cookies would sign the paused account back in on other devices.
- **Users the gate does not see.** The gate only checks token users that implement `PausableAccountInterface`. A
  firewall whose token user is something else (a JWT payload, a DTO, an in-memory user) is not gated: guard those
  APIs yourself (`AccountPauseGuard` with the loaded account, or `statusById()`).
- **Sub-requests are not gated.** Only main requests go through the gate. An allowed page must not embed fragments
  (`render(controller(...))`, ESI) that write.
- **Failed revocation.** If the session revocation fails after the pause is stored, the failure is logged (`error`) and
  the request still signs its own browser out. Pausing again (409 `PAUSE_002`) runs the revocation again.
- **Worker mode** (FrankenPHP without kernel reset): the pause status is read from the user row on every request and
  never cached. Keep clearing your entity manager between requests (the usual worker setup) so a pause written by
  another worker is seen.
- **Recent authentication** (`account_pause_ui.require_recent_auth`): alias `RecentAuthenticationCheckerInterface` to
  your check, for example "signed in or re-entered the password in the last 5 minutes".
- **Sweep** (optional): `bin/console nowo:user-kit:pause:sweep [profile] --batch-size=500` ends expired pauses
  on time, so that `AccountPauseEndedEvent` is not delayed until the next sign-in. Index `paused_until` on large
  tables.

### DDD host

Map the two trait fields in XML (table below), or implement `AccountPauseStoreInterface` over your own storage. Every
write must be a conditional update that returns whether it changed the row. `afterCommit()` must run the effect only
after your transaction commits. Use the ID form, `statusById()`, in application services.

## Translation overrides (REQ-I18N-001)

Domain: **`NowoUserKitBundle`**

The bundle ships `de`, `en`, `es`, `fr`, `it`, `nl`, and `pt` in `src/Resources/translations/`.

### Override in the application

```yaml
# translations/NowoUserKitBundle.es.yaml
account:
    disabled: 'Tu cuenta no está disponible. Contacta con soporte.'
```

Symfony uses app translations first; missing keys fall back to the bundle.

## Standard Symfony host

The default path needs no extra configuration: put the traits (`EnabledUserTrait`, `LastActivityTrait`,
`UiPreferencesTrait`, `ProductTourProgressTrait`) or the attribute-mapped embeddables in your attribute-mapped `User`
entity (see [Entity traits](#entity-traits-optional), [UI preferences](#ui-preferences) and the
[embeddables mapping entry](CONFIGURATION.md#doctrine-mapping-for-the-kit-embeddables)), let `user_class` point at it,
and use `UserSessionManager` / the session pages from your controllers. The session registry maps its own tables by
attributes on its own (`sessions.doctrine.entity_manager` optional).

## Using it from a DDD / hexagonal application

UserKit is an infrastructure adapter around your Symfony security user, plus one bounded context of its own: the
optional session registry, with its own tables `user_kit_session` / `user_kit_session_epoch`.

**Keeping the domain free of the bundle**

- No Doctrine association and no `resolve_target_entities`: session rows reference their owner by `user_type` + `user_id`
  strings (`SessionUser`), with no foreign key to your tables.
- The traits (`EnabledUserTrait`, `LastActivityTrait`, `UiPreferencesTrait`, `ProductTourProgressTrait`) and the
  embeddables are optional. A domain entity can implement the plain interfaces instead (`AccountStatusInterface`,
  `LastActivityInterface`, `UiPreferencesInterface`, `ProductTourProgressInterface`; they have no Doctrine
  imports), or simply expose the field named in `account_status.field` / `last_activity.field`.
- Every public API takes `object $user`, never one of your classes.
- Put the session registry in its own entity manager if you want: `sessions.doctrine.entity_manager`.

**Ports you implement (adapters in your infrastructure layer)**

| Port | Config / wiring |
|---|---|
| `Session\SessionInvalidatorInterface` | alias the interface |
| `Sessions\Limit\SessionLimitResolverInterface` (returns `SessionLimit`) | `sessions.limit.resolver` |
| `Sessions\Security\SessionsAccessCheckerInterface` | `sessions.security.access_checker` |
| `Sessions\Epoch\SessionEpochStoreInterface` | `sessions.remember_me_epoch.store` |
| `Sessions\Client\DeviceIdProviderInterface` (takes a `DeviceContext` VO; the `Request`-typed `DeviceIdResolverInterface` is deprecated since 1.15) | `sessions.client.device_id_resolver` |
| `Sessions\Owner\SessionOwnerResolverInterface` (returns `SessionUser`) | `sessions.owner.resolver` |
| `PersonalData\PersonalDataExportProviderInterface`, `PersonalDataEraserInterface`, `ErasureGuardInterface` | autoconfigured tags |

**Events to translate into your domain** (Symfony EventDispatcher): `UserSessionStartedEvent`,
`UserSessionsRevokedEvent`, `UserSessionsDeletedEvent`, `UserSessionsPurgedEvent`, `SessionLimitReachedEvent`
(namespace `Nowo\UserKitBundle\Sessions\Event`). Payloads are bundle value objects (`SessionUser`, `SessionClient`,
`SessionLimit`, `RevocationReason`) plus the security user as `object`.

**Driving the bundle from domain events.** The `password_change`, `user_removal` and
`invalidate_sessions_on_disable` features are Doctrine entity listeners on `user_class`. If your domain raises its own
events, call the bundle from a handler instead:

```php
#[AsMessageHandler]
final class RevokeSessionsOnPasswordChanged
{
    public function __construct(private UserSessionManager $sessions, private UserRepository $users) {}

    public function __invoke(PasswordChanged $event): void
    {
        $user = $this->users->get($event->userId);
        $this->sessions->revokeAll($user, null, RevocationReason::PasswordChanged);
    }
}
```

Use `UserSessionManager::forgetUser($user)` before deleting a user. Type your application services against the
ports, not the final classes: `Sessions\UserSessionsInterface` (`UserSessionManager`; `listRowsFor()` returns
`SessionRow` DTOs), `PersonalData\PersonalDataExporterInterface`, `PersonalData\PersonalDataErasureInterface`
(`PersonalDataEraser`; inside a transaction you already opened it runs in a savepoint of it (1.19.0; it joined it
directly before), marks it rollback-only if an eraser fails, and its result is final only once you commit) and
`Presence\UserPresenceResolverInterface`.

**A security user that is not the entity.** Sessions are registered under the owner of the security user signed in at
the firewall; the Doctrine listeners see your entity. Map both to one owner:

```php
final readonly class MemberSessionOwner implements SessionOwnerResolverInterface
{
    public function resolve(object $user): ?SessionUser
    {
        return match (true) {
            $user instanceof SecurityUser => new SessionUser(Member::class, $user->memberId()),
            $user instanceof MemberRecord => new SessionUser(Member::class, (string) $user->getId()),
            default                       => null,
        };
    }
}
```

```yaml
nowo_user_kit:
    sessions:
        owner:
            resolver: App\Infrastructure\UserKit\MemberSessionOwner
            on_unresolved: exception # default: log a warning
```

The owner `type` must be unique per identity space: use the domain class name (`Member::class` above), never a value
shared by two user classes whose ids can collide (Admin #5 and Customer #5 would become one owner: shared sessions
page, limit and remember-me epoch). Switching the resolver on a live site changes every owner key: see UPGRADING for the
remember-me cookies.

A revocation for a user the resolver does not know is never skipped silently: it logs a warning, or throws
`UnresolvedSessionOwnerException` with `on_unresolved: exception`.

**Known limitations**

- Last activity is written with a DQL `UPDATE` on the security user's class, so the security user must be a Doctrine
  entity.
- `PersonalDataEraser::erase()` needs a Doctrine ORM entity manager for the user class (it opens a transaction there
  unless one is already open).
- The admin sessions page loads the subject with `ManagerRegistry::find(user_class, id)`.
- `UserSessionManager::listFor()` still returns `UserSession` entities; use `listRowsFor()` (`SessionRow` DTOs) instead.
- There are no events for account disabled, last activity or personal-data export/erasure.

### DDD host: XML mapping of the embeddables and trait fields

The ready-made embeddables ship an XML mapping (1.15) in `src/Resources/config/doctrine/model`
(`UiPreferences.orm.xml`, `ProductTourProgress.orm.xml`; same columns as the attribute mapping). Register it **instead
of** the attribute entry for `Nowo\UserKitBundle\Model`, never both:

```yaml
doctrine:
    orm:
        mappings:
            NowoUserKitModel:
                type: xml
                is_bundle: false
                dir: '%kernel.project_dir%/vendor/nowo-tech/user-kit-bundle/src/Resources/config/doctrine/model'
                prefix: 'Nowo\UserKitBundle\Model'
```

```xml
<!-- your aggregate's mapping -->
<embedded name="uiPreferences" class="Nowo\UserKitBundle\Model\UiPreferences" use-column-prefix="false"/>
<embedded name="productTour" class="Nowo\UserKitBundle\Model\ProductTourProgress" use-column-prefix="false"/>
```

Traits cannot carry XML mapping. If you `use` a trait in an XML-mapped class, map its fields yourself:

| Trait | Field | Column | Type | Length | Nullable / default |
|---|---|---|---|---|---|
| `EnabledUserTrait` | `enabled` | `enabled` | `boolean` | — | not null, `options: {default: true}` |
| `LastActivityTrait` | `lastActivityAt` | `last_activity_at` | `datetime_immutable` | — | nullable |
| `UiPreferencesTrait` | `preferredLocale` | `preferred_locale` | `string` | 8 | nullable |
| | `preferredTheme` | `preferred_theme` | `string` | 8 | nullable |
| | `preferredContentWidth` | `preferred_content_width` | `string` | 8 | nullable |
| | `preferredUiDensity` | `preferred_ui_density` | `string` | 16 | nullable |
| | `preferredMotion` | `preferred_motion` | `string` | 16 | nullable |
| | `preferredFontScale` | `preferred_font_scale` | `string` | 8 | nullable |
| | `preferredContrast` | `preferred_contrast` | `string` | 8 | nullable |
| | `preferredSidebar` | `preferred_sidebar` | `string` | 16 | nullable |
| | `preferredFooter` | `preferred_footer` | `string` | 16 | nullable |
| `ProductTourProgressTrait` | `productTourSeenAt` | `product_tour_seen_at` | `datetime_immutable` | — | nullable |
| | `productTourSeenPages` | `product_tour_seen_pages` | `json` | — | nullable |
| `PausableAccountTrait` (1.25) | `pausedAt` | `paused_at` | `datetime_immutable` | — | nullable |
| | `pausedUntil` | `paused_until` | `datetime_immutable` | — | nullable |

No index is required. The column names follow Doctrine's default naming strategy (`enabled`, `last_activity_at`);
keep them if you switch an existing table from attributes to XML.

### DDD host: framework-free session ports

Since 1.15 no session port needs `Request` or `SessionInterface`:

- `Sessions\SessionHashesInterface::sessionHash(SessionRef|string|null)` gives the registry hash that
  `listRowsFor()`, `revokeOthers()`, `revokeAll()` and `revokeDevice()` take as `$currentHash` / `$except`. Build the
  `Sessions\Model\SessionRef` in your HTTP adapter with `UserSessionManager::sessionRef($request)` (null until the
  session is registered) and pass it to the application service. `SessionRef` never shows the session id in a dump and
  cannot be serialized: put the hash, not the reference, in a queued message, and never log either.
- `Sessions\Client\DeviceIdProviderInterface::deviceIdFor(DeviceContext)` replaces the `Request`-typed device id
  resolver.

```php
// Application layer: ports and value objects only.
final readonly class SignOutOtherDevices
{
    public function __construct(private UserSessionsInterface $sessions, private SessionHashesInterface $hashes) {}

    public function __invoke(object $user, ?SessionRef $current): int
    {
        return $this->sessions->revokeOthers($user, $this->hashes->sessionHash($current));
    }
}

// HTTP adapter.
$count = ($this->signOutOtherDevices)($this->getUser(), $this->sessionManager->sessionRef($request));
```

`tests/Integration/DddHost/DddHostKernelTest.php` boots such a host: an XML-mapped aggregate with no attribute, base
class or trait embedding the kit embeddables through the shipped XML, a non-entity security user mapped to the
aggregate id, the framework-free device id port, and an application service using the ports only.

### Access checks by id (1.23.0)

DDD-host checklist B8: a host that has no security user object at hand (a private entity manager, an API client, a
message handler) asks access by ids.

**Sessions.** `Sessions\Access\SessionAccessInterface` (public service, registered with `sessions.enabled`):

```php
use Nowo\UserKitBundle\Sessions\Access\SessionAccessInterface;
use Nowo\UserKitBundle\Sessions\Access\SessionActor;
use Nowo\UserKitBundle\Sessions\Model\SessionUser;

$actor = SessionActor::of(new SessionUser(User::class, $userId), $rolesReadNow); // e.g. ['ROLE_ADMIN']
$access->canViewSession($actor, $publicId);   // live, and own or managed
$access->canRevokeSession($actor, $publicId); // not revoked, and own or managed
```

- The rules are the configured checker's, through its id twin `SessionsIdAccessCheckerInterface`: an own session needs
  "My sessions" access (or manage access), another user's needs manage access to its owner. The built-in role checker
  matches `security.access_roles` / `manage_roles` against the actor's roles after the role hierarchy, exactly, and
  never looks at the signed-in token. A bare `SessionUser` carries no role, and attributes that are not role names
  (`IS_AUTHENTICATED_FULLY`, an expression) never match by id: use your own checker for those. Your own
  `access_checker` must implement the id twin, or every id check answers no.
- Read the roles from your own data at check time. Never reuse roles kept in a cache or a queued message.
- The public id is matched exactly: 32 lowercase hex characters, compared in SQL (byte for byte on MySQL / MariaDB)
  and again with `===`. An unknown, malformed or look-alike id, a revoked or expired session and a refusal all answer
  `false`; a failure is logged (class only) and answered `false`.
- Listeners of `Sessions\Event\SessionIdAccessCheckEvent` (ids only: `actor`, `owner`, `publicId`, `action`) may
  `deny()`; nothing grants what the checker refused (the event is not dispatched for a refusal).
- The answer holds as of the check: `revoke()` matches the row's owner again when it writes (REQ-RUNTIME-003).

**Owner images.** `OwnerImage\Access\OwnerImageAccessCheckerInterface` (public service, with `owner_images.enabled`):

```php
$checker->canSee($viewerSubjectId, 'avatar', $ownerId);         // null viewer = anonymous
$checker->visibleOwners($viewerSubjectId, 'avatar', $ownerIds); // in the order asked, no duplicates
$checker->canChange($actorSubjectId, 'org_logo', $orgId);
```

- Ids are subject ids (`OwnerImageSubjects::idOf()` of the user), matched byte for byte; kinds are exact names.
- The rules are the access service's id twin `OwnerImageIdAccessInterface` (the default access implements it). Your own
  `owner_images.access` must implement it, or every id check answers no.
- Listeners of `OwnerImage\Event\OwnerImageIdAccessCheckEvent` may `deny($ownerId)` or `denyAll()`, never add.

Both services are stateless: every call reads the registry and asks the checker again (FrankenPHP worker mode, kernel
reset false).

`SessionIdAccessCheckEvent` and `OwnerImageIdAccessCheckEvent` fire only on these id ports: the sessions pages, the
`AccessGuard` and the owner-image uploads have no equivalent event, so a listener that denies here does not restrict them
(use your access checker or access service for that).

## AuthKit coexistence

```
Login (AuthKit) → form_login → UserProvider → UserChecker (UserKit) → OK / blocked
```

Install both bundles with the same `user_class`. UserKit does not provide login routes or forms — it complements AuthKit's authentication UI with account status, presence and (opt-in) the session registry pages.

## Forms in Twig (REQ-TWIG-005)

Every UI form — bundle views and the demo apps — is a PHP Symfony Form Type (FormKit types when FormKit is in the stack) rendered with `form_start`, the REQ-TWIG-003 child loop and `form_end`; submit / cancel buttons may stay outside the loop:

```twig
{{ form_start(form) }}
    {% for child in form %}
        {% if not child.rendered %}
            {{ form_row(child) }}
        {% endif %}
    {% endfor %}
    <button type="submit">Save</button>
{{ form_end(form) }}
```

CSRF-only actions (delete, logout-style buttons, toggles) use an empty Form Type too, and login forms map `_username` / `_password` / `_csrf_token` (token id `authenticate`) on a Form Type. Host overrides and demos must not reintroduce raw `<form>` / `<input>` / `<textarea>` / `<select>` markup: `make check-no-raw-html-form` (part of `make release-check`) fails when it appears.
