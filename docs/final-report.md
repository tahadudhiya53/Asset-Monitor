# Asset Monitor 5.0.0 — final delivery report

Date: 2026-12-10. Environment: DDEV (Craft CMS 5.11.3, PHP 8.4.22, MySQL 8.0) for integration;
host PHP 8.5.7 for unit tests, static analysis and coding standard.

## 1. Executive summary

Asset Monitor is implemented as a complete Craft CMS 5 plugin (`tahadudhiya53/craft-asset-monitor`,
handle `asset-monitor`, namespace `Tahadudhiya\AssetMonitor`, MIT), structured like the sibling
Alt-Monitor plugin. It scans every asset, detects usage through independent detectors, classifies
assets conservatively, reports storage, duplicates and asset health, enforces protection rules, and
cleans up only through dry runs, confirmations, live rechecks and verified backups into a
recoverable recycle bin. All eleven control panel pages and the console commands work against real
data. 131 unit tests and 115 integration and security tests pass; PHPStan level 5 and Craft's
coding standard report no errors. It is installed and scanned on the development site. PostgreSQL,
remote filesystems and 100,000-asset libraries are not verified (see sections 21–23).

## 2. Completed features

Scanning (full, incremental, volume, selected assets, website crawl; queue-based, resumable,
cancellable, one at a time, stale detection, retries, notifications) · usage detection (relations,
field content, user photos, templates/source files, optional crawl; extensible) · classification
with reasons and separate health flags · dashboard with real totals and charts · All Assets with 15
filters, sorting, pagination, bulk actions · asset page with evidence, file, protection,
duplicates, history · Asset Usage page · Unused Assets with warnings and cleanup · Duplicates
(SHA-256) with consolidation · Storage Analytics with breakdowns, snapshots and growth · Asset
Issues (missing, unindexed, oversized, empty, unexpected, unreadable, hash failures, unresolved
references) · Protected Assets (6 rule types, reasons, expiry, event) · safe cleanup · recycle bin
(restore exact/new, native-restore hook, purge, retention, recovery, manifests) · History & Reports
(scans, operations, audit log, exports) · CSV and ZIP exports, background exports, email reports ·
settings (7 tabs, config-file overrides, `allowAdminChanges`) · 17 permissions · 21 console
commands · scheduled scanning · Craft event integration (changes read in the background) · a
**Usage column in Craft's own Assets index** and a usage box in the asset editor.

## 3. Plugin architecture

Thin plugin class → 27 service components (each the only writer of its table) → lightweight
controllers (`BaseController`: CP request, declared permission per action, POST-only list, strict
input) → queue jobs (`ScanJob` one batch per job with state in the scan row; `ProcessChangesJob`,
`CleanupJob`, `ExportJob`, `RefreshProtectionJob`). Pure, unit-tested helpers hold the rules
(`Classifier`, `Eligibility`, `ProtectionMatcher`, `UrlGuard`, `PathGuard`, parsers…). See
[architecture.md](architecture.md) and [CLAUDE.md](../CLAUDE.md).

## 4. Final directory structure

```
Asset-Monitor/
├── .github/workflows/ci.yml
├── docs/ (architecture, usage-detection, cleanup-safety, backup-and-restore, filesystems,
│          extending, scheduling, testing, troubleshooting, security, plugin-store-listing,
│          release-checklist, final-report)
├── src/
│   ├── AssetMonitor.php, icon.svg, icon-mask.svg
│   ├── console/controllers/ (Scan, Storage, Duplicates, Cleanup, RecycleBin, Reports, Maintenance, Schedule)
│   ├── controllers/ (Base + 14 controllers)
│   ├── detectors/ (interfaces, Base, Relations, Content, UserPhoto, Template)
│   ├── enums/ (20) · errors/ · events/ (5) · helpers/ (16) · jobs/ (5)
│   ├── migrations/Install.php · models/ (Settings, Scan, ScanContext, Evidence, DetectorBatch)
│   ├── records/ (12) · services/ (27)
│   ├── templates/ (dashboard, assets, usage, unused, duplicates, storage, issues, protected,
│   │               recycle-bin, history, settings, _components)
│   ├── translations/en/asset-monitor.php (883 messages)
│   └── web/ (assets/cp: CpAsset, cp.css, cp.js · twig/Extension.php)
├── tests/ (unit, integration, security, _support, benchmark, tools)
├── CHANGELOG.md, CLAUDE.md, CONTRIBUTING.md, LICENSE.md, README.md, SECURITY.md
└── composer.json, ecs.php, phpstan.neon, phpunit.xml.dist, phpunit.integration.xml.dist
```

