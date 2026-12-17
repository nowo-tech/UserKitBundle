# User Kit Bundle

[![CI](https://github.com/nowo-tech/UserKitBundle/actions/workflows/ci.yml/badge.svg)](https://github.com/nowo-tech/UserKitBundle/actions/workflows/ci.yml) [![Packagist Version](https://img.shields.io/packagist/v/nowo-tech/user-kit-bundle.svg?style=flat)](https://packagist.org/packages/nowo-tech/user-kit-bundle) [![Packagist Downloads](https://img.shields.io/packagist/dt/nowo-tech/user-kit-bundle.svg)](https://packagist.org/packages/nowo-tech/user-kit-bundle) [![License](https://img.shields.io/badge/license-MIT-blue.svg)](LICENSE) [![PHP](https://img.shields.io/badge/PHP-8.2%2B-777BB4?logo=php)](https://php.net) [![Symfony](https://img.shields.io/badge/Symfony-7.4%20%7C%208.0%20%7C%208.1%2B-000000?logo=symfony)](https://symfony.com) [![GitHub stars](https://img.shields.io/github/stars/nowo-tech/UserKitBundle.svg?style=social&label=Star)](https://github.com/nowo-tech/UserKitBundle) [![Coverage](https://img.shields.io/badge/Coverage-100%25-brightgreen)](#tests-and-coverage)

> ⭐ **Found this useful?** Install from [Packagist](https://packagist.org/packages/nowo-tech/user-kit-bundle) and give the repo a star on GitHub.

Symfony bundle for **user account lifecycle and presence**: enable/disable accounts (`UserChecker`), throttled `lastActivityAt` updates, configurable online detection and an opt-in **session registry** (where am I signed in, sign out a device, concurrent-session limits).
Designed to complement [`nowo-tech/auth-kit-bundle`](https://github.com/nowo-tech/AuthKitBundle) without a hard Composer dependency.

![FrankenPHP Friendly Worker Mode](docs/images/frankenphp-friendly.png)

This bundle is **FrankenPHP worker mode friendly**.

<table>
  <tr>
    <td align="center" width="50%">
      <img src="docs/images/demo/my-sessions.webp" alt="My sessions page listing the current Chrome session and a Firefox session, each with device, network, sign-in time and last activity" />
      <br /><sub>"My sessions" — every signed-in browser, the current one flagged</sub>
    </td>
    <td align="center" width="50%">
      <img src="docs/images/demo/sign-out-session.webp" alt="Confirmation dialog to sign out the Firefox session from My sessions" />
      <br /><sub>Sign out another session — it is signed out on its next request</sub>
    </td>
  </tr>
  <tr>
    <td align="center" width="50%">
      <img src="docs/images/demo/pause-account.webp" alt="Pause my account page with the 7, 30 and 90 day choices, the Pause my account button first and Cancel" />
      <br /><sub>"Pause my account" (1.25.0, opt-in) — every session is signed out</sub>
    </td>
    <td align="center" width="50%">
      <img src="docs/images/demo/pause-resume.webp" alt="Account paused page showing when the pause ends, with the Resume my account button" />
      <br /><sub>A paused account signs in to this page and can resume</sub>
    </td>
  </tr>
</table>

## Features

- **`enabled` / disabled accounts** — `AccountStatusUserChecker` blocks login for disabled users
- **`lastActivityAt`** — updated on authenticated HTTP requests (throttled)
- **`online_threshold`** — `UserPresenceResolver::isOnline()` and optional Twig `user_is_online()`
- **Named profiles** — separate config per user entity (`User`, `Admin`, …) with O(1) class resolution
- **Session invalidation hook** — optional Doctrine listener that calls your `SessionInvalidatorInterface` when an account is disabled (default implementation is a no-op)
- **Optional traits** — `EnabledUserTrait`, `LastActivityTrait`
- **UI preferences** — `UiPreferences` embeddable / `UiPreferencesTrait` (locale, theme, width, density, motion, font scale, contrast, sidebar, footer) and the Twig `user_ui_html_attributes()` helper for `<html>` `data-*` attributes
- **Product tour progress** — `ProductTourProgress` embeddable / trait (`markPageSeen()`, `hasSeenPage()`, `syncEnabledPages()`)
- **GDPR self-service SPI** (opt-in) — tagged export providers / erasers / erasure guards, versioned JSON `PersonalDataExporter`, transactional `PersonalDataEraser` with veto hook
- **Session registry and limits** (opt-in, `sessions.enabled`) — one row per signed-in session (HMAC of the id only, browser / OS names, truncated IP), revoked sessions signed out on their next request with any session handler, "My sessions" and admin pages (UiKit + FormKit CSRF-only actions), sign out one / all others / everywhere, concurrent-session limit (`evict_oldest` / `reject_new`, per-user resolver), automatic sign-out on password change and account disable, audit events, retention purge command, GDPR export / erasure
- **Owner images** (opt-in, `owner_images`, 1.18) — profile pictures and organization logos as square WebP images on StorageKitBundle 1.6+ (content-typed, size / pixel caps before decoding, re-encoded, no SVG), access, pointer and storage ports for standard and DDD hosts, Twig `user_avatar()` / `owner_image()`, `OwnerImageType` with UiKit's crop step, GDPR export / erasure
- **Account pause** (opt-in, `account_pause`, 1.25) — the owner pauses their own account for 7 / 30 / 90 days (configurable). Every session is revoked. While paused, sign-in still works but only the allowed routes answer: other pages redirect to the resume page and APIs get a 403 `PAUSE_001` problem. The owner can resume early. The pause ends at its exact instant (UTC) with no cron job; an optional sweep command exists. Events after commit, UiKit + FormKit pages, `AccountPauseGuard` / `ACCOUNT_ACTIVE` voter, GDPR export / erasure
- **Translations** — domain `NowoUserKitBundle` (`de`, `en`, `es`, `fr`, `it`, `nl`, `pt`)

## Quick start

```bash
composer require nowo-tech/user-kit-bundle
```

```yaml
# config/packages/nowo_user_kit.yaml
nowo_user_kit:
    default_profile: default
    profiles:
        default:
            user_class: App\Entity\User
            account_status:
                enabled: true
            last_activity:
                enabled: true
                online_threshold: 300
```

The legacy flat layout (`user_class` at root) remains supported. See [Configuration](docs/CONFIGURATION.md).

Session registry (opt-in; create the `user_kit_session` table with Doctrine Migrations, see [Upgrading](docs/UPGRADING.md#to-190)):

```yaml
nowo_user_kit:
    sessions:
        enabled: true
        limit: { max_sessions: 5, policy: evict_oldest }
        web_ui: { enabled: true }   # routes: type nowo_user_kit_sessions
```

## Requirements

- PHP 8.2+
- Symfony 7.4 | 8.x
- Doctrine ORM; `nowo-tech/ui-kit-bundle` and `nowo-tech/form-kit-bundle` (installed with the bundle; used by the session pages)

## AuthKit coexistence

```
Login (AuthKit) → form_login → UserProvider → UserChecker (UserKit) → OK / blocked
```

Use the same `user_class` in both bundles. UserKit may inherit `user_class` from `nowo_auth_kit.user_class` when that parameter exists.

## Demo

```bash
make -C demo up    # Symfony 8.1 — http://localhost:8023
```

Login with `demo@user-kit.test` / `demo`, then open **My sessions** (sign in from a second browser to see two sessions).

Playwright e2e (login → My sessions → sign out another session) and the README screenshots run against the running demo
(REQ-DEMO-013):

```bash
make test-e2e          # official Playwright image, demo/symfony8/e2e
make demo-screenshots  # refresh docs/images/demo/*.webp
```

The demo runs under **FrankenPHP** in Docker. See [demo/README.md](demo/README.md) and [docs/DEMO-FRANKENPHP.md](docs/DEMO-FRANKENPHP.md) for development vs production setup, including **FrankenPHP worker mode** for production.

## Development

```bash
make up
make test-coverage-100
make phpstan
make igor
```

## Documentation

- [Installation](docs/INSTALLATION.md)
- [Configuration](docs/CONFIGURATION.md)
- [Usage](docs/USAGE.md) — [Standard Symfony host](docs/USAGE.md#standard-symfony-host) and
  [DDD / hexagonal host](docs/USAGE.md#using-it-from-a-ddd--hexagonal-application)
- [Contributing](docs/CONTRIBUTING.md)
- [Code of Conduct](CODE_OF_CONDUCT.md)
- [Changelog](docs/CHANGELOG.md)
- [Upgrading](docs/UPGRADING.md)
- [Release](docs/RELEASE.md)
- [Security](docs/SECURITY.md)
- [Engram](docs/ENGRAM.md)
- [Spec-driven development](docs/SPEC-DRIVEN-DEVELOPMENT.md)
- [GitHub Spec Kit](docs/SPEC-KIT.md)

### Additional documentation

- [Templates](docs/TEMPLATES.md)
- [GitHub Actions CI requirements](docs/GITHUB_CI.md)
- [PSR evaluation (REQ-CS-007)](docs/PSR.md)
- [Demo with FrankenPHP](docs/DEMO-FRANKENPHP.md)
- [FrankenPHP worker audit](docs/FRANKENPHP-WORKER-AUDIT.md)
- [Concurrency (write paths, 409 + CONFLICT codes, host options, residual risks)](docs/CONCURRENCY.md)
- [High load (transactions, retries, locks)](docs/HIGH-LOAD.md)
- [Baseline product spec](specs/001-baseline/spec.md)
- [Code inventory](specs/001-baseline/code-inventory.md)
- [UI preferences spec (002)](specs/002-ui-preferences/spec.md)
- [Personal data (GDPR) spec (003)](specs/003-personal-data/spec.md)
- [Session registry spec (004)](specs/004-sessions/spec.md)
- [Account pause spec (008)](specs/008-account-pause/spec.md)
- [Architecture (Deptrac layers)](docs/ARCHITECTURE.md)

## Tests and coverage

- **Tests:** PHPUnit unit and integration suites, the real-database `load` and `collation` suites (MySQL 8.4, MariaDB 11.4, PostgreSQL 16; `make test-with-db`, `make test-coverage-with-db`), Playwright e2e on the demo (`make test-e2e`)
- **PHP:** 100% line coverage on `src/` (5112/5112 lines, CI run 49884023391 on `main`; verified via `make test-coverage-100`)
- **TS/JS:** N/A (no TypeScript or JavaScript sources)
- **Python:** N/A
- **Compatibility:** PHP 8.2+ · Symfony 7.4 / 8.x (CI matrix)

## Package

- **Composer:** `nowo-tech/user-kit-bundle`
- **Config root:** `nowo_user_kit`

