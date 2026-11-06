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
- The exchange with Relical for Plesk: its XML packet built and read exactly as Plesk exchanges it, sent over HTTPS with the Plesk secret key, certificate verification always on (a self-signed panel can be pinned by its certificate's SHA-256 fingerprint), a 5-second connect and 30-second total timeout, a 16 MiB answer limit, and one circuit breaker per server for each run.
- The addon module's settings under Configure: the archiving add-on, the block price, prices in other currencies, block size, minimum blocks, billed size, recovery fee, alert limits, the overdue fallback, a client scope, a billing pause, certificate pins and the alert type. A price that is empty or not an amount with at most two decimals is not set and bills nothing until it is set, never zero and never rounded; every problem is listed in words. Each change of the prices, block size, minimum blocks or an exchange rate in use is kept as terms from that moment on, with the price in every currency (set, or converted at the WHMCS rate and rounded up to the cent, the rate recorded).
- The control client: one call for each operation of Relical for Plesk's control interface, every field checked before it is sent, a busy answer tried once more after two seconds, and every call written to the module log with the secret key masked; a usage answer is logged as a summary unless `verbose_usage_log` is on.
- Each add-on finds its Relical for WHMCS server record by itself: its own server, else the one record whose host is that of the hosting service's server; the hosting module's own server record is never used, two records for one host are refused, and the secret key is read through WHMCS when a call does not carry it. Test Connection on the server record checks the control interface version and operations, names the Relical for Plesk version in the activity log, and explains a key that is not an administrator's or is bound to another address.
- The storage charge rules, not yet connected to invoices: an addon's life is cut into month slots on its due day; each slot is charged its highest billable blocks at the block size, floor and price in force when it began, in the currency of its first charge; a slot carries the sum of its live charges, so a cancelled charge is charged again and no block is charged twice; a failed read bills the last known size; usage that falls is never refunded.
- The size of each archived domain is read once a day from every Relical for Plesk server, before WHMCS creates the day's invoices, and read again before invoices when the day has no fresh figure: one reading per add-on per day, matched by the domain's GUID, the highest of the day kept and placed on the day Plesk measured it. A server that cannot be reached, a domain missing from the answer or a size never measured carries the last known size, never zero; a size measured longer ago than the stale alert limit, or a size at the provider that differs from the stored size, is listed for the daily reconciliation.
- The state each add-on's WHMCS status asks of Plesk (archiving on for Active, frozen for Suspended, ended for Terminated, Cancelled, Fraud, Completed or deleted) is kept, one record per add-on, until Plesk confirms it, and retried after 5, 15 and 60 minutes and then hourly; not yet connected to the module functions or the cron.
- A release package, `relical-for-whmcs-VERSION.zip`, holding the two module folders, the licence, this README and this changelog, with its SHA-256 checksum.
