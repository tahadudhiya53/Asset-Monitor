# Plugin Store listing (draft)

Requirements checked against Craft's documentation on 2026-12-10:
https://craftcms.com/docs/5.x/extend/plugin-store.html, …/plugin-guide.html, …/changelogs-and-updates.html.
Listing fields (description, screenshots, categories) are edited in Craft Console; their rules
aren't documented there, so check the Console form when submitting.

## Name

Asset Monitor

## Short description

Find unused, duplicate, oversized, missing and unindexed assets, see where storage goes, and clean up safely with a recoverable recycle bin.

## Long description

Asset Monitor helps you understand, manage, protect and optimise your Craft CMS assets.

It finds where every asset is used — relation fields at any depth, rich text and other field
content, user photos, templates and source files, and optionally your website's pages — and
classifies each one: used, potentially unused, used only by drafts or revisions, or uncertain, with
the reason. It never calls an asset unused when a check failed or a file couldn't be read.

See exactly where storage goes, by volume, type, extension and folder, with growth over time. Find
exact duplicates across volumes and names, oversized files, files missing from storage, and files
in storage that Craft doesn't know about.

When you clean up, nothing is deleted outright: every removal starts with a dry run listing what is
eligible and why anything isn't, needs your confirmation, rechecks every rule for each asset at the
last moment, and moves the asset to a recycle bin only after a verified backup. Restore brings back
the same asset with its relations, through Craft's own trash.

Protect assets used by emails, apps or other websites with rules by asset, volume, folder, name,
path or extension. Granular permissions follow Craft's own asset permissions. Everything runs in
Craft's queue, from the control panel or the command line, with scheduled scans, CSV and ZIP
exports, email summaries and a full audit log.

Free and open source (MIT). No external services, no API keys, no telemetry.

## Main features

- Usage detection: relations, nested entries, globals, users, rich text, reference tags, asset URLs, templates, optional website crawl
- Classification with reasons: used / potentially unused / draft only / revision only / uncertain
- Storage analytics, growth history, largest files
- Exact duplicate detection (SHA-256) and optional consolidation
- Missing, unindexed, oversized, empty and unexpected files
- Protection rules with reasons and expiry
- Safe cleanup: dry run, confirmation, live recheck, verified backups
- Recycle bin with exact restore and retention
- Scheduled and incremental scans, console commands
- CSV/ZIP exports, email reports, audit log
- Granular permissions respecting Craft's volume permissions

## Suggested categories

Asset Management · Utilities · Security (if offered: Analytics/Reporting)

## Suggested keywords

assets, unused assets, duplicates, storage, cleanup, file manager, audit, disk space, media, recycle bin

## Compatibility

Craft CMS 5.9+ · PHP 8.2+ · MySQL 8 (tested) · PostgreSQL (supported through Craft's query
builder; verified in CI only once that job runs) · Local filesystem (tested); remote Craft
filesystems through Craft's API (untested).

## Pricing

Free.

## GraphQL support

No.

## MCP support

No.

## Screenshot recommendations

1. Overview after a full scan (cards and charts), dark and light.
2. Cleanup → Potentially unused with the warning, filters and the bulk bar.
3. The cleanup dry run with eligible and blocked items and their reasons.
4. An asset's page with usage evidence (fields, templates, drafts).
5. Assets → Duplicates: a group with the suggested copy.
6. Overview → Storage details: breakdowns and growth.
7. Cleanup → Recycle bin: an item with restore options.
8. Settings → Protection rules.

Use demo content only: no real client file names or paths.

## Before submitting

See [release-checklist.md](release-checklist.md).
