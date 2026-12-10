# Security

| Area | Protection |
|---|---|
| Authentication / authorisation | Every action is a CP request with a declared Asset Monitor permission (`BaseController::permissions()`; `PluginTest` fails if an action lacks one), plus Craft's own asset permissions in SQL for lists, totals, evidence and exports, `canView`/`canDelete`/`canSave` for single assets. |
| CSRF / methods | State changes are POST-only; Craft validates the CSRF token. |
| Input | Strict parsing: IDs must be positive integers, choices from fixed lists, dates `YYYY-MM-DD`, at most 500 IDs per request; malformed input → 400. Queries use Yii's query builder (bound parameters). |
| Output | Twig auto-escaping; uploaded SVG/HTML never rendered (thumbnails via `<img>`, SVGs not previewed); backups and exports are attachments with `nosniff`. |
| Path traversal | Source scanning resolves `realpath` inside the project, never follows links out, skips secrets (`.env*`, keys, SQL dumps, credentials), dependencies, Git, caches; backup and ZIP paths validated (`PathGuard::isSafeRelativePath`). |
| SSRF | The crawl is off by default; only http(s), only listed hosts, no credentials in URLs, every resolved address checked (private, reserved, link-local and cloud metadata refused), connection pinned to the checked addresses, redirects re-checked, response size and time limited. |
| Files | Backups in private storage with verified hashes; exports private, per-user, expiring. |
| CSV / ZIP | Formula prefixes neutralised; ZIP names sanitised, unique, within file-count and size limits, only assets the user may view. |
| Concurrency | One scan at a time (mutex); per-asset locks for cleanup; atomic dry-run claim; per-item recycle bin locks. |
| Logs | Append-only audit log without passwords, tokens, signed URLs or query strings. |
| Privacy | No telemetry. Nothing leaves the server unless you configure the crawl (your own domains) or email recipients. |

Report vulnerabilities as described in [SECURITY.md](../SECURITY.md).
