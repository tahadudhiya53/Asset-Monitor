# Backups and restoration

## Where backups go

- Default: `storage/asset-monitor/backups/<year>/<month>/<asset uid>-<hash>/<filename>`. Craft's
  storage folder is outside the web root; if it isn't on your server, backups are refused.
- Or a Craft filesystem (`backupFs`): it must not have public URLs and no volume may use it.
  Remote filesystems work through Craft's API.

Every backup is read back and its SHA-256 compared with the original's before the original is
removed. Backups are served only by the **Download backup** action (permission and volume checked,
always `application/octet-stream` as an attachment, `nosniff`, a sandboxing CSP).

## Manifest

Each recycle bin row records the asset ID and UID, file name, title, volume (ID, handle, name),
folder and path, kind, size, SHA-256, metadata (alt text and titles per site, MIME type,
dimensions, focal point, uploader, dates), serialized field values per site, the backup location
and path, who moved it, when, why, the retention date, and later the restore or purge.

## Restoring

| Situation | Exact restore (same ID, UID, field values, relations) | As a new asset |
|---|---|---|
| Craft still has the trashed asset, folder exists, path free (or holds the identical file) | Yes | Yes |
| Craft removed the trashed asset (`softDeleteDuration` passed, or another plugin forced a hard delete) | No | Yes — new ID, no relations |
| The folder was deleted | No | Yes (folder recreated) |
| Another asset or a different file has the name | No | Yes, under a free name (never overwriting) |
| The volume was deleted | No | No — download the backup |

An exact restore writes the file back, verifies its hash, then `Elements::restoreElement()`; a
failure removes the written file again. A restore as a new asset creates an asset from the backup
with its title, alt text and field values (field values that no longer validate are dropped rather
than blocking the restore). Restoring an asset from Craft's own trash also puts its file back.

## Retention and permanent deletion

Items expire after `recycleRetentionDays` (default 30). Permanent deletion is a separate
permission; it hard-deletes the trashed element (with `keepFileOnDelete`, so a new file at the old
path is never touched) and deletes the backup. Automatic purging (`autoPurge`) is off by default.

## Uninstalling and manual recovery

Before uninstalling drops the tables, `writeManifestFile('uninstall')` writes every unpurged
manifest to `manifests/manifest-<date>-uninstall.json` in each backup location (also available as
`php craft asset-monitor/maintenance/write-manifest`). To recover by hand: copy the file at
`backupPath` back to `path` in the volume, then restore the asset from Craft's trash if it's still
listed there, or re-index the folder.
