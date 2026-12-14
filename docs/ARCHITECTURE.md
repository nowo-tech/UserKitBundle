# Architecture

## Table of contents

- [Shape of the bundle](#shape-of-the-bundle)
- [Architecture checks](#architecture-checks)

## Shape of the bundle

UserKit is a standard Symfony bundle. Its code is grouped by feature, not split into Domain / Application layers:
account status, last activity and presence, UI preferences, product tour, personal data, session registry, owner
images, and account pause. Hosts of both kinds are supported:

- **Standard hosts:** traits and attribute mapping on the user entity, and the Doctrine stores.
- **DDD hosts:** ports (store interfaces, ID forms such as `statusById()`), value objects and XML mapping.

The public surface of each feature is a set of interfaces and value objects; see [Usage](USAGE.md).

## Architecture checks

Deptrac checks the dependencies between the layers (REQ-ARCH-002). Since 1.25.0:

- The configuration is in `deptrac.yaml`. Run it with `composer deptrac` or `make deptrac`.
- It also runs in `make release-check` and in the CI PHPStan job.
- The run is strict: `deptrac analyse --no-progress --fail-on-uncovered --report-uncovered`, then
  `deptrac debug:unassigned`.
- The build fails on a violation, on a dependency on an unlisted vendor namespace, or on a class under `src/` that
  belongs to no layer.
- The expected result is "Violations 0, Uncovered 0" and "There are no unassigned tokens".

REQ-ARCH-002 is only Recommended for a bundle without a Domain / Application split. Rule 6 allows the two-layer
ruleset used here:

| Deptrac layer | Namespaces | May depend on |
| --- | --- | --- |
| `Runtime` | Everything under `Nowo\UserKitBundle\` except the two below | `Bundle` (only its `TRANSLATION_DOMAIN` constant), `psr/*`, Symfony contracts and components, Doctrine, Twig, UiKit / FormKit / transaction-contract / transaction-doctrine, the bridged packages (StorageKit, AuditKit, MigrationsKit contracts, Flysystem, Monolog), Igor's `#[WorkerSafe]` attribute |
| `Bundle` | `NowoUserKitBundle` | `DependencyInjection`, `Runtime`, Symfony |
| `DependencyInjection` | `DependencyInjection` (configuration trees, loaders, compiler passes) | every layer (composition root) |

In short, the runtime code never depends on the composition root. `skip_violations` stays empty, and the list may
only shrink.
