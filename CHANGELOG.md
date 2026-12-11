# Release Notes for Asset Monitor

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/).

## Unreleased

### Added
- Scans of every asset in every scanned volume (full, incremental, volume, selected assets), in Craft's queue, a batch per job, with their state in the database so they resume after a retry; one scan at a time, cancelling, stale-scan detection, scan history and notifications.
- Usage detection by independent detectors: relation fields (entries, nested entries, categories, global sets, users, other assets), field content (reference tags and asset URLs in rich text, Markdown, plain text, Link and table fields), user photos, and templates and source files (URLs, literal asset queries, file names), with an optional website crawl. Content state (current, draft, revision, trashed) is resolved through nested owners.
- A **Usage** column on Craft's Assets index ("Used 3 times", "Potentially unused"…) and a usage box in the asset editor's sidebar.
- Usage evidence for every reference: element, field, site, template file and line, page, method and confidence, with links to edit the content.
- Classification: used, potentially unused, draft only, revision only, uncertain, not scanned, with the reason; health flags kept separately.
- Five control panel sections, each feature in one place: **Overview** (scans, totals, charts, storage details), **Assets** (one list with tabs for usage status, duplicates, issues and protected assets), **Cleanup** (potentially unused assets and the recycle bin), **History** (scans, operations, audit log, every report and export) and **Settings** (scanning, cleanup & backups, notifications, protection rules, advanced). Tabs follow permissions.
- Exact duplicate detection with streamed SHA-256, only for files sharing a size, and an optional consolidation of Assets-field relations after a dry run.
- Storage analytics by status, volume, type, extension and folder, largest files, daily snapshots and growth, potential savings and reclaimed storage reported separately.
- Missing, unreadable, empty, oversized (per type and per volume), unexpected-extension and unindexed files, unresolved references.
- Protection rules for assets, volumes, folders, file name and path patterns, and extensions, with reasons and expiry, plus an event for other code.
- Safe cleanup: dry runs, one-time confirmation tokens, a live recheck of every rule under a lock before each asset moves, and a result for every item.
- Recycle bin with verified backups (private storage or a private filesystem), exact restore through Craft's trash (same ID, UID and relations), restore as a new asset, restore from Craft's own trash, permanent deletion, retention, recovery of interrupted operations, and manifests written before uninstalling.
- CSV reports (formula-safe), ZIP exports of selected assets, background exports with expiry, email notifications and summary reports through Craft's mailer.
- Console commands for scans, storage, duplicates, cleanup, the recycle bin, reports, maintenance and the schedule.
- Granular permissions on top of Craft's own asset permissions, and events to add detectors, protection rules and storage report rows, and to respond to scans and cleanups.
