# Changelog

All notable changes to Relical for WHMCS. It has its own version, separate from Relical for Plesk, and follows [Semantic Versioning](https://semver.org/); releases are tagged `whmcs-vX.Y.Z`.

## 0.1.0 (unreleased)

The first version, in development.

### Added

- The provisioning module `relical` and the addon module `relicalbilling`, installable in WHMCS; neither does anything yet.
- Every hook body runs inside a guard that catches any error, writes it to the activity log, keeps it for the daily reconciliation, and lets WHMCS go on.
- Activating the addon module creates its tables; deactivating it keeps every table and record, and an upgrade adds what a new version needs.
- The daily cron completes the module's tables when an upgrade could not, and writes what it added or why it could not to the activity log.
- A domain can be archived by one add-on at a time: a second add-on asking for a domain another add-on already archives is refused.
- A release package, `relical-for-whmcs-VERSION.zip`, holding the two module folders, the licence, this README and this changelog, with its SHA-256 checksum.
