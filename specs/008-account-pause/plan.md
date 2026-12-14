# Plan: account pause

1. Model: `PausableAccountInterface` and `PausableAccountTrait` (two nullable UTC columns; getters re-read them as UTC).
2. Value objects and ports: `AccountPauseStatus`, `PauseDuration`, `PauseSubject`, `PauseRecord`, `ExpiredPause`,
   `PausedRequest`, `AccountPauseStoreInterface`, `PausedRequestPolicyInterface`, `RecentAuthenticationCheckerInterface`,
   the exceptions (`PAUSE_001` / `PAUSE_002`) and the events.
3. `DoctrineAccountPauseStore`:
   - conditional DQL `UPDATE`s through `UserKitTransactionRunner::statement()`;
   - the loaded entity is updated through its metadata and its original data, never with a flush;
   - effects are held in `CommitQueue`.
4. `AccountPauseManager`: self-service actor check, session revocation (registry or invalidator), and events after
   commit; lazy end and sweep.
5. Gate: `PausedAccountListener` (`kernel.request` priority 5, after the registry's checks; exception mapping).
   `AccountStatusUserChecker` gets the optional `block_sign_in`.
6. Pages: `AccountPausePages`, `AccountPauseController`, `AccountPauseRouteLoader`, the Twig templates on UiKit's form
   page, and the FormKit profile `user_kit`.
7. Configuration: the per-profile `account_pause` node, the root `account_pause_ui` node, `AccountPauseLoader`, and
   `AccountPausePass` (refuses a no-op invalidator; checks the recent-auth service). Owner images get the guard.
8. Tests: unit, integration (SQLite kernels: standard flow, worker kernel, configuration refusals) and load
   (two connections on MySQL / MariaDB / PostgreSQL). 100 % lines.
9. Deptrac (REQ-ARCH-002): `deptrac.yaml`, composer script, Makefile target, release-check, CI step,
   `docs/ARCHITECTURE.md`.
10. Docs: CHANGELOG, UPGRADING, CONFIGURATION, USAGE, SECURITY, CONCURRENCY, FRANKENPHP-WORKER-AUDIT, README; demo.
