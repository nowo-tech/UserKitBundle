SHELL := /bin/bash

# Makefile for User Kit Bundle
# Simplifies Docker commands for development.
# All dev targets use the root docker-compose.yml (single file).

COMPOSE_FILE := docker-compose.yml
# Prefer Compose V2 plugin (GitHub Actions / modern Docker Desktop); fall back to docker-compose V1 (REQ-MAKE-010).
COMPOSE_BIN := $(shell docker compose version >/dev/null 2>&1 && echo "docker compose" || echo "docker-compose")
COMPOSE     := $(COMPOSE_BIN) -f $(COMPOSE_FILE)
SERVICE_PHP := php

.PHONY: test-with-db test-coverage-with-db db-up db-down help up down down-dev build shell install test test-coverage test-coverage-100 coverage-check coverage-php-percent cs-check cs-fix rector rector-dry phpstan igor deptrac qa release-check release-check-demos demo-smoke composer-sync clean update validate validate-translations assets setup-hooks check-no-cursor-coauthor check-open-prs strip-cursor-coauthor-from-history check-no-raw-html-form check-twig-extra test-e2e demo-screenshots

# Default target
help:
	@echo "User Kit Bundle - Development Commands"
	@echo ""
	@echo "Usage: make <target>"
	@echo ""
	@echo "Targets:"
	@echo "  up            Start Docker container"
	@echo "  down          Stop Docker container"
	@echo "  down-dev      Stop Docker container (dev alias)"
	@echo "  build         Rebuild Docker image (no cache)"
	@echo "  shell         Open shell in container"
	@echo "  install       Install Composer dependencies (starts container if needed)"
	@echo "  test          Run PHPUnit tests"
	@echo "  test-coverage Run tests with code coverage"
	@echo "  test-with-db  Load suite on MySQL 8.4, MariaDB 11.4 and PostgreSQL 16 (compose profile db, REQ-TEST-005)"
	@echo "  test-coverage-with-db  Same load suite with coverage text"
	@echo "  test-coverage-100 Run tests and enforce 100% coverage"
	@echo "  cs-check      Check code style"
	@echo "  cs-fix        Fix code style"
	@echo "  rector        Apply Rector refactoring"
	@echo "  rector-dry    Run Rector in dry-run mode"
	@echo "  phpstan       Run PHPStan static analysis"
	@echo "  igor          Run Igor worker-state audit (REQ-CS-008)"
	@echo "  deptrac       Check the layer dependencies of src/ (REQ-ARCH-002)"
	@echo "  qa            Run all QA checks (cs-check + test)"
	@echo "  check-no-raw-html-form Fail on raw <form>/<input>/<textarea>/<select> in Twig (REQ-TWIG-005)"
	@echo "  check-twig-extra       twig/extra-bundle in the package and every Twig demo (REQ-TWIG-004)"
	@echo "  test-e2e      Playwright e2e against demo/symfony8 (REQ-DEMO-013)"
	@echo "  demo-screenshots Refresh docs/images/demo/*.webp from the running demo (REQ-DEMO-013)"
	@echo "  release-check Pre-release: co-author/open-PR/raw-form/Twig Extra checks, composer-sync, cs-fix, cs-check, rector-dry, phpstan, igor, deptrac, translations, 100% coverage, demo checks, e2e"
	@echo "  composer-sync Validate composer.json and align composer.lock (no install)"
	@echo "  clean         Remove vendor and cache"
	@echo "  update        Update composer.lock (composer update)"
	@echo "  validate      Run composer validate --strict"
	@echo "  validate-translations Validate translation YAML and key parity"
	@echo "  assets        No-op (no frontend assets in this bundle)"
	@echo "  setup-hooks   Install git pre-commit hooks"
	@echo ""
	@echo "Demos: use make -C demo or make -C demo/<demo-name>"
	@echo ""

# Rebuild Docker image (no cache)
build:
	$(COMPOSE) build --no-cache

# Build and start container
up:
	$(COMPOSE) build
	$(COMPOSE) up -d
	@echo "Waiting for container to be ready..."
	@sleep 2
	@echo "Installing dependencies..."
	$(COMPOSE) exec -T $(SERVICE_PHP) composer install --no-interaction
	@echo "✅ Container ready!"

