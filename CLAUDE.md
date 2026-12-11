# CLAUDE.md — Asset Monitor

Development guide for the Asset Monitor Craft CMS plugin. Read it before changing anything; the
code is the source of truth for what exists, this file for the rules behind it.

## Identity

| | |
|---|---|
| Handle | `asset-monitor` |
| Composer package | `tahadudhiya53/craft-asset-monitor` (path repository `plugins/Asset-Monitor` in the host project) |
| Namespace / tests | `Tahadudhiya\AssetMonitor\` / `Tahadudhiya\AssetMonitor\Tests\` |
| Plugin class | `Tahadudhiya\AssetMonitor\AssetMonitor` |
| Target | Craft CMS `^5.9.0` (host runs 5.11), PHP `>=8.2.0` (platform pinned to 8.2.0) |
| Tables / permissions / translation category | `assetmonitor_*` / `assetMonitor:*` / `asset-monitor` |
| Version / schema version | `5.0.0` / `1.0.0` — never bump during development; `PluginTest` fails if either moves |
| License | MIT (`PluginTest` checks) |

Conventions shared with the sibling plugins (Alt-Monitor is the closest reference): thin plugin
class, typed service components with getters, records with a `TABLE` constant used only for
schema, one `Install` migration until release, enums with `label()`, strict input parsing in
controllers, tests grouped by category (`unit`, `integration`, `security`).

## The safety rules (not negotiable)

1. **Never call an asset unused on missing information.** A failed, skipped or disabled required
   detector, an unreadable file (permission, network, storage error), trashed-only or
   low-confidence evidence, or a dynamic template query → *uncertain*. Only `Classifier` decides.
2. **Nothing removes or changes files or content without**: a dry run (`Operations::createPreview`),
   a one-time confirmation token tied to the person, a live recheck of every rule under a per-asset
   mutex (`Cleanup::check(..., liveChecks: true)` → `Eligibility::blockers`), a verified backup, and
   an audit log entry. Console commands go through the same code; non-interactive runs need
   `--confirm` (Yii's `confirm()` returns true without a terminal — never rely on it).
3. **Settings can only make cleanup stricter.** Backups, draft/revision protection and the
   uncertain rules are not settings. Validated minimums: age ≥ 1 day, scan age ≥ 1 h, retention ≥
   1 day, bulk ≤ 500.
4. **Never write Craft's tables directly.** Elements are saved, trashed, restored and hard-deleted
   through `Elements`; files through the volume's filesystem. Reads use read-only queries.
5. **Never read outside the project or run what is read.** `PathGuard` + `SourceFiles`; the crawl
   only through `UrlGuard` with pinned DNS and manual redirects.
6. **Records that must outlive assets** (recycle bin, operations, audit log) have no foreign keys.
7. **Uninstalling never deletes backups**; `Install::safeDown()` writes manifests first.

## Architecture

```
Controller (BaseController: CP request + declared permission per action, POST-only list, strict input)
   └─ Service (business logic, owns its table)
        └─ Craft element/filesystem API, or Query on its own tables
