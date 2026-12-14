# Feature Specification: Account pause

**Feature Branch**: `feat/1.25.0-account-pause`  
**Created**: 2026-12-14  
**Status**: Implemented (Unreleased, target v1.25.0)

**Package**: `nowo-tech/user-kit-bundle`  
**Configuration root**: `nowo_user_kit.profiles.<name>.account_pause`, `nowo_user_kit.account_pause_ui`  
**Baseline**: [`../001-baseline/spec.md`](../001-baseline/spec.md) (account status); [`../004-sessions/spec.md`](../004-sessions/spec.md) (session registry)  
**Origin**: a consumer app asked for a self-service pause of 7, 30 or 90 days. It must have an early resume and must
revoke every session. While paused, the owner may sign in only to resume or delete the account, profile changes are
blocked, and other members keep their access. The design proposal was accepted with every recommended option
(Q-UP-1 … Q-UP-10). The change is additive and off by default.

---

## Summary

| Unit | Purpose |
| ---- | ------- |
| `Model\PausableAccountInterface`, `Model\PausableAccountTrait` | Two nullable columns on the user, `paused_at` and `paused_until` (UTC) |
| `Pause\AccountPauseStatus`, `AccountPauseState`, `PauseDuration` | Value objects. The status is computed from the columns and the clock; the duration comes from the configured set only |
| `Pause\AccountPauseManagerInterface` (`AccountPauseManager`) | `status()`, `statusById()`, `pause()`, `resume()`, `endIfExpired()`, `sweep()` |
| `Pause\AccountPauseStoreInterface` (`Doctrine\DoctrineAccountPauseStore`) | Port for the conditional writes. Default: DQL `UPDATE` by id through `UserKitTransactionRunner` |
| `Pause\Http\PausedAccountListener` | Request gate, plus answers for `PAUSE_001` / `PAUSE_002` |
| `Pause\PausedRequestPolicyInterface`, `Attribute\AllowedWhilePaused` | Host decisions on which routes a paused account may reach |
| `Pause\AccountPauseGuard`, `Pause\Security\AccountPauseVoter` (`ACCOUNT_ACTIVE`) | Guards for host writes |
| `Pause\Ui\AccountPausePages`, `Pause\Controller\AccountPauseController`, `Pause\Routing\AccountPauseRouteLoader` | Optional pause and resume pages (UiKit form scaffold, FormKit CSRF) |
| `Pause\Command\SweepPausesCommand` | `nowo:user-kit:pause:sweep`: optional, ends expired pauses in batches |
| `Pause\PersonalData\AccountPauseExportProvider`, `AccountPauseEraser` | GDPR export section `account_pause`. The eraser clears the pause |
| `DependencyInjection\AccountPauseConfiguration`, `AccountPauseLoader`, `Compiler\AccountPausePass` | Configuration, wiring and build-time refusals |

---

## Requirements

- **FR-001** (Q-UP-1) The pause is stored in two nullable `datetime_immutable` columns on the user. Standard hosts use
  the trait; XML-mapped hosts map the two fields or implement the store port. Nothing changes until a profile sets
  `account_pause.enabled: true`.
- **FR-002** (Q-UP-2) `pause()` sets `paused_at = now` and `paused_until = now + days × 86400 s` (UTC, whole seconds).
  The status is computed on read: *paused* while `now < paused_until`, *ended* afterwards (the columns are still
  set), *active* when the columns are empty. No cron job is needed.
- **FR-003** (Q-UP-10) Pausing is one conditional `UPDATE` (`paused_until IS NULL OR paused_until <= :now`). If the
  account is already paused, the call throws `AccountAlreadyPausedException` (`PAUSE_002`, 409).
- **FR-004** (Q-UP-3, Q-UP-6) After the commit, pausing revokes every session of the account, the current one
  included. With the session registry it calls `revokeAll()` with reason `account_changed` and custom reason
  `account_paused`. Otherwise it calls the host's `SessionInvalidatorInterface`. Then it dispatches
  `AccountPausedEvent`. A failed revocation is logged, never thrown (the pause is committed); a repeated pause runs
  the revocation again (audit QUA-8). Remember-me cookies: when a firewall uses `remember_me`, the container build
  requires the remember-me epoch (`sessions.remember_me_epoch.enabled`), which `revokeAll()` bumps so every cookie
  issued before the pause is refused (audit QUA-3).
- **FR-005** (Q-UP-4) The container build fails when the pause is enabled and the session invalidator is the default
  no-op with no session registry.
- **FR-006** `resume()` is one conditional `UPDATE` (`paused_until > :now`) that clears both columns. It returns
  `false` when the account was not paused, and then ends an expired pause. After the commit it dispatches
  `AccountResumedEvent`; the session goes on.
- **FR-007** Lazy end (`lazy_end`, on by default): the first request of the account after the end clears the columns
  (`paused_until <= :now`). The sweep command does the same in batches. Only the write that changed the row
  dispatches `AccountPauseEndedEvent`.
