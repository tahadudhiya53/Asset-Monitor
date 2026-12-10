# Testing

| Suite | Where | Command |
|---|---|---|
| Unit (pure helpers, plugin metadata, translations) | Host PHP | `composer test` |
| Integration (scans, detection, cleanup, restore, features, pages) | DDEV, host database | `ddev exec -d /var/www/html/plugins/Asset-Monitor php vendor/bin/phpunit -c phpunit.integration.xml.dist` |
| Security (controllers) | same | included above |
| Static analysis | Host | `composer phpstan` |
| Coding standard | Host | `composer check-cs` |
| Benchmark | DDEV | `php tests/benchmark/benchmark.php 100 1000 10000` |

Integration tests use `tests/_support/AssetMonitorFixture.php`: temporary volumes and a private
backup filesystem in the system temp folder, test content created in a transaction rolled back
after the class, a savepoint per test, project config never written, files cleared after each test,
scans limited to the test volumes. They never touch the host's own assets.

What the safety suite (`tests/integration/CleanupTest.php`) proves on real files and Craft's trash:
used, protected (every rule type and the event), draft-only, revision-only, uncertain, incomplete,
stale, too-old, changed, recent and template-changed assets are blocked; an asset used after the
dry run is skipped; a dry run changes nothing; no backup means nothing is removed; a file that
can't be deleted puts the asset back; a dry run runs once, with its token, for its maker; a locked
asset is skipped; restore brings back the same ID and UID; restoring over a taken name is refused
(a new asset is possible); Craft's own restore puts the file back; purge never touches a newer file
at the old path; interrupted moves are undone; manifests are written next to the backups.

Translations: `php tests/tools/generate-translations.php "$PWD"` regenerates
`src/translations/en/asset-monitor.php` from the source; `PluginTest` fails if a message is missing.

Not run locally: PostgreSQL (CI job), remote filesystems, 100,000-asset libraries, a browser pass
over the rendered control panel layout (pages are rendered by the tests, but not in a browser).