The spec's `assetbundles/`, `config/` and `integrations/` folders were not created: asset bundles
follow Craft's `web/assets/` convention, configuration is the `Settings` model plus
`config/asset-monitor.php`, and CKEditor/Redactor content needs no integration (Craft 5 stores all
field content in `elements_sites.content`, which the content detector reads).

## 5. Database schema

12 tables (`assetmonitor_` prefix): `assets` (per-asset results, PK assetId), `usages` (evidence),
`scans`, `protections`, `issues`, `snapshots`, `recycle_bin`, `operations`, `audit_log`, `exports`,
`crawl_urls`, `changes`. Foreign keys cascade from Craft's elements/volumes/sites only on rows that
describe live assets; `recycle_bin`, `operations` and `audit_log` have none so they outlive what
they describe (checked by `InstallationTest`). Indexes on status+volume, volume, hash, size, flags,
dates, evidence keys. Portable query builder only (PostgreSQL text cast for JSON content).

## 6. Usage detection methods

Relations table (any element type, any nesting), field content JSON (reference tags; URLs in
`src`/`href`/`srcset`/`poster`/`data-*`/CSS `url()`/quoted paths/Markdown; transform URLs;
encoded URLs), `users.photoId`, templates and source files (tags, URLs, literal asset queries,
file names, dynamic queries), optional crawl of approved domains. Content state resolved through
`elements_owners`. Details in [usage-detection.md](usage-detection.md).

## 7. Cleanup and recovery safety

21 blocking rules (`Eligibility`), dry run → token confirmation by its maker → per-asset lock and
live recheck → verified backup → manifest → Craft trash with file kept → file deleted and verified →
quarantined; compensating actions on every failure; `recover()` for interruptions; exact restore
through Craft's trash; restore as new asset; purge that never touches newer files; manifests before
uninstall. See [cleanup-safety.md](cleanup-safety.md) and [backup-and-restore.md](backup-and-restore.md).

## 8. Security protections

See [security.md](security.md): permissions on every action (enforced by a test), Craft asset
permissions in SQL, CSRF/POST, strict input, escaping, no SVG/HTML rendering, path traversal and
secret-file guards, SSRF guard with DNS pinning, private backups/exports, formula-safe CSV, safe ZIP,
locks, append-only audit log without secrets, no telemetry.

## 9. Performance improvements

Keyset batching everywhere; per-batch lookups (states, fields, assets, paths); SQL pre-filtering of
content rows; hashing only size collisions; folder-by-folder storage listing; one query per Assets
index page for the Usage column; change processing debounced per request; incremental scans of
changed/stale assets only.

## 10. Test results (actual)

| Suite | Result |
|---|---|
| Unit (`composer test`, PHP 8.5.7) | **131 tests, 346 assertions, OK** |
| Integration + security (`phpunit.integration.xml.dist`, DDEV PHP 8.4.22, MySQL 8.0) | **115 tests, 1,799 assertions, OK** |

Integration files: `ScanTest` (18), `CleanupTest` (26), `FeaturesTest` (9), `PagesTest` (21),
`InstallationTest` (3), `ControllerSecurityTest` (38).

## 11. Static analysis

PHPStan 2 level 5 (craftcms/phpstan rules), `src` and `tests`: **No errors.**

## 12. Coding standard

