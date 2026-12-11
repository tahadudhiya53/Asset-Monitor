# Manual testing guide

A separate DDEV project, `asset-monitor-test`, exists only for testing Asset Monitor by hand. It
runs the plugin straight from `plugins-dev-site/plugins/Asset-Monitor` (mounted, not copied), so
code changes show up at once. Your other dev site is never touched.

| | |
|---|---|
| Folder | `~/Dev items/asset-monitor-test` |
| Control panel | https://asset-monitor-test.ddev.site/admin |
| Admin | `admin` / `AssetMonitor-Test-1` |
| Restricted user | `editor` / `Editor-Test-1` (sees only the **Images** volume; can view, not scan or clean up) |
| Front end | https://asset-monitor-test.ddev.site/ and `/de/` |
| Emails (Mailpit) | `ddev mailpit` |
| Back to the seeded state | `./reset-test-data.sh` (after any destructive test) |
| Rebuild everything | `./install-fresh.sh` (drops this test site's database and seeds again) |

Start: `cd ~/Dev\ items/asset-monitor-test && ddev start`. Scans run in Craft's queue, which Craft
runs while you have the control panel open; to run it at once use `ddev craft queue/run`.

Every file is named after what it tests, so the expected result is in its name.

## 0. Nothing has run yet

- [ ] **Asset Monitor** opens the **Overview**: *Get started* steps; every asset is *Not scanned*. The sidebar shows five sections: Overview, Assets, Cleanup, History, Settings.
- [ ] Old addresses redirect: `/admin/asset-monitor/unused` → Cleanup, `/admin/asset-monitor/duplicates` → Assets → Duplicates, `/admin/asset-monitor/storage` → Overview.
- [ ] **Assets** (Craft's own index): the **Usage** column shows *Not scanned* everywhere.

## 1. First full scan

Overview → **Full scan**. The progress bar moves through the phases; the page reloads when done.

Expected classification (verified on the seeded data):

| Status | Assets | Why |
|---|---|---|
| **Used** (15) | `hero-used-in-entry.jpg` | Images field of *Welcome page* |
| | `gallery-used-in-matrix-1.jpg`, `-2.jpg` | Matrix block (evidence points at *Welcome page*) |
| | `inline-ckeditor-image.jpg` | CKEditor reference tag |
| | `linked-report-in-rich-text.pdf` | Link in rich text |
| | `related-document.pdf` | Documents field |
| | `markdown-notes-image.png` | Markdown in a plain text field |
| | `german-site-only.jpg` | German site content only (URL-encoded tag) |
| | `disabled-entry-image.jpg` | A disabled entry still counts |
| | `global-set-logo.png` | Global set *Site settings* |
| | `user-avatar.png` | The admin's user photo |
| | `company-logo.svg` | `craft.assets().filename('company-logo.svg')` in `templates/_layout.twig` |
| | `template-hardcoded.jpg` | `<img src="/uploads/images/…">` in `templates/index.twig` |
| | `banner-in-css.jpg` | `url(...)` in `web/css/site.css` |
| | `duplicate-original.jpg` | Images field |
| **Draft only** | `draft-only.jpg` | Only in a draft of *Page with a draft* |
| **Revision only** | `revision-only.jpg` | Only in an earlier revision of *Page with an old revision* |
| **Uncertain** (4) | `trashed-entry-only.jpg` | Only in a trashed entry |
| | `mentioned-in-js.jpg` | Only its file name in `web/js/site.js` (low confidence) |
| | `archive-dynamic-query-1.jpg`, `-2.pdf` | `craft.assets().volume('archive')…` in `index.twig` |
| **Potentially unused** (15) | `unused-old-photo-1..3.jpg`, `unused-old-brochure.pdf` | Nothing references them, 60 days old |
| | `unused-recent-upload.jpg` | Unused, but uploaded today |
| | `newsletter-header.jpg`, `brand-guidelines.pdf`, `legal/terms-and-conditions.pdf` | Unused but **protected** |
| | `duplicate-copy-in-documents.jpg`, `gallery/duplicate-third-copy.jpg` | Copies of `duplicate-original.jpg` |
| | `oversized-photo.png`, `empty-file.txt`, `unexpected-extension.js`, `missing-file.jpg` | Health cases |
| | `crawl-only.jpg` | Its URL is built at render time; only the crawl finds it |

- [ ] Overview cards match these counts and each opens its list; charts show usage, types, volumes, cleanup opportunities.
- [ ] The **Assets** tabs show the same counts: *Used*, *Drafts & revisions* (draft + revision only), *Uncertain*, *Protected*.
- [ ] **History → Scans** → the scan: 4 checks *Completed*, a dynamic query listed for *Archive* (`templates/index.twig:…`), 0 warnings.
- [ ] Craft's **Assets** index: Usage column shows *Used 2 times*, *Potentially unused*, *Draft only*…; hover shows the reason; click opens the asset in Asset Monitor. Open an asset: the sidebar has a **Usage** box.

## 2. Asset pages and usage evidence

- [ ] **Assets → All**: try every filter (volume, folder, type, extension, *Used in site* = Deutsch → only `german-site-only.jpg`, sizes, dates), sorting, search, pagination (set *Items per page* to 10 in Settings). Switch tab: the filters reset to that tab; **Clear** keeps the tab.
- [ ] Open `gallery-used-in-matrix-1.jpg`: evidence shows *Welcome page* — *in Gallery*, field *Images*, link to edit.
- [ ] Open `company-logo.svg`: evidence shows `templates/_layout.twig:2`, *craft.assets().filename()*. Its preview is an icon, never the SVG itself.
- [ ] Open `draft-only.jpg`: *Draft only*, evidence state *Draft*.
- [ ] Open `mentioned-in-js.jpg`: evidence *low confidence*, file `web/js/site.js`.
- [ ] Every reference across the library: **History → Reports & exports → Asset usage** CSV.

## 3. Website crawl

Run `ddev craft asset-monitor/scan/frontend --wait` (or start a full scan first, then this).

- [ ] `crawl-only.jpg` becomes **Used**, evidence *Website page* `https://asset-monitor-test.ddev.site/`.
- [ ] `archive-dynamic-query-*` become **Used** (the homepage links them).
- [ ] Settings → Website crawl lists the approved domain; try a start URL on another domain → validation error.

## 4. Duplicates

- [ ] **Assets → Duplicates**: one group of 3 copies (Images/heroes, Documents, Images/gallery), suggested to keep `duplicate-original.jpg` (it's used).
- [ ] Open the group → **Dry run consolidation** (keep `duplicate-original.jpg`): nothing references the copies, so nothing changes. Then relate `duplicate-third-copy.jpg` to an entry in Craft, rescan, dry run again: the entry is listed; **Consolidate** → the entry now uses `duplicate-original.jpg` (check the entry), the copy becomes potentially unused.

## 5. Storage

- [ ] **Overview → Storage details** (open it): total ≈ 5.8 MB; by status adds up to the total; duplicates, protected, oversized shown apart; largest file `oversized-photo.png`; transforms measured (the `_thumbnail` folder).
- [ ] The Overview warns: storage is over the 5 MB warning set by the seed; an email arrives in Mailpit after a scan.

## 6. Issues

All under **Assets → Issues**, one button per kind with its count.

- [ ] **File missing**: `missing-file.jpg`.
- [ ] **Unindexed files**: `unindexed-stray-photo.jpg`, `old-exports/unindexed-old-export.pdf` — not `_thumbnail/…` or `.DS_Store`. **Keep** one; **Review cleanup…** the other → dry run → move → it appears in **Cleanup → Recycle bin** → **Restore** puts the file back.
- [ ] **Oversized**: `oversized-photo.png` (over the 5 MB image limit).
- [ ] **Empty file** `empty-file.txt`; **Unexpected extension** `unexpected-extension.js`; **Broken references** `{asset:999999}` and `images/deleted-photo.jpg`.

## 7. Protection

- [ ] **Settings → Protection rules** lists 3 rules: asset (`newsletter-header.jpg`, email), file name `brand-*`, folder `Documents / legal/`.
- [ ] Add an extension rule `pdf` → `unused-old-brochure.pdf` becomes protected (cleanup blocks it). Turn the rule off → it no longer blocks. Add one with an expiry date in the past → refused.
- [ ] On an asset page: **Protect** with a reason, then **Unprotect**. **Assets → Protected** lists every protected asset.

## 8. Cleanup and the recycle bin (destructive: reset afterwards)

Rescan first if the last scan is older than 24 hours.

- [ ] **Cleanup → Potentially unused**: the warning about outside use; potential savings exclude protected assets.
- [ ] Select all → **Review cleanup…**. Dry run: eligible `unused-old-photo-1..3.jpg`, `unused-old-brochure.pdf`, `duplicate-copy-in-documents.jpg`, `duplicate-third-copy.jpg`, `oversized-photo.png`, `empty-file.txt`, `unexpected-extension.js`; blocked `unused-recent-upload.jpg` (uploaded less than 30 days ago), `missing-file.jpg` (file can't be reached), protected ones with their rule.
- [ ] Before confirming, relate `unused-old-photo-1.jpg` to an entry in another tab. Confirm → the operation shows it **Skipped** (referenced now), the rest **Done**.
- [ ] The files are gone from `web/uploads`; backups are in `storage/asset-monitor-backups`; **Cleanup → Recycle bin** lists them with *Kept until*.
- [ ] **Restore** one → same asset ID, file back, Usage column back.
- [ ] Upload a different file with the same name as a recycled one, then open the recycled item: exact restore is refused, **Restore as a new asset** works and keeps the other file.
- [ ] Craft **Assets → Trash** (status filter *Trashed*) → restore a recycled asset there: its file comes back too.
- [ ] **Download backup** downloads the file as an attachment.
- [ ] **Delete permanently** → backup gone, asset gone from Craft's trash.
- [ ] Try confirming the same dry run twice (back button, submit again) → refused.

Then `./reset-test-data.sh`.

## 9. Permissions

Log in as `editor`.

- [ ] Nav shows only the sections the editor may open (Overview, Assets, Cleanup, History); tabs they have no permission for are hidden.
- [ ] Only **Images** assets appear anywhere (lists, totals, duplicates show only visible copies, exports, Usage column).
- [ ] No scan buttons, no cleanup, no Settings; opening `/admin/asset-monitor/settings` → 403.
- [ ] Opening a Documents asset by URL (`/admin/asset-monitor/assets/<id>`) → 403.

## 10. Changes are picked up

- [ ] After a full scan, relate `unused-old-photo-2.jpg` to an entry and save. Within a minute (queue) the Usage column shows *Used once*; unrelate it → it becomes potentially unused again (*Revision only* if the section keeps revisions).
- [ ] Replace a file (Assets → Replace file) → the asset is marked *Needs rescan*.

## 11. Reports, history, settings

- [ ] **History → Reports & exports**: only the reports your permissions allow are offered; download each CSV; open one in a spreadsheet; cells never run as formulas. Select assets → **Download ZIP** → prepared, then downloadable.
- [ ] **Send now** → email in Mailpit.
- [ ] **Audit log**: scans, protection changes, cleanup items, restores, exports, settings saves; filters by action, user, date.
- [ ] **Settings**: every tab (*Scanning*, *Cleanup & backups*, *Notifications*, *Advanced*) saves and stays on its tab; turning off *Read field content* and rescanning makes every asset *Uncertain* (turn it back on). Values in `config/asset-monitor.php` show as locked.

## 12. Console

```bash
ddev craft asset-monitor/scan/status
ddev craft asset-monitor/storage/report
ddev craft asset-monitor/cleanup/dry-run                 # changes nothing
ddev craft asset-monitor/cleanup/run                     # asks first; without a terminal needs --confirm
ddev craft asset-monitor/recycle-bin
ddev craft asset-monitor/reports/generate --type=unused --output=unused.csv
ddev craft asset-monitor/schedule/run
```

## 13. Accessibility and layout

- [ ] Light and dark mode (your Craft account preferences).
- [ ] Keyboard only: filters, select-all, bulk bar, confirm dialogs, tabs.
- [ ] Narrow window: tables scroll, cards wrap.
