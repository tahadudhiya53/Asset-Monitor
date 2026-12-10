# Usage detection internals

## Evidence

Every reference is a row in `assetmonitor_usages`, keyed by a hash of asset, detector, method,
source element, site, field and location, so a rescan updates instead of duplicating. Its
`dateUpdated` is when it was last found; after a detector completes a pass, its rows not refreshed
since the scan began are deleted (scoped to the scan's volumes or assets), and the assets involved
are marked stale so they are classified again.

Evidence never stores content. It keeps: source type, detector, method, confidence, content state,
source element and its top-level owner, site, field ID/handle/name, a location (template path
relative to the project with a line, or a page URL) and a short context (such as
`craft.assets().filename()`).

## Content state

`ElementStates::resolve()` reads `elements` (draft, revision, trashed) and `elements_owners` in a
fixed number of queries per batch. A nested element takes the best state reachable through its
owners (current > draft > revision > trash), up to 10 levels; an element with no row left (hard
deleted meanwhile) counts as trashed.

## Detectors

| Handle | Source | Notes |
|---|---|---|
| `relations` | `relations` | Targets in scope only; every relational field type, any element type. |
| `content` | `elements_sites.content` | JSON is decoded per field (layout element UID → field). Rows are pre-filtered with `LIKE` on `{asset:` and each volume's base path (and its JSON-escaped form). A scope of ≤ 100 assets narrows the filter to those assets' IDs and file names. Unresolvable tags/URLs become *unresolved reference* issues. |
| `user-photos` | `users.photoId` | |
| `templates` | Files under `sourcePaths` | `PathGuard` (realpath inside the project, excluded directories and secret files), size limit, at most 50,000 files (more fails the detector). Reference tags and URLs (medium), literal queries (high; medium for a file name without a volume), file names and wildcards (low), dynamic queries (volume → uncertain). Records a fingerprint of names, sizes and dates. |
| `frontend` | The crawl | Recorded by `Crawler`, not run during asset scans; pruned only after a crawl that fetched something. |

## URL resolution

`AssetPathResolver` maps a normalised URL to a volume by the longest matching base URL (absolute,
and its root-relative form), then to `folderPath + filename`. A leading `_name/` folder before the
file name is a transform: it resolves to the original, and since a transform may change the
format, by name without extension (low confidence when several match). `UrlNormalizer` decodes
percent-encoding repeatedly (never into `/` or NUL), resolves `.`/`..`, drops query strings and
fragments, and lower-cases scheme and host.

## Asset queries in templates

`AssetQueryParser` finds `craft.assets(...)`, `craft.assets.…` and `Asset::find()` chains and
reads method arguments that are literals (strings, integers, lists, criteria objects). Identifying
methods (`id`, `uid`, `filename`) with literal values name assets; anything else (a variable, an
expression, `#{}` interpolation, a criteria variable) makes the query dynamic, limited to the
literal volumes if any (`*` otherwise). `relatedTo()` queries follow relations, which the
relations detector already reads, so they're not dynamic.

## The live recheck

`Detection::currentUses()` asks every detector for current uses of one asset — relations rows
(any state), content `LIKE` matches on its reference tags and URL paths, user photos, stored
template evidence — plus stored evidence of detectors not registered (the crawl). Any use, or a
detector that errors, blocks cleanup.