ECS with `craftcms/ecs` (`SetList::CRAFT_CMS_4`): **No errors.**

## 13. Composer audit

`composer audit` (plugin dependencies): **No security vulnerability advisories found.**
`composer validate`: valid, one warning (the `version` field, kept to match the sibling plugins).
(The host project's own lock file reports advisories in its packages; those aren't the plugin's.)

## 14. Supported versions

Requires Craft `^5.9.0`, PHP `>=8.2.0`. Tested: Craft 5.11.3 on PHP 8.4.22 (integration), PHP 8.5.7
(unit). CI matrix (not yet run): PHP 8.2/8.3/8.4 checks; MySQL 8.0 and PostgreSQL 15 integration.

## 15. Verified filesystem compatibility

Local filesystem only. Remote filesystems use the same Craft API but are untested.

## 16–19. Installation, configuration, console commands, scheduling

See [README](../README.md#installation), [Configuration](../README.md#configuration),
[Console commands](../README.md#console-commands) and [scheduling.md](scheduling.md). Cron:
`0 * * * * php craft asset-monitor/schedule/run`.

## Performance

Measured with `tests/benchmark/benchmark.php` (full scan, every check, local filesystem, DDEV):

| Assets | Scan | Jobs | Peak memory | Queries |
|---|---|---|---|---|
| 100 | 0.17 s | 17 | +4.5 MB | 630 |
| 1,000 | 0.63 s | 61 | +6.9 MB | 4,536 |
| 10,000 | 9.61 s | 512 | +12.4 MB | 43,935 |
| 100,000 | not measured | | | |

## 20. Plugin Store listing

[plugin-store-listing.md](plugin-store-listing.md) (name, descriptions, features, categories,
keywords, compatibility, free, GraphQL: no, MCP: no, screenshots) and
[release-checklist.md](release-checklist.md).

## 21. Known limitations

Use outside Craft can't be detected; the crawl doesn't run JavaScript or log in; dynamic template
queries make assets uncertain; exact restore depends on Craft's `softDeleteDuration`; a plugin
forcing hard deletes prevents exact restore; no GraphQL/MCP. See the README.

## 22. Unverified functionality

PostgreSQL; remote filesystems (S3, Azure, GCS); 100,000-asset libraries; email delivery through a
real mail transport (tested with the mailer's before-send event); the CI workflow itself; the
control panel layout in a real browser (pages are rendered by tests without Craft's outer layout)
including dark mode, keyboard navigation and screen readers.

## 23. Remaining blockers

None for development use. Before a public release: run CI (PostgreSQL), the manual checklist below,
and decide on the repository name and licence file name (release checklist).

## 24. Manual testing checklist

- [ ] Every page in light and dark mode, at phone width; keyboard-only navigation (filters, bulk bar, dialogs).
- [ ] Assets index: the Usage column appears (add it under View → Table columns if needed); the asset editor shows the Usage box.
- [ ] Dashboard scan buttons; progress updates and the page reloads when done; Cancel works.
- [ ] Unused Assets → select → Review cleanup → Move → History operation shows each result; file gone from the volume, item in the Recycle Bin.
- [ ] Restore (exact), restore as new after uploading a file with the same name, purge.
- [ ] Restore the same asset from Craft's own Assets → Trash: file comes back.
- [ ] Protection rules of each type block cleanup.
- [ ] Settings save; config-file override shows locked; read-only when `allowAdminChanges` is off.
- [ ] A user with only some volumes sees only those (lists, exports, dashboard, column).
- [ ] CSV opens in Excel/Numbers; ZIP download; email summary arrives (Mailpit in DDEV).
- [ ] Cron `schedule/run` starts a scheduled scan inside the window.
- [ ] Uninstall → manifests written next to backups → reinstall.

## 25. Production release readiness

**Ready for real use on MySQL with local storage**, after the manual checklist. **Not yet ready to
publish** to the Plugin Store until CI (including PostgreSQL) has run green and the release
checklist decisions are made. Nothing has been committed, pushed, tagged or published.
