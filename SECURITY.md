# Security Policy

## Reporting a vulnerability

Please report security issues privately, not in public issues: use GitHub's
**Report a vulnerability** form under the repository's **Security** tab
(https://github.com/tahadudhiya53/Asset-Monitor/security/advisories/new).

Include the affected version, the steps to reproduce, and what an attacker could do. You'll get an
acknowledgement, and a fix will be prepared and released before details are made public. Please
give a reasonable time to fix the issue before disclosing it.

## Supported versions

Only the latest release receives security fixes.

## Scope

Asset Monitor removes files (only after a dry run, a confirmation and a verified backup), reads
template files, and can fetch pages of approved domains. Issues in these areas are especially
welcome: permission bypasses, access to assets of volumes a user can't view, path traversal in
source scanning, server-side request forgery through the crawl, access to backups or exports,
CSV or ZIP injection, and any way to make cleanup remove a used or protected asset.
