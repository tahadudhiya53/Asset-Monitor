# Filesystem compatibility

Asset Monitor only uses Craft's filesystem API (`fileExists`, `getFileList`, `getFileStream`,
`writeFileFromStream`, `deleteFile`, `getFileSize`) through each volume, so it works with any Craft
filesystem, applying the volume's subpath.

| Operation | Local | Remote (S3, Azure, Google Cloud…) |
|---|---|---|
| Existence check | `file_exists` + `is_readable` (distinguishes permission problems) | One request per asset per scan; errors sorted into permission / temporary / storage error, retried once |
| Listing (unindexed files) | Directory reads | One list request per folder; can be turned off (`listRemoteFilesystems`) |
| Hashing | Streamed read | One streamed download per file that shares its size with another; can be turned off (`hashRemoteFiles`); limited by `maxHashFileSizeMb` |
| Backup / restore | Streamed copy | Streamed copy |
| Request spacing | — | `remoteRequestDelay` (ms) |

A filesystem error never marks a file missing: the asset becomes *uncertain* and can't be cleaned
up. Signed URLs and credentials never appear in messages, logs or exports (query strings and user
info are stripped).

**Tested:** Craft's Local filesystem. **Not tested:** any remote provider — expected to work through
Craft's API, unverified. Remote hashing and listing cost requests and bandwidth; on large remote
volumes, consider turning them off or scanning volumes separately.
