# Asset Monitor

Understand, protect and clean up your Craft CMS assets. Asset Monitor finds where every asset is
used, which ones are potentially unused, duplicated, oversized, missing or unindexed, shows where
your storage goes, and lets you reclaim it safely through a recoverable recycle bin.

- **Free and MIT licensed.** No account, API key or external service.
- **Read-only until you decide otherwise.** Installing and scanning change nothing. Nothing is
  ever deleted automatically.
- **Careful about "unused".** An asset is only called *potentially unused* when every check
  completed and found nothing, and it is never removed without a dry run, your confirmation, a
  verified backup and a live recheck.
- **Native control panel.** Craft's own tables, forms, buttons and permissions; no UI framework.

## Contents

- [Requirements](#requirements) · [Installation](#installation) · [Initial setup](#initial-setup) · [Where things are](#where-things-are)
- [Scanning](#scanning) · [How usage is detected](#how-usage-is-detected) · [Classifications](#classifications)
- [Storage analytics](#storage-analytics) · [Duplicates](#duplicates) · [Asset issues](#asset-issues) · [Protected assets](#protected-assets)
- [Safe cleanup](#safe-cleanup) · [Backups](#backups) · [Recycle bin and restoring](#recycle-bin-and-restoring)
- [Remote filesystems](#remote-filesystems) · [Permissions](#permissions) · [Configuration](#configuration)
- [Console commands](#console-commands) · [Scheduled scanning](#scheduled-scanning) · [Reports and exports](#reports-and-exports)
- [Performance](#performance) · [Known limitations](#known-limitations) · [Troubleshooting](#troubleshooting)
- [Security](#security) · [Uninstalling](#uninstalling) · [Development](#development) · [License](#license)

More detail lives in [`docs/`](docs/).

## Requirements

- Craft CMS 5.9 or later, PHP 8.2 or later.
- MySQL 8 or PostgreSQL 13+, as Craft supports. (Tested on MySQL 8.0; PostgreSQL support is
  written to Craft's portable query APIs and covered by CI, see [Known limitations](#known-limitations).)
- Craft's queue running (it runs on control panel requests by default, or use `php craft queue/listen`).
- PHP's `zip` extension for ZIP exports (optional).

## Installation

From the Plugin Store: **Settings → Plugins → Plugin Store**, search for **Asset Monitor** and
install it. Or with Composer:

```bash
composer require tahadudhiya53/craft-asset-monitor
php craft plugin/install asset-monitor
```

Installing creates Asset Monitor's own tables and nothing else: no asset, file or content is
touched, no scan starts, nothing is crawled.

## Initial setup

The Overview shows these steps until the first full scan:

1. **Settings.** Choose the volumes to scan, check the template directories (default
   `@templates`), and decide where backups go (default `storage/asset-monitor/backups`, outside the
   web root).
2. **Protect what's used elsewhere.** Assets used by email campaigns, apps, other websites or API
   consumers can't be detected. Add protection rules for them under **Settings → Protection rules**.
3. **Run a full scan** from the Overview or `php craft asset-monitor/scan/full`.
4. **Review** potentially unused assets under **Cleanup**, and duplicates and issues under **Assets**.

## Where things are

Five sections, each feature in one place:

| Section | What is there |
|---|---|
| **Overview** | Scan buttons and progress, totals that link to their lists, charts, and the storage details (types, folders, largest files, transforms). |
| **Assets** | One list with tabs: *All*, *Used*, *Drafts & revisions*, *Uncertain*, *Not scanned*, *Duplicates* (groups and consolidation), *Issues* (missing, unreachable, oversized, empty, unexpected, unindexed files, broken references), *Protected*. Each asset's page shows where it is used. |
| **Cleanup** | *Potentially unused*, the only place a cleanup starts, and the *Recycle bin*, where everything removed can be restored. |
| **History** | Scans, cleanups and restores, the audit log, and *Reports & exports* (every CSV). |
| **Settings** | *Scanning*, *Cleanup & backups*, *Notifications*, *Protection rules*, *Advanced*. |

Tabs and sections a person has no permission for aren't shown. Addresses of earlier versions'
pages (such as `asset-monitor/unused`) redirect to their new place.

## Scanning

| Scan | What it reads |
|---|---|
| **Full** | Every asset in the scanned volumes, every usage check, storage listing (unindexed files), duplicate hashing. Takes a storage snapshot. |
| **Incremental** | Assets changed since the last completed scan, plus assets marked stale by content changes. Becomes a full scan the first time, or when more than 20,000 assets changed. |
| **Volume** | Every asset in chosen volumes. |
| **Selected assets** | Chosen assets: the **Rescan** button on lists and asset pages. |
| **Website crawl** | Optional, off by default: pages of approved domains. |

Scans run in Craft's queue, one bounded batch per job, with their state (phase, cursor, each
check's outcome) saved in the database, so a scan of any size continues across jobs and survives a
retry. Only one scan runs at a time; a scan with no progress for 30 minutes (and nothing in the
queue) or 6 hours is stopped. Cancelling marks the assets it had started on for rescanning.

Between scans, Craft's own events keep results current: saving, deleting or restoring content or
assets, and replacing files, are recorded when the request ends and read again in a background
job, so editing many entries makes one job, not many.

## How usage is detected

Usage is never read from Craft's relations table alone. Independent **detectors** each record
evidence:

| Detector | Finds | Confidence |
|---|---|---|
| Relation fields | Every relational field: entries, Matrix and other nested entries at any depth, categories, global sets, users, other assets, other plugins' elements. | High |
| Field content | Reference tags (`{asset:12:url}`) and asset URLs in rich text (CKEditor, Redactor…), Markdown, plain text, Link and table fields — `src`, `href`, `srcset`, `poster`, CSS `url()`, quoted paths — including transform URLs, encoded URLs, query strings. | High (tags), medium (URLs) |
| User photos | `users.photoId`. | High |
| Templates and source files | Twig, HTML, CSS/SCSS, JS/TS, JSON, PHP… under the configured directories: reference tags, asset URLs, literal asset queries (`craft.assets().filename('logo.svg')`, `Asset::find()->id(4)`). Read as text, never run. | High / medium |
| | File names mentioned anywhere else, wildcard queries. | Low |
| | Queries depending on runtime values (`craft.assets().volume('x').filename(var)`). | Makes the volume's assets uncertain |
| Website crawl (optional) | Asset URLs in the HTML and linked stylesheets of your pages. | Medium |

Every reference is classified by the state of the content holding it — **current** (live,
disabled or unpublished), **draft**, **revision** or **trashed** — following nested elements up to
their owners. Evidence records the element, field, site, template file and line, page URL, method
and confidence, never the content itself. Other plugins can add detectors: see
[docs/extending.md](docs/extending.md).

## Classifications

Each asset has exactly one usage status, with its reason shown everywhere:

| Status | Meaning |
|---|---|
| **Used** | A high- or medium-confidence reference from current content, a template, the website or another detector. |
| **Potentially unused** | Every required check completed and found nothing. Never "unused": use outside Craft can't be ruled out. |
| **Draft only** / **Revision only** | Referenced only by drafts / earlier revisions. Never eligible for cleanup. |
| **Uncertain** | A check failed or is turned off, the file couldn't be read (permission, network, storage error), only trashed content or a low-confidence hit references it, or a dynamic template query could return it. Never eligible for cleanup. |
| **Not scanned** | No completed scan has looked at it yet. |

### In Craft's Assets screens

Craft's own **Assets** index gets a **Usage** column — *Used 3 times*, *Potentially unused*,
*Draft only*, *Uncertain*, *Not scanned* (with the reason on hover, linking to the asset's page in
Asset Monitor) — and the asset editor's sidebar a **Usage** box. Both show the last scan's results
to people with the **View assets** permission. The column is on by default for new views; if your
Assets index uses custom columns, add it under **View → Table columns**.

Health flags are separate and can combine: *protected, duplicate, oversized, missing file, empty,
unexpected extension, recently uploaded, hash failed, needs rescan, file can't be reached*.

## Storage analytics

On the Overview. Totals by usage status (which add up to the total), by volume, type, extension and folder; the
largest files; growth over time from daily snapshots. Duplicates, protected and oversized storage
are overlapping views, shown apart and never added. **Potential savings** counts potentially
unused, unprotected assets. The recycle bin reports *backup storage used*, *original storage
removed* and *net reclaimed* (permanently deleted) separately. Transform storage is measured when
full scans list storage. Hosting costs aren't shown: they depend on your provider's prices.

## Duplicates

Exact duplicates by SHA-256 of the file content, across volumes, folders and file names. Only
files sharing their size with another are hashed, streamed in 1 MB pieces; hashes are kept with
the size and date they describe and recomputed when either changes. Remote ETags are never used.

Each group suggests a copy to keep (protected first, then most used, then oldest).
**Consolidation** (optional, needs its own permission) points Assets-field relations in current
content at the kept copy, saving each element through Craft (validation, field restrictions and
revisions apply, order kept), after a dry run and your confirmation. References it can't change
safely — rich text, templates, the website, user photos — are listed for you to change by hand;
drafts and revisions are never changed. It never deletes: the duplicate then becomes potentially
unused and can be cleaned up normally.

## Asset issues

- **Missing files**: the filesystem says the file isn't there. Permission problems and network or
  storage errors are reported separately and never count as missing. Never deleted automatically.
- **Unindexed files**: files in a volume's storage without an asset (transform folders, hidden,
  temporary and system files left out). Keep them, index them with Craft's Asset Indexes utility,
  or move them to the recycle bin after a dry run.
- **Oversized**: above the size set per type (defaults: images 5 MB, documents 20 MB, videos
  100 MB, audio 25 MB, archives 100 MB, other 50 MB; per-volume overrides in the config file).
  Nothing is compressed or resized.
- **Other**: empty files, unexpected extensions (scripts and the like), unreadable files, failed
  hashes, and unresolved references (reference tags or asset URLs that lead to no asset).

## Protected assets

Protect individual assets, volumes, folders (with subfolders), file name patterns, path patterns
or extensions, with a reason (email, mobile app, another website, API, headless front end,
GraphQL, CDN, integration, shared storage, dynamic reference…) and an optional expiry. Assets
younger than the minimum age are always protected. Rules are enforced on the server immediately
before anything is moved, not only in lists. Other code can protect assets through an event.

## Safe cleanup

1. Select potentially unused assets and choose **Review cleanup**. A **dry run** checks each one
   and lists why any is blocked. Nothing changes.
2. **Confirm.** Only the person who made the dry run can, once, within 30 minutes, with a token
   kept in their session.
3. The work runs in the queue. Each asset is **locked and checked again** — permissions, that it
   still exists, scan results current and complete, not changed since its scan, templates not
   changed, current relations, content, user photos and stored evidence, protection rules,
   minimum age, file reachable, backup location writable — then moved. Each gets a result
   (moved, skipped with reasons, or failed with the error); nothing is skipped silently.

Blocked always: used, protected, uncertain, draft-only, revision-only, not scanned, stale or
too-old results, changed after the scan, unreachable file, no verified backup, no permission,
locked by another operation. None of these can be relaxed by a setting.

## Backups

Before a file is removed it is copied to private backup storage and the copy's SHA-256 compared
with the original's; on any mismatch or error nothing is removed. Backups go to
`storage/asset-monitor/backups` (outside the web root; refused if it isn't) or a Craft filesystem
you choose that has **no public URLs** and belongs to **no volume**. Backups are only reachable
through the permission-checked download, always sent as attachments.

## Recycle bin and restoring

Moving an asset: verified backup → manifest → Craft trashes the asset keeping its file → the
original file is deleted and checked gone. A failure at any step undoes the earlier ones.
Interrupted moves and restores are finished or undone by `asset-monitor/maintenance/recover` (also
run by the schedule).

- **Restore** puts the file back (verified) and restores **the same asset** through Craft, with its
  ID, UID, field values and relations — while Craft still has it in its trash (Craft removes
  trashed elements after its `softDeleteDuration`, 30 days by default; the page shows the date).
- If Craft has removed it, the folder is gone, or another file now has its name, it can be
  **restored as a new asset** (new ID, without its old relations), never over another file.
- Restoring from Craft's own trash puts the file back too.
- Items are kept for the retention period (default 30 days), then can be **permanently deleted**
  by someone with that permission. Automatic purging is off by default.

## Remote filesystems

Everything goes through Craft's filesystem API, so any Craft filesystem works (local, S3 and
compatible, Azure, Google Cloud…). Remote files cost requests: one existence check per asset per
scan, one download per hashed file (only files sharing a size), one listing per folder. Settings
can turn off remote hashing and listing, and space requests out. An error is never read as "file
missing": the asset becomes uncertain. **Only local storage has been tested**; other providers are
expected to work through Craft's API but are unverified.

## Permissions

| Permission | Allows |
|---|---|
| Access Asset Monitor | The section (Craft's own). |
| View the dashboard | Overview. |
| View assets | Assets (*All* to *Not scanned*, *Protected*) and Cleanup. Nested: |
| — View asset usage, View duplicates (— Consolidate duplicates), View asset issues | Usage evidence; the *Duplicates* and *Issues* tabs. |
| — Manage protected assets, Export reports, Move assets to the recycle bin, Restore assets, Download asset backups, Permanently delete assets | Those actions. |
| View storage analytics | Charts and storage details on the Overview. |
| Run scans (— Cancel scans) | Starting and cancelling scans. |
| View history and audit logs | History (*Export reports* adds *Reports & exports*). |
| Manage settings | Settings (*Manage protected assets* opens *Protection rules* on its own). |

Craft's own asset permissions always apply too: lists, totals, usage evidence and exports only
include volumes the user can view (and only their own uploads where they can't view peers'),
moving an asset needs Craft's delete permission for it, and consolidation needs permission to
edit the content changed. Every controller action checks its permission on the server.

## Configuration

Settings live in project config (read-only where `allowAdminChanges` is off). Any setting can be
fixed in `config/asset-monitor.php`, which then shows as locked:

```php
<?php

return [
    'volumes' => ['images', 'documents'],
    'sourcePaths' => ['@templates', 'src/js'],
    'backupFs' => 'privateBackups',
    'minAssetAgeDays' => 60,
    'recycleRetentionDays' => 60,
    'volumeOversizedThresholds' => ['heroes' => ['image' => 10]],
    // Config file only: let the crawl reach a local development domain.
    'crawlAllowPrivateNetwork' => false,
];
```

Every setting is documented in [`src/models/Settings.php`](src/models/Settings.php).

## Console commands

```bash
php craft asset-monitor/scan/full [--wait]
php craft asset-monitor/scan/incremental [--wait]
php craft asset-monitor/scan/volume --volumes=images,docs [--wait]
php craft asset-monitor/scan/asset --ids=12,34 [--wait]
php craft asset-monitor/scan/frontend [--wait]
php craft asset-monitor/scan/status
php craft asset-monitor/scan/cancel
php craft asset-monitor/storage/report
php craft asset-monitor/storage/snapshot
php craft asset-monitor/duplicates/scan
php craft asset-monitor/cleanup/dry-run [--ids=1,2]
php craft asset-monitor/cleanup/run [--ids=1,2] [--confirm] [--reason="…"]
php craft asset-monitor/recycle-bin                     # list
php craft asset-monitor/recycle-bin/restore --ids=1 [--as-new]
php craft asset-monitor/recycle-bin/purge --ids=1|--expired [--confirm]
php craft asset-monitor/reports/generate --type=unused --output=unused.csv
php craft asset-monitor/reports/generate --email
php craft asset-monitor/maintenance/prune-logs
php craft asset-monitor/maintenance/recover
php craft asset-monitor/maintenance/process-changes
php craft asset-monitor/maintenance/write-manifest
php craft asset-monitor/schedule/run
```

Exit codes: 0 done, 1 failed, 64 bad options, 73 output file exists, 75 another scan is running.
`cleanup/run` and `recycle-bin/purge` ask before acting; without a terminal (cron, CI) they do
nothing unless `--confirm` is given. `dry-run` never changes anything. Console cleanup applies
exactly the same checks as the control panel.

## Scheduled scanning

Craft has no scheduler of its own. Add one cron entry (hourly is enough):

```cron
0 * * * * /usr/bin/php /path/to/project/craft asset-monitor/schedule/run
```

Each run: finishes interrupted operations, processes pending content changes, removes expired
exports and old log entries, starts a scheduled scan when **Scheduled scans** is on and one is due
inside the configured hours, purges expired recycle bin items only if automatic purging is on, and
sends the summary email when due. Scans themselves need Craft's queue running
(`php craft queue/listen` as a service, or Craft's default run-on-request).

## Reports and exports

Every CSV is created in one place, **History → Reports & exports**, listing the reports your
permissions allow: full inventory, potentially unused, duplicates, storage analytics, asset usage, missing files,
unindexed files, oversized assets, cleanup history, scan history, audit log. ZIP: selected assets.
CSVs up to 5,000 rows download at once; larger ones and ZIPs are prepared in the queue, kept
privately in `storage/asset-monitor/exports` for 7 days, and downloadable only by whoever asked.
Cells that start like a formula are written as text. Email summaries and notifications use Craft's
mailer and go only to the recipients you set.

## Performance

Measured on the DDEV development site (Craft 5.11, PHP 8.4, MySQL 8, local filesystem, Apple
silicon; full scan with every check, run job by job; creating the assets not included). Numbers
are from one run each and will differ on other hardware and storage:

| Assets | Scan time | Jobs | Peak memory | Queries |
|---|---|---|---|---|
| 100 | 0.17 s | 17 | +4.5 MB | 630 |
| 1,000 | 0.63 s | 61 | +6.9 MB | 4,536 |
| 10,000 | 9.61 s | 512 | +12.4 MB | 43,935 |
| 100,000 | not measured | | | |

Queries grow linearly (about 4–5 per asset, mostly one write per asset row), with no per-reference
explosion. 100,000 assets were not measured: creating them through Craft alone would take hours
here. Re-run with `ddev exec -d /var/www/html/plugins/Asset-Monitor php tests/benchmark/benchmark.php 100 1000 10000`.

Design: assets, relations, content and files are read in ID order a batch at a time (configurable);
nothing loads the whole library; per-batch lookups replace per-asset queries; scans of 100,000+
assets are expected to work within your queue's limits but have not been measured. For large
libraries: run Craft's queue as a service, raise batch sizes moderately, turn off remote hashing or
listing if storage requests are costly, and use incremental scans between full ones.

## Known limitations

- "Potentially unused" can't account for use outside Craft (emails, apps, other sites, API and
  GraphQL consumers, hard-coded links elsewhere). Protect such assets.
- The crawl doesn't run JavaScript or log in; it only sees public HTML and stylesheets.
- Templates are read as text: a query whose values are computed at render time can't be resolved;
  such queries make the volume's assets uncertain (setting `dynamicReferencesUncertain`).
- Exact restore depends on Craft still having the trashed asset (`softDeleteDuration`).
- A plugin that forces Craft to delete permanently instead of trashing makes exact restore
  impossible; the recycle bin notes it and restoring as a new asset remains.
- Only local storage, MySQL 8 and Craft 5.11 on PHP 8.4 were tested here. PostgreSQL and remote
  filesystems are supported through Craft's APIs but unverified.
- No GraphQL or MCP support.

## Troubleshooting

See [docs/troubleshooting.md](docs/troubleshooting.md). Common ones: scans waiting forever (the
queue isn't running), everything "uncertain" (a check is turned off or failed — open the scan in
History), cleanup always blocked (results older than 24 hours: rescan the selection first; assets
younger than the minimum age).

## Security

Every action checks permissions on the server; changes are POST-only with CSRF protection;
filters are parsed strictly; output is escaped by Twig; source scanning can't leave the project or
read secrets; the crawl is SSRF-guarded; backups and exports are private; CSVs are formula-safe;
ZIP names are sanitised and limited; SVG and HTML assets are never rendered in the control panel
(thumbnails use `<img>`; backups download as attachments). Report vulnerabilities as described in
[SECURITY.md](SECURITY.md). No telemetry; nothing is sent anywhere unless you configure the crawl
or email recipients.

## Uninstalling

Uninstalling removes Asset Monitor's tables. It never deletes your assets or **backup files**:
before the tables are dropped, every recycle bin manifest is written as JSON next to the backups
(`manifests/manifest-<date>-uninstall.json`), naming each backup and where it came from. Restore
anything you need **before** uninstalling; afterwards, copy files back by hand using the manifest,
then restore the asset from Craft's trash if it is still there. Backups in
`storage/asset-monitor/backups` (or your backup filesystem) and exports in
`storage/asset-monitor/exports` remain until you delete them.

## Development

```bash
composer install
composer test           # unit tests
composer phpstan        # level 5
composer check-cs       # Craft's coding standard
ddev exec -d /var/www/html/plugins/Asset-Monitor php vendor/bin/phpunit -c phpunit.integration.xml.dist
```

See [CONTRIBUTING.md](CONTRIBUTING.md) and [docs/testing.md](docs/testing.md).

## License

MIT. Developed by Taha Dudhiya.
