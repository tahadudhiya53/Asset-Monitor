# Contributing to Asset Monitor

Thanks for helping. Please open an issue before a large change, so we can agree on the approach.

## Setting up

The plugin is developed inside a Craft 5 project (a path repository) running in DDEV:

```bash
cd plugins/Asset-Monitor
composer install
```

## Checks

Every change must pass:

```bash
composer test          # unit tests (host PHP)
composer phpstan       # PHPStan level 5, src and tests
composer check-cs      # Craft's coding standard (composer fix-cs to fix)
ddev exec -d /var/www/html/plugins/Asset-Monitor php vendor/bin/phpunit -c phpunit.integration.xml.dist
```

Integration tests run against the host project's database inside one rolled-back transaction; they
never write project config YAML and only use their own temporary volumes. Don't remove tests or
weaken assertions to make a change pass.

## Rules that matter

- Never write to Craft's tables except through Craft's APIs (element saves, deletes, restores).
- Never classify an asset as unused when a check failed, was skipped or couldn't read the file.
- Anything that removes or changes files or content needs a dry run, a confirmation, a live
  recheck and an audit log entry, and must not be relaxable by a setting.
- Every user-facing string goes through `Craft::t('asset-monitor', …)` and has an entry in
  `src/translations/en/asset-monitor.php`.

See [CLAUDE.md](CLAUDE.md) for the architecture and conventions.

## Pull requests

One topic per pull request, with tests, and a line under `## Unreleased` in CHANGELOG.md.
