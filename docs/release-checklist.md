# Release checklist

Nothing here is done automatically: publishing, tagging and pushing are the maintainer's decisions.

## Code

- [ ] `composer test`, `composer phpstan`, `composer check-cs`, `composer validate "$PWD/composer.json"`, `composer audit` pass.
- [ ] Integration and security suites pass in DDEV (`phpunit.integration.xml.dist`).
- [ ] CI is green, including the PostgreSQL job.
- [ ] Manual checks in [final-report.md](final-report.md#manual-testing-checklist) done in a browser, light and dark mode.
- [ ] Installed, uninstalled and reinstalled on a clean Craft 5 site.

## Metadata

- [ ] `composer.json`: `name` `tahadudhiya53/craft-asset-monitor`, `type` `craft-plugin`, `license` `MIT`, `extra.handle` `asset-monitor`, `extra.name`, `extra.developer`, `extra.documentationUrl`, `extra.changelogUrl`, `require.craftcms/cms` `^5.9.0`.
- [ ] `version` in `composer.json` equals the tag (the Plugin Store requires it when the key is present). Same number in `PluginTest`.
- [ ] `src/icon.svg` (square) and `src/icon-mask.svg` (no strokes).
- [ ] `LICENSE.md` with the copyright line. (Craft's docs mention `LICENSE.txt` for open-source licenses; `LICENSE.md` matches the other plugins here — decide before the first release.)
- [ ] `CHANGELOG.md`: move `## Unreleased` to `## X.Y.Z - YYYY-MM-DD`, newest first.
- [ ] Plugin handle `asset-monitor` and package name available (Plugin Store and Packagist search). Craft's docs suggest a GitHub repository name prefixed `craft-`.
- [ ] Bump `schemaVersion` only with a new migration (and add the migration).

## Publishing (with explicit approval)

- [ ] Public GitHub repository `tahadudhiya53/Asset-Monitor`.
- [ ] Tag the release commit with the exact version (`5.0.0`), push commits and tags.
- [ ] Packagist (optional but recommended).
- [ ] Craft Console → Plugin Store → Add a plugin; fill the listing from [plugin-store-listing.md](plugin-store-listing.md); add screenshots; submit for approval.
- [ ] Don't claim GraphQL or MCP support.
