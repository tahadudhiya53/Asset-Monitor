# Troubleshooting

| Symptom | Cause and fix |
|---|---|
| A scan stays *queued* | Craft's queue isn't running. Run `php craft queue/run`, or `queue/listen` as a service. |
| A scan was stopped "because it stopped responding" | No progress for 30 minutes with an empty queue, or 6 hours in any case. Check Craft's queue log for the failing job; lower batch sizes or raise `jobTimeout`. |
| Every asset is *uncertain* | A required check is turned off (Settings → Usage detection) or failed (open the scan in History & Reports). |
| Assets in one volume are *uncertain* | A template queries that volume with runtime values; the scan page lists the template and line. Make the query literal, protect the assets, or turn off `dynamicReferencesUncertain` if you're sure. |
| An asset is *uncertain* with "possible reference" | A low-confidence hit, usually its file name in a template or script. Check the evidence on its page. |
| Cleanup is always blocked | Read the reasons in the dry run. Common: results older than 24 h (select the assets, **Rescan**, then try again), assets younger than the minimum age, templates changed since the scan (run a scan). |
| "Backups can't be written" | Craft's `storage` folder isn't writable, is inside the web root, or the chosen backup filesystem has public URLs or belongs to a volume. |
| Restore offers only "as a new asset" | Craft removed the trashed asset (`softDeleteDuration`), its folder was deleted, or the name is taken. |
| Template scan fails with "more source files than can be read" | Narrow `sourcePaths` or add `excludedSourcePaths`. |
| The crawl fetches nothing | Domains must be listed exactly (no subdomains implied); hosts resolving to private addresses (local dev) need `crawlAllowPrivateNetwork` in `config/asset-monitor.php`. |
| No emails | Add recipients, and check Craft's email settings (**Settings → Email**, test there). |
| Remote storage scans are slow or costly | Turn off remote hashing/listing, add `remoteRequestDelay`, scan volumes separately. |

Logs: Craft's `storage/logs` (category `Tahadudhiya\AssetMonitor\*`) and History & Reports → Audit log.
