# Tasks: account pause

- [x] T001 Model interface and trait (nullable columns, UTC getters, `clearAccountPause()`)
- [x] T002 Value objects, ports, exceptions, events
- [x] T003 Doctrine store (conditional DQL updates, entity mirrored without flush, effects after commit)
- [x] T004 Manager (self-service, revocation through registry or invalidator, lazy end, sweep)
- [x] T005 Request gate and exception answers; `block_sign_in` in `AccountStatusUserChecker`
- [x] T006 Pause / resume pages (UiKit + FormKit CSRF, 7 locales), route loader, optional recent-auth port
- [x] T007 Configuration, loader, compiler pass refusals; owner-image guard
- [x] T008 Sweep command; GDPR export provider and eraser
- [x] T009 Tests at 100 % lines (unit, integration, worker kernel, load races on MySQL / MariaDB / PostgreSQL)
- [x] T010 Deptrac (REQ-ARCH-002) with CI and release-check
- [x] T011 Docs (CHANGELOG, UPGRADING, CONFIGURATION, USAGE, SECURITY, CONCURRENCY, worker audit, architecture, README)
- [x] T012 Demo: pause enabled for the demo user, routes and link