# Stop container
down:
	$(COMPOSE) down

down-dev: down

# Open shell in container
shell: ensure-up
	$(COMPOSE) exec $(SERVICE_PHP) sh

# Ensure container is running (start if not). Used by install, test, cs-check, cs-fix, qa, rector, phpstan.
ensure-up:
	@if ! $(COMPOSE) exec -T $(SERVICE_PHP) true 2>/dev/null; then \
		echo "Starting container..."; \
		$(COMPOSE) up -d; \
		sleep 3; \
		$(COMPOSE) exec -T $(SERVICE_PHP) composer install --no-interaction; \
	fi

# Install dependencies
install: ensure-up
	$(COMPOSE) exec -T $(SERVICE_PHP) composer install

# Run tests (no -T so PHPUnit shows colors in console)
test: ensure-up
	$(COMPOSE) exec $(SERVICE_PHP) composer test

# Run tests with coverage (no -T so coverage is shown in console with colors)
# REQ-TEST-005: the real-database load suite (tests/Load, like the CI job "Load readiness") against MySQL 8.4,
# MariaDB 11.4 and PostgreSQL 16 from the root compose (profile db). Override the URLs with the variables below.
# The compiled test kernels (cache under /tmp/nowo-user-kit-sessions-tests) bake the database URL in: cleared per server.
USER_KIT_LOAD_MYSQL_URL    ?= mysql://root@mysql:3306/user_kit_load?serverVersion=8.4.0&charset=utf8mb4
USER_KIT_LOAD_MARIADB_URL  ?= mysql://root@mariadb:3306/user_kit_load?serverVersion=11.4.0-MariaDB&charset=utf8mb4
USER_KIT_LOAD_POSTGRES_URL ?= postgresql://postgres@postgres:5432/user_kit_load?serverVersion=16&charset=utf8
USER_KIT_LOAD_URLS = '$(USER_KIT_LOAD_MYSQL_URL)' '$(USER_KIT_LOAD_MARIADB_URL)' '$(USER_KIT_LOAD_POSTGRES_URL)'

db-up: ensure-up
	$(COMPOSE) --profile db up -d --wait mysql mariadb postgres

db-down:
	$(COMPOSE) --profile db stop mysql mariadb postgres

test-with-db: db-up
	@for url in $(USER_KIT_LOAD_URLS); do \
		$(COMPOSE) exec -T $(SERVICE_PHP) rm -rf /tmp/nowo-user-kit-sessions-tests; \
		$(COMPOSE) exec -T -e USER_KIT_LOAD_DATABASE_URL="$$url" $(SERVICE_PHP) vendor/bin/phpunit --no-coverage --fail-on-skipped --testsuite load || exit 1; \
	done

test-coverage-with-db: db-up
	@for url in $(USER_KIT_LOAD_URLS); do \
		$(COMPOSE) exec -T $(SERVICE_PHP) rm -rf /tmp/nowo-user-kit-sessions-tests; \
		$(COMPOSE) exec -T -e USER_KIT_LOAD_DATABASE_URL="$$url" $(SERVICE_PHP) vendor/bin/phpunit --coverage-text --fail-on-skipped --testsuite load || exit 1; \
	done

test-coverage: ensure-up
	$(COMPOSE) exec $(SERVICE_PHP) composer test-coverage | tee coverage-php.txt
	./.scripts/php-coverage-percent.sh coverage-php.txt

test-coverage-100: ensure-up
	$(COMPOSE) exec $(SERVICE_PHP) composer test-coverage
	$(COMPOSE) exec $(SERVICE_PHP) php .scripts/coverage-check-100.php

coverage-check: test-coverage-100

# Check code style
cs-check: ensure-up
	$(COMPOSE) exec -T $(SERVICE_PHP) composer cs-check

# Fix code style
cs-fix: ensure-up
	$(COMPOSE) exec -T $(SERVICE_PHP) composer cs-fix

# Rector
rector: ensure-up
	$(COMPOSE) exec -T $(SERVICE_PHP) composer rector

# Rector dry-run
rector-dry: ensure-up
	$(COMPOSE) exec -T $(SERVICE_PHP) composer rector-dry

