# Scheduled scans

Craft doesn't schedule anything itself. Run `asset-monitor/schedule/run` from cron; hourly is enough:

```cron
0 * * * * /usr/bin/php /var/www/project/craft asset-monitor/schedule/run >> /var/log/asset-monitor.log 2>&1
```

With DDEV (development): `ddev exec php craft asset-monitor/schedule/run`. On platforms with a
scheduler (Forge, Ploi, Servd, Laravel Cloud…), add the same command there.

Each run:

1. Finishes or undoes interrupted recycle bin operations; fails operations stuck running > 2 h.
2. Processes pending content changes.
3. Removes expired exports and audit log entries past `logRetentionDays`.
4. If **Scheduled scans** (`autoScan`) is on and the hour is within `scanWindowStart`–`scanWindowEnd`
   (site timezone; may span midnight) and no scheduled scan started within the interval (daily
   20 h, weekly 6.5 days, monthly 27 days): queues a `scheduledScanType` scan.
5. If `autoPurge` is on: permanently deletes recycle bin items past retention.
6. Sends the summary email when due by `reportFrequency`.

Scans run in Craft's queue: keep a worker running (`php craft queue/listen`, or a service such as
supervisord/systemd), or rely on Craft running the queue on control panel requests (slow sites
may wait). Check progress with `php craft asset-monitor/scan/status`.
