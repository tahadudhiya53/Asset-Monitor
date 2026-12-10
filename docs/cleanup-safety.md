# Cleanup safety

## Rules

`helpers/Eligibility::blockers()` lists every reason an asset may not be moved; an asset is
eligible only when the list is empty. The facts come from `Cleanup::check()`:

| Code | Blocks when |
|---|---|
| `cleanup-disabled` | Cleanup is off in the settings. |
| `no-permission` | Craft's `Elements::canDelete()` says no. |
| `not-found` | The asset no longer exists. |
| `in-recycle-bin` | It is already (being) moved or restored. |
| `locked` | Another operation holds its lock. |
| `not-scanned` / `not-unused` | Its stored status isn't *potentially unused*. |
| `detectors-incomplete` | Its scan didn't complete every required check. |
| `stale` | Content referencing it changed since its scan. |
| `scan-too-old` | Its scan is older than `maxScanAgeHours`. |
| `changed` | Craft's `dateUpdated`/`dateModified` moved since the scan's snapshot. |
| `sources-changed` | The template fingerprint differs from its scan's. |
| `used-now` | The live recheck found any use (any content state). |
| `protected` | A rule or `EVENT_CHECK_PROTECTION` protects it. |
| `too-recent` | Younger than `minAssetAgeDays`. |
| `file-inaccessible` | Its file can't be reached (so can't be backed up). |
| `backup-unavailable` | The backup location isn't private, writable or roomy enough. |

## Sequence

1. **Dry run** (`Cleanup::preview()`): checks each asset (live), records every item's result and
   reasons in an operation with status *preview*, expiring after 30 minutes. Earlier previews of the
   same person expire. A token (HMAC of the operation and its items with a random secret and the
   app's security key) is returned once and kept only in the person's session; only its hash is stored.
2. **Confirm** (`Operations::claim()`): the maker (or an admin), the right token, in time, and an
   atomic `UPDATE … WHERE status = 'preview'` — a second confirmation finds nothing to claim.
3. **Run** (`Cleanup::run()`, in `CleanupJob`; directly from the console): items not eligible in the
   dry run are skipped; each eligible one is locked (`assetmonitor:asset:<id>`), checked again
   live, then moved by `RecycleBin::quarantine()`. Every item ends *success*, *skipped* (with
   reasons) or *failed* (with the error), each with an audit log entry; the operation ends
   *completed*, *partial* or *failed*.

## Moving one asset

`RecycleBin::quarantine()`: hash the original → copy to backup and verify the copy's hash →
manifest (*pending*) → `Elements::deleteElement()` with `keepFileOnDelete` → delete the file through
the volume and confirm it's gone → *quarantined*. If trashing fails, the backup is removed and the
manifest marked *failed*. If deleting the file fails, the asset is restored and the backup removed;
if even restoring fails, the backup is kept and the item stays in the recycle bin. Database and
filesystem work can't share a transaction: `recover()` resolves anything left *pending* or
*restoring* for an hour.

## What can't be configured away

The backup and its verification, draft/revision/trash/uncertain blocking, the live recheck, the
lock, the dry run and confirmation. Settings only adjust limits within safe ranges.