# PHPStan
phpstan: ensure-up
	$(COMPOSE) exec -T $(SERVICE_PHP) composer phpstan

# Run all QA
qa: ensure-up
	$(COMPOSE) exec -T $(SERVICE_PHP) composer qa

# Pre-release checks (no demos healthcheck if demo/Makefile has no release-verify; optional)

# Run Igor worker-state audit (REQ-CS-008)
igor: ensure-up
	$(COMPOSE) exec -T php composer igor
deptrac: ensure-up
	$(COMPOSE) exec -T $(SERVICE_PHP) composer deptrac
release-check: ensure-up check-no-cursor-coauthor check-open-prs check-no-raw-html-form check-twig-extra composer-sync cs-fix cs-check rector-dry phpstan igor deptrac validate-translations coverage-check release-check-demos test-e2e

# REQ-TWIG-004: twig/extra-bundle + twig/string-extra in the package and in every demo that renders Twig.
check-twig-extra:
	@chmod +x .scripts/check-twig-extra.sh
	@./.scripts/check-twig-extra.sh

# REQ-DEMO-013: Playwright e2e and README screenshots (demo/symfony8).
test-e2e:
	$(MAKE) -C demo/symfony8 test-e2e

demo-screenshots:
	$(MAKE) -C demo/symfony8 demo-screenshots

check-no-raw-html-form:
	@chmod +x .scripts/check-no-raw-html-form.sh
	@./.scripts/check-no-raw-html-form.sh

release-check-demos:
	@if [ -f demo/Makefile ]; then $(MAKE) -C demo release-check; fi

# Validate composer and sync lock (no install)
composer-sync: ensure-up
	$(COMPOSE) exec -T $(SERVICE_PHP) composer validate --strict
	$(COMPOSE) exec -T $(SERVICE_PHP) composer install --no-interaction --prefer-dist

# Clean vendor and cache
clean:
	rm -rf vendor
	rm -rf .phpunit.cache
	rm -rf coverage
	rm -f coverage.xml
	rm -f .php-cs-fixer.cache

# Update composer.lock
update: ensure-up
	$(COMPOSE) exec -T $(SERVICE_PHP) composer update

# Validate composer.json
validate: ensure-up
	$(COMPOSE) exec -T $(SERVICE_PHP) composer validate --strict

# Validate translation files (syntax + key parity across required locales)
validate-translations: ensure-up
	$(COMPOSE) exec -T $(SERVICE_PHP) php vendor/bin/yaml-lint src/Resources/translations
	$(COMPOSE) exec -T $(SERVICE_PHP) php .scripts/validate-translation-keys.php

# No-op for bundles without frontend assets
assets:
	@echo "No frontend assets in this bundle."

# Setup git hooks for pre-commit checks
check-no-cursor-coauthor:
	@chmod +x .scripts/check-no-cursor-coauthor.sh
	@./.scripts/check-no-cursor-coauthor.sh HEAD

check-open-prs:
	@chmod +x .scripts/check-open-prs.sh
	@GH_REPO=nowo-tech/UserKitBundle ./.scripts/check-open-prs.sh

# REQ-TEST-011: boot the demo and expect HTTP 200 (the demo PHPUnit suite stays in release-check-demos).
demo-smoke:
	@if [ -f demo/Makefile ]; then $(MAKE) -C demo demo-smoke; else echo "No demo/Makefile — skip demo-smoke"; fi

setup-hooks:
	@chmod +x .githooks/pre-commit 2>/dev/null || true
	@chmod +x .githooks/commit-msg 2>/dev/null || true
	@git config core.hooksPath .githooks
	@echo "✅ Git hooks installed (.githooks — includes commit-msg for REQ-GIT-001)."


# REQ-MAKE-008: update-deps (REQ-MAKE-008)
BUNDLE_ROOT := $(abspath $(dir $(lastword $(MAKEFILE_LIST))))
# Optional: monorepo helper absent on standalone GitHub Actions checkout (REQ-MAKE-009).
-include $(BUNDLE_ROOT)/../.scripts/Makefile.update-deps.mk

strip-cursor-coauthor-from-history:
	@chmod +x .scripts/strip-cursor-coauthor-from-history.sh
	@./.scripts/strip-cursor-coauthor-from-history.sh main