- **FR-008** (Q-UP-5) Request gate on main requests behind a firewall, for signed-in pausable users whose profile
  enables the pause. These requests pass, checked in this order:
  1. the host policy (`true` or `false`; `null` defers to the steps below);
  2. the framework routes `_wdt`, `_wdt_stylesheet`, `_preview_error`, `_profiler*` and the firewall's `_logout_<firewall>` (an exact list, audit QUA-1: other `_…` routes such as API Platform's `_api_*` are
     gated);
  3. `redirect_route`;
  4. the bundle's pause routes;
  5. `allowed_routes`;
  6. `#[AllowedWhilePaused]` on the controller class or method.

  Any other request is blocked:
  - JSON requests (`api_path_prefixes`, a JSON `Accept` or `Content-Type`, or `_format`) get 403
    `application/problem+json` with `code: PAUSE_001` and `pausedUntil`, plus the header `X-Pause-Code`;
  - HTML requests get 303 to `redirect_route`;
  - without a router, the answer is a plain 403.

  Every blocked answer is `private, no-store`, and every block dispatches `PausedRequestBlockedEvent`. During an
  impersonation (`switch_user`) both accounts are gated: a paused impersonator reaches only the allowed routes and
  the exit of the impersonation, which the firewall answers before the gate (audit QUA-2, QUA-v-1). Only main
  requests are gated: allowed pages must not embed writing fragments (sub-requests), and token users that are not
  `PausableAccountInterface` (JWT payloads, DTOs, in-memory users) are not gated (audit QUA-5, QUA-9).
- **FR-009** By default the owner can sign in while paused. `block_sign_in` (off by default; needs `account_status`)
  refuses sign-in with `AccountPausedAuthException`, checked after the credentials only (`checkPostAuth`), so a wrong
  password never reveals the pause (audit QUA-4).
- **FR-010** UserKit's own profile writes refuse a paused actor with `PAUSE_001`. Today that means owner images. UI
  preferences and the product tour are fields the host writes, so the host guards them. Hosts guard their own writes
  with `AccountPauseGuard::assertActive()` (meant for the acting account; the end date is in the exception only for
  the signed-in account) or `ACCOUNT_ACTIVE` (the voter abstains on a subject that is not an account) (audit QUA-12).
- **FR-011** (Q-UP-8) Pause and resume are self-service only: the actor must be the user (same class, same id), or
  null. The pages serve only the signed-in owner and have no user id in the URL. A profile without the pause answers 404.
- **FR-012** (Q-UP-7) Pages:
  - `GET|POST {path}` offers a choice among the configured durations, primary action first, with a FormKit CSRF form.
    A bad token gives 403. An unknown or missing duration gives 422 with a flash message.
  - With `require_recent_auth`, the host's `RecentAuthenticationCheckerInterface` must agree (403 otherwise). The
    container build fails when the switch is on without that service.
  - After a pause the session is ended and the browser goes to the resume page.
  - `GET|POST {path}/resume` resumes and then goes to `after_resume_path`.
  - All texts are translated in the 7 locales.
- **FR-013** Events carry ids, profile names and instants only. They are dispatched after the outermost commit
  (`CommitQueue`) and are dropped on rollback.
- **FR-014** GDPR: the export gives `{status, pausedAt, pausedUntil}`, and erasure clears the pause. An erasure of a
  running pause is reported like an early end: `AccountResumedEvent` without an actor id (audit QUA-v-2). An erasure
  or a new pause after an end that was never cleared dispatches that `AccountPauseEndedEvent` first (audit QUA-10). A row
  whose start is after its end is read as paused until its end and logged as a warning, never thrown (audit QUA-6). A disabled account
  stays disabled: `account_status` is checked first.
- **FR-015** Worker mode with kernel reset off: no service keeps state, and the status is never memoised across
  requests.

## Non-goals

- Pausing someone else's account (administrators disable accounts instead).
- Revoking host-owned tokens. Hosts do that from `AccountPausedEvent`.
- An `AccountPaused` case in `RevocationReason`. It is deferred to 2.0, because a new case breaks exhaustive `match`.
- Runtime-settings providers for `durations` / `allowed_routes`.

## Acceptance

Covered by these tests:

- `tests/Integration/Pause/AccountPauseFlowTest.php`. It mirrors the consumer's acceptance case: two accounts; A
  pauses, A's sessions are gone, A signs in again and can reach only the allowed routes, B is unaffected; A resumes
  and gets full access again. It also covers the worker kernel.
- `tests/Integration/Pause/AccountPauseConfigurationTest.php` and `DoctrineAccountPauseStoreTest.php`.
- `tests/Unit/Pause/*` and `tests/Unit/DependencyInjection/Pause/*`.
- `tests/Load/AccountPauseRaceTest.php`, on MySQL / MariaDB / PostgreSQL.
