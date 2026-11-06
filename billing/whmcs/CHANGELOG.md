# Changelog

All notable changes to Relical for WHMCS. It has its own version, separate from Relical for Plesk, and follows [Semantic Versioning](https://semver.org/); releases are tagged `whmcs-vX.Y.Z`.

## 0.1.0 (unreleased)

The first version, in development.

### Added

- The provisioning module `relical` and the addon module `relicalbilling`, installable in WHMCS; neither does anything yet.
- Every hook body runs inside a guard that catches any error, writes it to the activity log, keeps it for the daily reconciliation, and lets WHMCS go on.
- A release package, `relical-for-whmcs-VERSION.zip`, holding the two module folders, the licence, this README and this changelog, with its SHA-256 checksum.