Queue job (ScanJob: one bounded batch per job, state in the scan row, then queue the next)
```

| Component (getter) | Class | Owns / does |
|---|---|---|
| `scans` | `services/Scans` | Only writer of `assetmonitor_scans`. Start (mutex, one at a time, incremental scope), save phase/cursor, detector outcomes, warnings, complete/fail/cancel (marks touched assets stale), stale-scan detection, `EVENT_AFTER_SCAN` |
| `inventory` | `services/Inventory` | Only writer of asset rows' file columns. Reads Craft assets in scope by keyset; `probe()` sorts missing vs permission vs storage/network errors; flags oversized/empty/unexpected; invalidates hashes; snapshot (`assetDateModified/Updated`) only during scans |
| `storageScanner` | `services/StorageScanner` | Lists volumes folder by folder (cursor holds the folder stack) → unindexed-file issues, transform bytes |
| `hashes` | `services/Hashes` | Streamed SHA-256 of same-size files only; duplicate flags; groups (visible members only) |
| `detection` | `services/Detection` | Detector registry (`EVENT_REGISTER_DETECTORS`), `currentUses()` (live recheck), change tracking (`rememberChanges`, `processChanges`) |
| `usages` | `services/Usages` | Only writer of `assetmonitor_usages` (evidence, upsert by key), pruning per detector after a completed pass, presentation with permission-aware titles |
| `elementStates` | `services/ElementStates` | Live/draft/revision/trashed + root element, walking `elements_owners` (multi-owner: best state wins) |
| `fieldMap` | `services/FieldMap` | Layout element UID → field, for content JSON |
| `assetLookup` | `services/AssetLookup` | Resolver of volume URLs; batch lookups by ID, path, file name, pattern, UID |
| `classification` | `services/Classification` | Only writer of usage columns; `dateScanned` = scan start when every detector ran (`fullDetection`) |
| `protection` | `services/Protection` | Rules (only writer), `protectionFor()` (live, incl. `EVENT_CHECK_PROTECTION`), cached `isProtected` flags |
| `cleanup` | `services/Cleanup` | Eligibility facts, dry runs, confirm, run (per-asset mutex, recheck, quarantine), unindexed-file cleanup |
| `operations` | `services/Operations` | Only writer of `assetmonitor_operations`: previews, token claim (atomic status change), results |
| `recycleBin` | `services/RecycleBin` | Only writer of `assetmonitor_recycle_bin`: quarantine (backup → manifest → trash keeping file → delete file → verify), undo, restore exact/new, native restore hook, purge (hard delete with `keepFileOnDelete`), `recover()`, manifests |
| `backups` | `services/Backups` | Private storage I/O, probe, write + read-back hash verification |
| `consolidation` | `services/Consolidation` | Duplicate consolidation of live Assets-field relations, saved through Craft |
| `storage` | `services/Storage` | Totals (status partition + overlapping views), breakdowns, snapshots, `EVENT_DEFINE_REPORT` |
| `issues` | `services/Issues` | Unindexed/unresolved/storage-error issues |
| `crawler` | `services/Crawler` | Optional crawl (`httpHandler`/`resolver` injectable for tests) |
| `exports` | `services/Exports` | CSV rows (generator), background exports, ZIP |
| `reports` | `services/Reports` | Emails via Craft's mailer; dedup via audit log entries |
| `schedule` | `services/Schedule` | `schedule/run` work; `isDue()` pure |
| `access` | `services/Access` | Viewable volumes and the SQL condition every list uses (not cached: workers live long) |
| `auditLog` | `services/AuditLog` | Append-only log; secrets/query strings stripped from details |
| `assetsUi` | `services/AssetsUi` | Craft's own asset screens: the Usage column (`assetMonitorUsage`; one query per index page from `elementQueryResult`) and the editor sidebar box. Never writes |
| `assetList` | `services/AssetList` | List filters (`criteria()` strict), queries, pages |
| `sourceFiles` | `services/SourceFiles` | Source file list and fingerprint |
| `navigation` | `services/Navigation` | **The only definition of the control panel's sections and tabs** (label, URL, permission), the nav, the current tab and the redirects from earlier page addresses. Controllers and templates never list tabs themselves |
| `pageData` | `services/PageData` | **The only place page data is gathered** (overview totals, tab counts, duplicates, issues, unused, recycle bin, protection rules), so a number is computed one way wherever it shows |

Pure helpers (`src/helpers`, unit-tested without Craft): `Classifier`, `Eligibility`,
`ScanFreshness`, `Retention`, `ProtectionMatcher`, `Duplicates`, `UrlNormalizer`,
`ReferenceExtractor`, `AssetQueryParser`, `AssetPathResolver`, `PathGuard`, `UrlGuard`, `CsvCell`,
`SitemapParser`, `Size`, `Charts`.

### Scan pipeline (`jobs/ScanJob`)

`INVENTORY → FILES (full/volume, setting) → HASHES (setting) → DETECTORS (each enabled detector in
turn) → CLASSIFY → FINISH`; the crawl is `CRAWL → CLASSIFY (stale only) → FINISH`. Cursor and phase
are saved after every batch; a failing batch is retried up to `retryLimit`, then: a detector is
marked failed and skipped (assets → uncertain), FILES/HASHES are skipped with a warning, anything
else fails the scan. Pruning: evidence per detector after its pass (`dateUpdated < scan start`,
scoped); asset rows not read by a full/volume scan; unresolved references only after a complete
whole-library scan.

Incremental = assets changed since the last full/incremental scan start (inclusive, to the second)
+ stale + never-classified, run as an asset-scoped scan (narrow content query for ≤ 100 assets).

### Change tracking

`EVENT_AFTER_SAVE/DELETE/RESTORE_ELEMENT` and `EVENT_AFTER_REPLACE_ASSET` collect IDs during the
request; `Application::EVENT_AFTER_REQUEST` (or every 500 IDs in long processes) calls
`rememberChanges()` (rows in `assetmonitor_changes`, affected assets marked stale) and queues one
`ProcessChangesJob` (cache key dedupe, 30 s delay). Processing forgets the elements' evidence,
detects again for them, refreshes changed assets, reclassifies (keeping `dateScanned`), and only
then deletes the change rows.

## Control panel

Five sections, each feature in exactly one place (don't add a second page or tab for something
that already has one; link to it instead):

| Section | Controller → template | Tabs (query parameter) |
|---|---|---|
| Overview `asset-monitor` | `OverviewController` → `overview/_index` | — (scan controls, cards linking to lists, charts, storage details) |
| Assets `asset-monitor/assets` | `AssetsController` → `assets/_index` (+ `_duplicates`, `_issues`) | `view`: all, used, review, uncertain, not-scanned, duplicates, issues (`issue`: missing…references), protected |
| Cleanup `asset-monitor/cleanup` | `CleanupController` → `cleanup/_index` (+ `_unused`, `_bin`) | `tab`: unused (the only place a cleanup starts), bin |
| History `asset-monitor/history` | `HistoryController` → `history/_index` | `tab`: scans, operations, log, reports (every CSV is created here; `ExportType::permission()` decides who may) |
| Settings `asset-monitor/settings` | `SettingsController` → `settings/_index` / `_protection` | `tab`: scanning, cleanup, notifications, protection, advanced |

Detail pages: `assets/<id>`, `assets/duplicates/<hash>`, `cleanup/<operationId>` (dry run),
`cleanup/bin/<id>`, `history/scans/<id>`, `history/operations/<id>`. Old addresses
(`unused`, `usage`, `duplicates`, `storage`, `issues`, `protected`, `recycle-bin`, `reports`)
301-redirect through `OverviewController::actionLegacy` using `Navigation::legacyRedirects()`.
History and Settings, which open with any of several permissions, declare none on `index`:
`Navigation::currentTab()` picks a tab the person may open, or the action refuses (403). Don't pass a template variable named `view` (it hides
Craft's view object); the Assets tab is `assetView`.

## Data model

| Table | Notes |
|---|---|
| `assetmonitor_assets` | PK `assetId` (FK elements cascade). Usage status + reason code/params, counts, file status, hash + its size/date, flags, `detectorsComplete`, `stale`, scan snapshot dates, `scanId`, `dateScanned` (detection), `fileCheckedAt` (inventory) |
| `assetmonitor_usages` | Evidence; unique `usageKey`; cascades from elements |
| `assetmonitor_scans` | `cursor`, `scope` are mediumText JSON; `detectors`, `dynamicReferences`, `warnings` (first 200), `sourceFingerprint` |
| `assetmonitor_protections` | Folder rules store the folder path in `pattern` (subfolders match) |
| `assetmonitor_issues` | Unique `issueKey` (type + volume + path) |
| `assetmonitor_snapshots` | One per day |
| `assetmonitor_recycle_bin` | No FKs. `assetId` 0 = unindexed file. Statuses pending/quarantined/restoring/restored/purged/failed |
| `assetmonitor_operations` | No FKs. `token` is sha1 of an HMAC; `items` mediumText JSON |
| `assetmonitor_audit_log` | No FKs; user name kept |
| `assetmonitor_exports`, `assetmonitor_crawl_urls`, `assetmonitor_changes` | |

Dates in these tables are UTC database strings; templates convert them with `amDate()`.

## Craft-specific conventions

- `Db::batchInsert()` has no audit-column argument in Craft 5 (audit columns are added
  automatically). `Db::upsert()` refreshes `dateUpdated`, which evidence pruning relies on.
- `Query::pairs()` uses the first selected column as the key.
- `Asset::getThumbUrl()` doesn't exist: use `craft.app.assets.getThumbUrl(asset, w, h)`; SVGs are
  never previewed.
- Templates: `{% import %}` must be inside each block (blocks are rendered alone by Craft's layout
  and the tests); the session isn't available in tests (`craft.app.has('session')`).
- Twig can't store arrow functions in variables; only pass them to filters.
- Every `Craft::t('asset-monitor', …)`, `|t('asset-monitor')`, `Translation::prep` and JS `t('…')`
  string needs an entry in `src/translations/en/asset-monitor.php` (`PluginTest` checks). The
  file is generated: see the generator described in docs/testing.md.

## Commands

From `plugins/Asset-Monitor` (host PHP for unit tests, static analysis and CS):

```bash
composer install
composer test
composer phpstan
composer check-cs   # composer fix-cs
composer validate "$PWD/composer.json"
composer audit
```

Integration + security tests need the host database, so run them in DDEV:

```bash
ddev exec -d /var/www/html/plugins/Asset-Monitor php vendor/bin/phpunit -c phpunit.integration.xml.dist
ddev exec -d /var/www/html/plugins/Asset-Monitor php tests/benchmark/benchmark.php 100 1000 10000
```

Host project: `ddev craft plugin/install asset-monitor`; after changing `composer.json` run
`ddev composer update tahadudhiya53/craft-asset-monitor`.

## Testing notes

- `AssetMonitorFixture`: two local volumes with URLs `/am-test-a`, `/am-test-b`, a private backup
  filesystem, entries/Matrix/plain text/global set, a template directory under
  `storage/runtime`; all inside a rolled-back transaction, a savepoint per test, project config
  never written. Files aren't rolled back: `tearDown()` empties the volume and backup directories.
  Settings limit scans to the test volumes. Jobs are caught and run by `runJobs()`; the host's
  queue is never run.
- `scan()` rebuilds every service first (they cache volumes, fields, rules and resolvers).
- `ageAsset()` backdates an asset (fixture assets are new, so younger than the minimum age).
- Pages are tested by rendering their `content` block (`html()`).
- Never test destructive operations against real assets: the fixture's volumes only.

## Constraints for future work

- Don't add a setting that loosens a safety rule; don't classify on partial information.
- Don't store content, credentials, signed URLs or absolute server paths in evidence, logs or exports.
- Don't render uploaded SVG/HTML in the control panel; downloads stay attachments.
- Don't claim GraphQL/MCP support, provider compatibility or benchmarks that weren't verified.
- The user controls Git (`github.com/tahadudhiya53/Asset-Monitor`, branch per change, merged by
  pull request): don't commit or push unless asked.

## Releasing

See [docs/release-checklist.md](docs/release-checklist.md): move `## Unreleased` to the version,
keep `composer.json` and `PluginTest` in step, tag the exact version (no `v`).
