# Security Policy

## Table of contents

- [Scope](#scope)
- [Attack surface](#attack-surface)
- [Threat model](#threat-model)
- [Look-alike session owners (fixed in 1.16.1)](#look-alike-session-owners-fixed-in-1161)
- [Owner images (1.18)](#owner-images-118)
- [Account pause (1.25)](#account-pause-125)
- [Runtime settings (1.26, REQ-RUNTIME-004)](#runtime-settings-126-req-runtime-004)
- [Logging](#logging)
- [CSRF (REQ-SEC-005)](#csrf-req-sec-005)
- [Dependencies](#dependencies)
- [Supported Versions](#supported-versions)
- [Reporting a Vulnerability](#reporting-a-vulnerability)
  - [How to Report](#how-to-report)
  - [Response Timeline](#response-timeline)
  - [Disclosure Policy](#disclosure-policy)
- [Preferred Languages](#preferred-languages)
- [Contact](#contact)
- [Release security checklist (12.4.1)](#release-security-checklist-1241)

## Scope

UserKit adds account-level building blocks to a host user entity: an account-status user checker, last-activity
tracking and online presence, UI preferences rendered as `<html>` data attributes, product-tour progress, session
invalidation on disable, a GDPR export / erasure SPI and, since 1.9.0, an **opt-in session registry** (`sessions.*`,
off by default) with two optional pages ("My sessions" and an administration page) and CSRF-protected sign-out
actions. Without `sessions.web_ui.enabled` the bundle has no HTTP routes or controllers; authentication and firewalls
stay in the host (or AuthKit).

## Attack surface

- `AccountStatusUserChecker` on the firewall (login and every authenticated request).
- `LastActivitySubscriber` on `kernel.request` (writes one timestamp column of the current user).
- `AccountDisabledListener` (Doctrine `postUpdate`) calling `SessionInvalidatorInterface`.
- Twig helpers `user_is_online()` and `user_ui_html_attributes()` (attribute values come from stored user preferences).
- `PersonalDataExporter` / `PersonalDataEraser` services and their tagged providers / erasers / guards.
- Bundle configuration (`nowo_user_kit.profiles.*`, `nowo_user_kit.sessions.*`).
- Session registry (`sessions.enabled`): `SessionRegistryListener` on `kernel.request` (before and after the firewall),
  `kernel.response`, `CheckPassportEvent`, `LoginSuccessEvent`, `LogoutEvent`; `PasswordChangeListener` (Doctrine);
  the `user_kit_session` table; the `nowo:user-kit:sessions:purge` command. The early check runs on `_stateless`
  routes of stateful firewalls too; only stateless firewalls are out of scope (no session).
- Session pages (`sessions.web_ui.enabled`): `GET` / `POST` routes under `web_ui.path_prefix` and
  `web_ui.admin_path_prefix`, mounted only by the `nowo_user_kit_sessions` route loader.

## Threat model

| Threat | Where | Mitigation |
| --- | --- | --- |
| Disabled account keeps access | User checker, sessions | `AccountStatusUserChecker` refuses disabled accounts when they authenticate; `invalidate_sessions_on_disable` calls the host `SessionInvalidatorInterface` (default no-op: hosts with server-side sessions must implement it) |
| Attribute / HTML injection through stored preferences | `user_ui_html_attributes()` | Values normalised against closed enums (`ContentWidth`, theme, density…; unknown values dropped) and escaped with `htmlspecialchars()` |
| Cross-request state in workers | Last activity throttle, presence | Throttle map bounded (`MAX_THROTTLE_ENTRIES`) and keyed by profile + identifier; only behind a security-enabled firewall; closed entity managers reset |
| Unintended writes | Last activity | Since 1.6.0 a targeted DQL `UPDATE` of the timestamp column only (no flush of other pending changes) |
| Over-disclosure in GDPR export | Export providers | Fixed sections; providers tagged by the host; documents contain only the listed fields |
| Partial / vetoed erasure | Eraser | Guards run before any change; erasers run in one transaction, rolled back on failure |
| Work announced for an erasure that was rolled back (1.22.0) | `AccountErasedEvent` | Dispatched only after the outermost commit, never on rollback (also of an enclosing savepoint sent by DBAL; a savepoint statement a host sends through `executeQuery()` is not seen) or failed commit, once per committed erasure; a throwing listener is logged and cannot undo or mask the erasure; held events are dropped at `kernel.reset` when their transaction did not commit. Payload: ids plus `originalIdentifier` for correlation (documented as personal data; the bundle never logs it nor the host context) |
| Presence as personal data | Online status | Derived from last activity; hosts decide who may see it |
| Session id disclosure | Registry | Only `HMAC-SHA256(hash_secret, session id)` is stored; the hash is never printed, exported or put in an event; URLs use a random 128-bit public id |
| Revoked session keeps working | Registry listener | Checked on **every** signed-in request before the firewall, **`_stateless` routes of stateful firewalls included** (the firewall's ContextListener reads the session there too; the check parks the session usage index like ContextListener, so the route stays stateless): `database` store — the session's rows themselves (a missing row fails closed); `cache` store — a marker in a pool shared by all servers (`cache_pool` required; per-server pools refused at compile time, also behind tag-aware / proxy / traceable / chain wrappers when every tier is per-server), plus the row at every touch. A revoked, missing or idle (`idle_lifetime`) row ends the whole session: session invalidated, token dropped, the remember-me cookie of **every firewall** removed from the request (no auto-login) and cleared with its configured name, path, domain, secure and SameSite (a custom `remember_me.service` handler: the name from the firewall's remember-me authenticator, cleared by the handler itself; an unresolvable cookie fails the compilation). Markers of the `cache` store are never deleted early, so session data written back under the old id is still refused. Works with any session handler |
| Remember-me cookie copied to another device (residual, Low; opt-in fix since 1.10) | Registry | Without `remember_me_epoch`: a copied remember-me cookie logs back in after "Sign out" / "Sign out everywhere", creating a **new**, visible session (subject to the limit). Advise users who suspect a compromise to change their password. With `remember_me_epoch.enabled` see the next row. A single-session `revoke()` / `revokeDevice()` voids cookies only with `invalidateRememberMe: true` — which voids **every** remember-me cookie of the user (other devices sign in again once their sessions expire); without it the revoked device's own cookie still works for a cookie-only replay (Low, CQ F1). Per-device revocation (token series linked to the row, persistent handler only) is planned for 1.11; the signature handler cannot bind a cookie to one row |
| A revoker straddling a rekey (residual, Low) | `UserSessionStore::revoke()` | A revocation reads the live rows, then updates by hash. If a rekey lands between the two statements it matches nothing, reports the session as ended, and the touch does not catch it, because the row is live. Only reproduced by forcing it; the next sign-out everywhere ends it. |
| Remember-me after revoke-all / revoke-others / `invalidateRememberMe` (1.10, opt-in) | `EpochRememberMeHandler`, `RememberMeEpoch` | A per-user epoch (`user_kit_session_epoch` or a host store) moves to the **next whole second** on every revokeAll / revokeOthers (and revoke / revokeDevice with `invalidateRememberMe`), bumped before the rows are written (a failing store revokes nothing), also when no row matched (purged / garbage-collected rows). The built-in handler of every firewall is wrapped: signature cookies are dated from their **signed** expiry − `lifetime` (checked after the inner handler verified the signature); a derived issue time more than 60 s in the future (cookie signed under a longer lifetime) is unknown and refused once the user has an epoch (CQ F4); persistent cookies from the token's **server-side** `lastUsed`, read before the inner handler refreshes it (the cookie's own expiry is unsigned and ignored). A cookie issued before the epoch is an authentication failure (cookie cleared, no session). Only the session the call kept (`except` hash, or the caller's own current session unless it was revoked, compared with `hash_equals`) gets a fresh cookie, from the epoch second on (same response, or a later request through a marker in that session bound to the owner, kept until the cookie is actually re-issued — CQ N1, 1.10.1), when its request carries the firewall's cookie and it was not signed out; a cookie issued earlier in the revocation's second is refused (CQ F3), and a cookie issued by an interactive sign-in later in that second is re-issued the same way from the epoch second on (CQ N2, 1.10.1; never for a remember-me auto-login, so a revoked cookie racing the revocation gets no fresh cookie). `forgetUser()` / `forgetOwner()` and the eraser bump the epoch instead of deleting it; it is deleted only after the user entity is removed (CQ F2). Residuals: custom `remember_me.service` handlers are not wrapped; clock skew between servers shifts the one-second edge (use NTP); a partial `lifetime` reduction (CQ F4, Low): after cutting `lifetime` from `L_old` to `L_new` (`L_new` < `L_old`), a signature cookie issued before the cut and before the epoch is refused at first (its derived issue time lies in the future), but is accepted again during the **last `L_new` seconds of its signed life** — from `issued + L_old − L_new` until `issued + L_old` (e.g. 1 year → 6 months: refused now, accepted again 6 months later) — because its issue time can no longer be told from that of a cookie issued after the epoch. Rotate the remember-me secret (`remember_me.secret`) whenever you shorten `lifetime`, and **after any incident** (suspected cookie theft): every cookie signed with the old secret is refused at once; the epoch spans firewalls, the re-issue covers the current firewall only; an unavailable host store fails closed (exception, no sign-in, no revocation) |
| Host-defined reasons and context (1.10) | `UserSessionManager`, flash | The custom reason must match `^[a-z][a-z0-9_]{0,31}\z` (no trailing newline, CQ I1) and not be a built-in value (`InvalidArgumentException` otherwise), so it fits the column and cannot inject into the translation key; it is stored in `revoked_reason` and shown only through the host's own translation (else the generic message, escaped by Twig). `context` is never stored nor logged by the bundle; it reaches event listeners only — hosts keep secrets out of it |
| Early JSON 401 (1.10, opt-in) | Registry listener | Same check as the redirect path; the response body is the fixed `{"error":"session_signed_out"}` (no reason, user or hash), set before the firewall so no controller runs; `Cache-Control: no-store` (CQ I4); cookies are cleared by the same response listener |
| Rows of deleted users (1.10) | `forgetUser()`, `UserRemovalListener` | No foreign key: the host calls `forgetUser()` or enables `user_removal.delete_sessions`. Live rows are revoked (cache marker too, `UserSessionsRevokedEvent` for the audit, CQ I3) and the epoch bumped before deletion; the epoch row is deleted only by the removal listener, once the entity is gone; the listener reads the owner on `preRemove` and acts only after the flush that removed the entity (pending entries dropped on `onClear` and `kernel.reset`); without it the rows age out with the purge and the sessions fail on user refresh |
| Retention of revoked rows (1.10, opt-in) | Purge | `purge.revoked_retention` only changes how long revoked rows are kept; a purged revoked row still signs its browser out (database store: missing row fails closed; cache store: the marker TTL is independent) |
| IDOR on sign-out | Pages | Every revocation is scoped to the owner (`user_type` + `user_id`) in the `UPDATE`, so another user's public id never matches (403 without that row's own CSRF token, 404 otherwise); administration needs `canManage(actor, subject)` on the loaded user; `{user}` must equal the identifier exactly (`2abc` is not user 2); a user the actor may not manage is a 404 like an unknown one (no probing of other tenants' ids); anonymous requests are denied before any lookup |
| Session id or device data leaked through the framework-free ports (1.15) | `SessionRef`, `DeviceContext`, `SessionHashesInterface` | `SessionRef` carries the raw session id (a bearer credential) only in memory: no `__toString()`, dumps show `[redacted]`, `json_encode()` gives `{}`, and `serialize()` / `unserialize()` throw, so it cannot reach a queue, a cache or a log by accident; messages carry the registry hash instead. `DeviceContext` never receives the session cookie nor the `Authorization`, `Cookie` and `Proxy-Authorization` headers, cannot be serialized, and since 1.16 its header, cookie and allowlisted attribute values live outside its properties (an internal `WeakMap`), so no dump shows them (1.15 leaked them through VarDumper, `var_export()` and `(array)`, audit MU-U-L1); the remember-me cookies are left out too (1.16). `sessionHash()` / `hash()` take the id as a `#[SensitiveParameter]` (never in a stack trace). No exception message, log entry or event of the bundle contains a session id, a registry hash or a device cookie value. `sessionHash()` of a raw id that is not registered matches no row (same effect as null). A `DeviceIdProviderInterface` sees the same request data the deprecated `Request` resolver saw; the stored device id is still cut to 64 characters and is never a credential |
| CSRF on sign-out | Pages | Every POST is a FormKit CSRF-only form; one token id per action **and row**, bound to the user on the administration page (`…/<profile>/<user>[/<row>]`, `/` never appears in a profile or user id, so ids cannot collide) (a token for one row does not sign another out); invalid / missing token → 403; the container refuses the pages without form CSRF (`SessionsPass`, P2 fail-closed) |
| Open access to the pages | Pages | `security.access_roles` / `manage_roles` must not be empty (P1, compile error) unless a custom checker is set; anonymous users denied (also with `allow_unauthenticated`, which only skips the role checks and is refused outside `kernel.debug`); host `access_control` on both prefixes recommended |
| Manager signs out a higher-privileged user (by design) | Pages | The default `RoleSessionsAccessChecker::canManage()` ignores the subject: any `manage_roles` holder may sign out **any** profile user, administrators included. Hosts with a role hierarchy plug an `access_checker` that denies when the subject holds a role the actor lacks |
| Routes exposed without the host's consent | Routing | Controller not autoconfigured: the host's `routing.controllers` import mounts nothing (REQ-SF-004 rule 7, kernel test); only the explicit loader import does |
| Personal data minimisation (GDPR art. 5(1)(c)) | Registry | Browser / OS **names** only (no raw user agent, no versions), IP truncated to /24 – /48 by default (or a keyed hash, or nothing), optional host device id; no geolocation |
| Storage limitation (GDPR art. 5(1)(e)) | Purge | `nowo:user-kit:sessions:purge` deletes rows idle for `idle_lifetime` + `touch_interval`; logout deletes the row; erasure deletes every row of the user |
| Limit bypass (residual, Low) | Sign-in | `reject_new` is checked after the credentials (no user enumeration / lock-out by unauthenticated requests: wrong password and unknown user give the same error); N simultaneous sign-ins may all pass, and `evict_oldest` may overshoot the same way (no lock) — a business limit, not a security boundary |
| `reject_new` lock-out by a credential holder (by design) | Sign-in | With a low limit, whoever knows the password can hold the slots and the real user is refused until the sessions expire (`idle_lifetime`). The way out is a password reset (it signs the other sessions out); hosts can also e-mail a sign-out link from `SessionLimitReachedEvent`. Prefer `evict_oldest` when lock-out matters more than the limit |
| Session fixation / owner switch | Registry | The row follows the session id when it migrates (re-keyed); one marker per firewall context and one row per (session, owner), so signing in on a second firewall in the same (stolen) session does not take over the first owner's row, and revoking that row ends the whole session; a context that changes owner without a login event gets a new row (only its own old row goes). Impersonation keeps the original user's row: revoking the impersonated user does not end an administrator's impersonation, revoking the administrator does. Logout deletes the row of its own context only; with several contexts in one session the others expire after `idle_lifetime` |
| Host header / open redirect | Registry listener | The late sign-out redirect is the base URL + `/` + the path without leading slashes or backslashes + the query: never an absolute URL built from the `Host` header, never a protocol-relative `//host` URL (a host catch-all route cannot turn it into an open redirect) |
| Revocation delay of the `cache` store (residual, Low) | Registry | A lost marker (eviction, outage) is caught by the throttled touch: `touch_interval` (default 300 s) is the worst-case delay. Use the `database` store when revocation must be immediate whatever the cache does |
| Failed sign-in over an existing session (GY-L7, HP-I2) | `adopt()`, registry listener | The sign-in deletes the earlier row, and a missing row reads as revoked afterwards, so the listener records on the **request** whether that row was live, with one `DELETE … WHERE revoked_at IS NULL`, so a revocation cannot slip between reading and deleting. `adopt()` then registers the session at once: revoked before the delete, or still revoked in a row a rollback brought back: registered as revoked with that reason, signed out on its next request; row back after a rollback: the row follows the new id; row gone and live at the delete: a new row. Needs the call in AuthKit's `restore()`. No limit, no eviction: a race can exceed the limit by one per session in a failing sign-in, and the next normal sign-in enforces it again (HU-I5). A lock held beyond `innodb_lock_wait_timeout` (a very slow sign-in listener) gives the other device a visible error with the session intact |
| Revocation during a failed sign-in (residual, Low) | `adopt()` | Between that delete and `adopt()` the session has no row, so a revocation in that window finds nothing and misses it, when no transaction holds the row (`SessionAdoptTest::testARevocationInTheWindowWithoutARowIsNotSeen`). The window is the `LoginSuccessEvent` listeners after priority −256 and the failing handler's remaining code. The session stays listed, so the next sign-out everywhere ends it. The registry touch does not catch it, because the row is live: it ends at the next sign-out everywhere or the idle lifetime. `linkAndSignIn()` holds the row, so a revocation waits on the lock and lands. With the `cache` store its mark goes to the old session hash, so `adopt()` reads the row again after moving it and marks the new hash; a revocation that read the row before that move and updates after it misses it (by reading, a far smaller race), and with the `cache` store a late mark is caught at `touch_interval`. Closing it for the other flows would mean keeping the earlier row until the sign-in is known to have succeeded, which changes what every sign-in leaves in the table |
| Effects of a revocation that is rolled back (HP-L2, HU-M1) | `CommitQueue`, `TransactionBoundaryMiddleware` | Inside a transaction, the `cache` mark (every reason) and `UserSessionsRevokedEvent` for `password_changed` wait for the outermost commit and are dropped on rollback or a failed commit. Once committed they also wait while any later transaction is open, so a listener's writes cannot be undone by that transaction; the end of the request, command or message runs them whatever is open. DBAL has no commit hook on the connection (the events of DBAL 3 are deprecated and gone in 4), so a driver middleware watches the outermost transaction, which is the only one DBAL sends to the driver. They run at the next boundary, not inside the driver call, where DBAL still counts the transaction as open. A savepoint is invisible to the driver: when one rolls back and the outer transaction commits, revocations it undid are found by their live rows and dropped |
| Effects of a revocation that is rolled back (residual, Low) | `UserSessionManager` | `UserSessionsRevokedEvent` for reasons other than `password_changed` fires inside the transaction and stays fired on rollback: those listeners must take part in it (erasure: AuthKit's vault and device cleanup, while the user still has its id). Likewise a `password_changed` audit event for **zero** sessions inside a savepoint that is rolled back, with no row to show it was undone; `UserSessionsDeletedEvent`; `SessionLimitReachedEvent`. After a commit whose process dies before the boundary (a fatal, an `exit`), marks and events are lost: rows are revoked, so the touch still ends those sessions within `touch_interval`, except with the registry on another connection, where the rows wait too and nothing is revoked (HU-L2). A host `SessionEpochStoreInterface` that is not on the registry's connection does not follow a rollback |
| Random sign-outs of parallel requests on MySQL (availability, fixed in 1.13.1, immediate audit Appendix IY Pass-Low) | `UserSessionStore::touch()` | Up to 1.13.0 the touch took 0 affected rows for a gone session; MySQL reports 0 for a same-second no-op UPDATE (no `CLIENT_FOUND_ROWS`), so parallel requests of one session signed the user out. On 0 affected rows the live row is now read again with a `SELECT` on the owner, hash and `revoked_at IS NULL`: only a missing or revoked row ends the session, so the fix does not fail open (`SessionTouchFoundRowsTest`, run on MySQL and PostgreSQL in CI). No confidentiality or integrity impact. IY-L1 (Low, fixed in the release after 1.13.1): in 1.13.1, inside a host transaction that already read under MySQL `REPEATABLE READ`, the fallback `SELECT` read the old snapshot and could see a just-revoked session as live until the next request (at most `touch_interval`); the bundle's own request path runs in autocommit. The fallback is now a locking read on MySQL (`FOR SHARE`) and MariaDB / MySQL 5.7 (`LOCK IN SHARE MODE`), which reads the latest committed version as the `UPDATE` does; PostgreSQL and SQLite keep the plain `SELECT` (`SessionTouchSnapshotTest`, run on MySQL and PostgreSQL in CI). |
| Look-alike owners (house rule LQ, fixed in 1.16.1) | `UserSessionStore`, `DoctrineSessionEpochStore`, `SessionUser` | Owner statements add a byte comparison on MySQL / MariaDB and every row read back is re-checked with `===`; ids with leading / trailing whitespace or control / format characters are refused; new tables get a binary NO PAD collation on `user_type` / `user_id` (`OwnerCollationListener`). See [Look-alike session owners](#look-alike-session-owners-fixed-in-1161) |
| Cross-request state in workers | Listeners | Services hold no request state; `PasswordChangeListener` and `UserRemovalListener` pending changes, `CommitQueue` and the `RememberMeEpoch` kept-session map are cleared on `kernel.reset` |

## Look-alike session owners (fixed in 1.16.1)

**Affected:** 1.9.0 to 1.16.0, with `sessions.enabled`, on **MySQL or MariaDB**. PostgreSQL and SQLite compare exactly
and are not affected. **Fixed:** 1.16.1.

**Host conditions** (all of them):

1. String owner ids: a security user without a Doctrine id (in-memory, LDAP, OAuth/OIDC or API users, whose owner id
   is `getUserIdentifier()`), a Doctrine user whose id is a string, or a custom `sessions.owner.resolver` returning
   such ids. Integer and UUID ids cannot be look-alikes.
2. An identity source that lets two **different** principals hold ids that differ only by case or accents, or by
   trailing spaces (for example a case-sensitive directory or provider, or identifiers that are not normalised).
3. The registry columns on a collation that folds them. Every stock MySQL / MariaDB setup does: tables are created with
   the charset default (`utf8mb4_0900_ai_ci` on MySQL 8, case- and accent-insensitive; `utf8mb4_uca1400_ai_ci` on
   MariaDB 11, also PAD SPACE). `utf8mb4_unicode_ci` / `utf8mb4_general_ci` fold all three; `utf8mb4_bin` folds
   trailing spaces only.

**Impact:** the owner of `Alice` sees and can sign out `alice`'s sessions on "My sessions" (browser, OS, truncated IP,
times), gets them in the personal-data export, has them counted in the session limit (and evicted under
`evict_oldest`), and erasure or revoke-all for one signs out and deletes the other; an epoch bump (sign out everywhere
with `remember_me_epoch`) for one voids the other's remember-me cookies, and on PAD SPACE collations an epoch row of one
is read as the other's. Single-session paths also need the secret session hash. No session takeover, no access to the
other account.

Probe (v1.16.0, MySQL 8.4.13 and MariaDB 11.8.9, sessions of `alice`, `Alice`, `álice`, `alice `, `ALICE  `):

| Column collation | revoke-all of `Alice` revoked | export of `alice` rows |
| --- | --- | --- |
| MySQL default `utf8mb4_0900_ai_ci` (also what the schema tool created) | `alice`, `Alice`, `álice` | 3 |
| MariaDB default `utf8mb4_uca1400_ai_ci`, `utf8mb4_unicode_ci`, `utf8mb4_general_ci` | all five | 5 |
| `utf8mb4_bin` | `Alice` only (case kept) | 2 (`alice`, `alice `) |
| `utf8mb4_0900_bin` / `utf8mb4_nopad_bin` (1.16.1 schema) | `Alice` only | 1 |

**Fix:** byte-exact owner predicate plus `===` re-check, refusal of padded and invisible-character ids, binary NO PAD
collation for new tables. Existing tables: run the `ALTER` in [UPGRADING](UPGRADING.md) (the fix holds without it,
except that the epoch table's unique key still merges look-alikes and makes their first epoch bump fail loudly).

## Owner images (1.18)

Uploads of profile pictures and logos (`owner_images`, opt-in). The image checks are StorageKitBundle 1.6's square image
checks:

- **Type from content only.** PNG, JPEG or still WebP: the magic bytes must match what `getimagesizefromstring()` reads.
  The name and the declared type are ignored. SVG, GIF, HTML and animated WebP are refused.
- **Size and pixel limits before decoding.** `upload.square.max_bytes` (2 MiB) is checked before anything is parsed.
  `upload.square.max_pixels` (16 MP, never above `upload.max_pixels`) and the memory left (progressive JPEG included)
  are read from the header, so a decompression bomb is refused without being decoded. A GD build without WebP refuses
  every upload with `off` (`ready()` is false), never a 500. Neither StorageKit nor UserKit rate-limits these uploads:
  put a limiter on your upload action.
- **Re-encoding.** The centred square is re-encoded as WebP (256 / 128 / 64 px). EXIF, GPS, XMP and any appended
  payload are dropped, so polyglots come out as plain WebP. Nothing is served as uploaded.
- **No path traversal.** Object keys are random and generated by the server. Kinds are `[a-z0-9_]{1,16}` and subject
  ids `[A-Za-z0-9_.:-]{1,64}`, validated before any call.
- **Access on serving.** StorageKit's download route asks `OwnerImageAccessInterface::readable()` per kind (`public`,
  `authenticated` or `host`) and answers 404 for missing and forbidden alike. Responses are `nosniff` with a sandbox
  CSP (proxy) or a short-lived pre-signed URL (redirect profiles). StorageKit's generic upload endpoint refuses the
  square-only contexts.
- **Changing an image.** `OwnerImageAccessInterface::writableTarget()` decides who may change an image. The default
  only allows a user's own `user`-kind image. The previous file is removed at once, and only within its own context.
- **One user class per subject id (audit QJ-M1).** The bare identifier of a user is a subject id only for
  `owner_images.user_class` (default: the class of the only profile); any other user object gets none unless it
  implements `OwnerImageSubjectInterface`. So `Admin#42` and `Customer#42` never share one image: neither can change
  the other's, and the GDPR export and erasure of one never touch the other's. Hosts with several user classes set
  `user_class` and give the others interface ids that are unique across classes.
- **Erased images are gone at once (audit QJ-L2).** `forget()` (GDPR erasure) and a removal whose bucket refused expire
  the file: StorageKit's download route answers 404 for it from then on, not only after the next purge.
- **Look-alike subjects (house rule LQ).** `user_kit_owner_image.subject_id` has a binary collation on MySQL /
  MariaDB, every row read is re-checked with `===`, and writes go by primary key.
- **Worker mode.** See [FRANKENPHP-WORKER-AUDIT](FRANKENPHP-WORKER-AUDIT.md).
- **Tests.** `tests/Integration/OwnerImage/*` (polyglot, bomb, SVG / GIF, access, download read check, look-alikes on
  MySQL / MariaDB / PostgreSQL in CI) and StorageKit's `SquareImageProcessorTest`.

## Account pause (1.25)

Opt-in (`account_pause`). It touches sign-in and authorization, so it is audited before every release that changes it.

- **Self-service only.** The pause and resume pages serve only the signed-in owner, and their URLs carry no user id.
  `pause()` and `resume()` refuse any actor other than the user (same class, same id, compared exactly). Admins use
  `account_status` (disable).
- **Every session is revoked.** That includes the current session and every other device. The container build fails
  when neither the session registry nor an invalidator of the host can do this, and when a firewall uses
  `remember_me` without the remember-me epoch (audit QUA-3): the epoch bump of `revokeAll()` is what refuses the
  cookies issued before the pause. A revocation that fails after the commit is logged and retried by a repeated pause
  (QUA-8). API tokens, OAuth refresh tokens and trusted devices are the host's:
  the host revokes them from `AccountPausedEvent`.
- **Fail closed.** While paused, every route is blocked unless it is explicitly allowed (the bundle pages,
  `allowed_routes`, `#[AllowedWhilePaused]`, the host policy, and an exact list of framework routes; audit QUA-1:
  1.25.0 drafts let every `_…` route through, including API Platform's `_api_*` operations). An impersonation is
  gated by both accounts (QUA-2). Only main requests of `PausableAccountInterface` token users are gated (QUA-5,
  QUA-9). A controller whose attribute cannot be read is blocked.
  Blocked answers are `private, no-store`.
- **Exact end.** The end is an instant in UTC, computed from the clock on every read. Nothing is cached between
  requests (worker mode), and a pause that ended is never "still paused" because a cron job did not run.
- **One effect per race.** Every write is a conditional `UPDATE` of the user's row. Only the write that changed the
  row dispatches an event, so a double submit cannot pause twice or extend a pause (409 `PAUSE_002`).
- **CSRF.** Both POST forms are FormKit CSRF forms, validated server-side (403 on a bad token). The duration is a choice
  among the configured values, never free input.
- **Optional re-authentication.** `account_pause_ui.require_recent_auth` asks the host's
  `RecentAuthenticationCheckerInterface` before pausing.
- **Disabled wins.** `AccountStatusUserChecker` checks `enabled` first. `block_sign_in` only adds a refusal for a paused
  account; it never lets a disabled account in. It runs after the credentials are verified, so a wrong password never
  reveals that an account is paused (QUA-4).
- **No foreign end dates.** `AccountPauseGuard` puts the end of a pause in its exception only for the signed-in
  account; `ACCOUNT_ACTIVE` abstains on subjects that are not accounts (QUA-12).
- **Tests.** `tests/Integration/Pause/*` (gate, pages, CSRF, events, sessions), `tests/Unit/Pause/*`, and the
  two-connection races in `tests/Load/AccountPauseRaceTest.php` (MySQL / MariaDB / PostgreSQL in CI).

## Runtime settings (1.26, REQ-RUNTIME-004)

Only the online threshold may come from the database (opt-in `runtime_settings.source: instance_settings`, or a host
provider). It is a display value, not a secret, a security control or an outbound endpoint, and `UserKitConfig` clamps it
to 1..86400 s, so a stored value can change what "online" means and nothing else. Env-only, never from the database:
every other key of the configuration, in particular the write throttle (`last_activity.update_throttle`), the conflict
answer, the session lifetimes and limits, `account_status`, `account_pause`, the client data minimisation, the personal
data switches and the root key `sessions.hash_secret`. A store error is logged with the exception class only and the
profile configuration applies.

## Logging

`LastActivitySubscriber` logs a `warning` with the exception class and message when the timestamp cannot be stored; no
user identifiers, tokens or session ids are logged. Nothing else in the bundle logs: the session registry reports
through events (`UserSessionStartedEvent`, `UserSessionsRevokedEvent`, `SessionLimitReachedEvent`,
`UserSessionsPurgedEvent`) that carry the owner reference, actor, reason and public ids — never a session id or hash.

## CSRF (REQ-SEC-005)

The only session mutations are the session pages' sign-out actions: FormKit CSRF-only forms validated server-side
(fail closed). Sign-out is never a GET. Since 1.25 the pause and resume pages also use FormKit CSRF forms; neither
action is ever a GET.

## Dependencies

Runtime dependencies are Symfony components (security, http-kernel, property-access, clock, form, security-csrf,
routing, twig-bundle, …), Doctrine ORM / DBAL, and since 1.9.0 `nowo-tech/ui-kit-bundle` and `nowo-tech/form-kit-bundle`
(session pages).
`composer audit` runs on the bundle and the demo before every release; Dependabot alerts are triaged and security fixes
ship as patch releases listed under *Security* in the [CHANGELOG](CHANGELOG.md).

## Supported Versions

| Version | Supported          |
| ------- | ------------------ |
| 1.x     | :white_check_mark: |

## Reporting a Vulnerability

We take the security of User Kit Bundle seriously. If you believe you have found a security vulnerability, please report it to us as described below.

### How to Report

**Please do not report security vulnerabilities through public GitHub issues.**

Instead, please send an email to: **hectorfranco@nowo.tech**

Include the following information in your report:

- Type of issue (e.g., buffer overflow, SQL injection, cross-site scripting, etc.)
- Full paths of source file(s) related to the issue
- The location of the affected source code (tag/branch/commit or direct URL)
- Any special configuration required to reproduce the issue
- Step-by-step instructions to reproduce the issue
- Proof-of-concept or exploit code (if possible)
- Impact of the issue, including how an attacker might exploit it

### Response Timeline

- **Initial Response**: Within 48 hours
- **Status Update**: Within 7 days
- **Resolution**: Varies depending on complexity

### Disclosure Policy

- We will confirm receipt of your vulnerability report
- We will work with you to understand and validate the issue
- We will develop and release a fix as quickly as possible
- We will publicly acknowledge your responsible disclosure (if desired)

## Preferred Languages

We prefer all communications to be in English or Spanish.

## Contact

- **Maintainer**: [Héctor Franco Aceituno](https://github.com/HecFranco)
- **Organization**: [nowo-tech](https://github.com/nowo-tech)

## Release security checklist (12.4.1)

Before tagging a release, confirm:

| Item | Notes |
|------|--------|
| **SECURITY.md** | This document is current and linked from the README where applicable. |
| **`.gitignore` and `.env`** | `.env` and local env files are ignored; no committed secrets. |
| **No secrets in repo** | No API keys, passwords, or tokens in tracked files. |
| **Recipe / Flex** | Default recipe or installer templates do not ship production secrets. |
| **Input / output** | Inputs validated; outputs escaped in Twig/templates where user-controlled. |
| **Dependencies** | `composer audit` run; issues triaged. |
| **Logging** | Logs do not print secrets, tokens, or session identifiers unnecessarily. |
| **Cryptography** | If used: keys from secure config; never hardcoded. |
| **Permissions / exposure** | Routes and admin features documented; roles configured for production. |
| **Limits / DoS** | Timeouts, size limits, rate limits where applicable. |
| **AI security audit (REQ-SEC-004)** | **Pass (good) / Low**, Appendix HU, 2026-11-07, `2f9db59`, on MySQL 8.4, MariaDB 11.4, Postgres 17 and SQLite, with two real processes. Open (Low): a revocation in the window with no row (HU-L4); a revoker straddling a rekey (HU-L5). |
| Earlier audits (REQ-SEC-004) | **Pass (good) / Low** — independent audit of the 1.9.0 session registry and pages (Appendix CC, 2026-11-01): first pass on `3081d15` Pass (conditional) / Medium; findings M1, M2, L1–L5 fixed and re-verified on `7d794a7` (Pass (good) / Low); the re-verification items N1–N4 fixed afterwards with regression tests (`SessionSecurityRegressionTest`, `SessionRecheckRegressionTest`). Open residuals: copied remember-me cookie, concurrent sign-ins vs. the limit, cache-store delay (all Low, documented above). Recorded in the Nowo monorepo `BUNDLES_SECURITY_ANALYSIS.md`. **1.10 (unreleased):** new surface (remember-me epoch and handler wrapping, host reasons / context, early JSON 401, revoked-row retention, user-removal listener) — audited in Appendix CQ (2026-11-02): **Pass (good) / Low** on `983a044` (F1–F3, I1–I4 fixed; F4 partial-cut residual Low, documented). **1.10.1:** CQ re-verification N1 (deferred re-issue lost on a request without the user's token / cookie) and N2 (sign-in in the revocation's second got an already-stale cookie) fixed, regression tests `SessionCqReverifyRegressionTest`; F4 window and secret rotation documented. **Unreleased:** `adopt()` (GY-L7, HP-I2) and the commit boundary (HP-L2): Appendix HU on `d8e93dd`, Pass (conditional) / Medium; HU-M1 fixed, delta check pending. |

Record confirmation in the release PR or tag notes.

