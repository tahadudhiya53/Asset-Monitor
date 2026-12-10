# Architecture

Asset Monitor is a standard Craft 5 plugin: a thin plugin class registering components, routes,
permissions and event handlers; services holding all logic, each the only writer of its own table;
lightweight controllers; queue jobs for anything long; Twig templates on Craft's control panel
layout; one `Install` migration.

```
Control panel / console ──► Controller (permission, CSRF, strict input)
                                  │
                                  ▼
                              Services ──► Craft element & filesystem APIs (writes)
                                  │    └─► read-only queries of Craft's tables
                                  ▼
                       Asset Monitor tables (assetmonitor_*)
                                  ▲
Craft events ──► change rows ──► ProcessChangesJob     ScanJob (one batch per job)
```

## Main flows

- **Scan**: `Scans::start()` writes a scan row and queues `ScanJob`. Each job reads the phase and
  cursor from the row, does one batch (inventory → storage listing → hashing → detectors →
  classification → finish), saves the cursor and queues the next job.
- **Detection**: each detector (`detectors/`) walks its source a batch at a time and records
  `Evidence` through `Usages`; after a completed pass, its evidence not seen again is pruned.
- **Classification**: `Classification` feeds each asset's evidence, file status, the scan's
  detector outcomes and dynamic references to the pure `Classifier`.
- **Cleanup**: `Cleanup::preview()` → `Operations` dry run → `Cleanup::confirm()` (token claim) →
  `CleanupJob` → `Cleanup::run()` (lock, live recheck, `RecycleBin::quarantine()`).
- **Changes**: Craft's save/delete/restore/replace events → `Detection::rememberChanges()` at the
  end of the request → `ProcessChangesJob` → `Detection::processChanges()`.

The full component table, data model and conventions are in [CLAUDE.md](../CLAUDE.md).
