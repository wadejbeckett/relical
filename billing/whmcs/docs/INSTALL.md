# Installing Relical for WHMCS

This guide takes a WHMCS installation from nothing to selling Email Archiving as a product add-on. It uses example names throughout: `panel.example.test` is a Plesk server, `example.test` a client's domain, `203.0.113.10` the WHMCS server's address. How the storage charge is worked out, with worked examples, is in [BILLING.md](BILLING.md).

Relical for WHMCS is two modules that work together:

- the provisioning module **Relical for WHMCS** (`modules/servers/relical/`), which WHMCS calls when the Email Archiving add-on is created, suspended, unsuspended and terminated;
- the addon module **Relical for WHMCS** (`modules/addons/relicalbilling/`), which holds the settings, the module's tables, every hook, the administrator page (Addons > Relical for WHMCS) and the client page.

Each add-on archives exactly one mail domain of the hosting service it is attached to. WHMCS bills the add-on's own price; the module adds the storage the archive uses to the client's invoices.

## 1. Requirements

- WHMCS 9.0 or later, with its cron running as WHMCS documents (the frequent cron call and the daily automation run). The module reads usage, adds storage, retries Plesk and reconciles from WHMCS's cron; without it nothing is billed beyond the add-on's own price.
- PHP 8.2 or later with the `curl` extension. The `intl` extension is needed for domain names that are not plain ASCII: without it such a domain cannot be archived (the add-on stays Pending and is listed).
- Hosting services provisioned on Plesk through WHMCS's own Plesk module, so that each hosting service's domain is the name of its Plesk subscription and each service has a WHMCS server record for its Plesk server.
- On every Plesk server whose subscriptions will be sold archiving: Relical for Plesk 0.3.0 or later, with Email Archiving set up (its destination and schedule are Relical for Plesk's settings, not WHMCS's).
- The WHMCS server reaches each Plesk server on the panel port, 8443 unless the server record says otherwise, over HTTPS with a certificate that names the Plesk host (or a pinned self-signed one, section 4).
- Root or Plesk administrator access to each Plesk server's command line, once, to create the secret key.

Nothing from composer is needed: the two module folders carry everything they run.

## 2. The Plesk secret key

The module authenticates to each Plesk server with a Plesk secret key of the Plesk administrator, bound to the WHMCS server's address. Relical for Plesk's control interface refuses any caller who is not a Plesk administrator (Plesk error 1006), so a reseller's or a customer's login will not do.

On the Plesk server, as root, with the address the WHMCS server connects from:

    plesk bin secret_key --create -ip-address 203.0.113.10

Plesk prints the key once. Store it in your password manager now, labelled with the Plesk server and the address: you put it in WHMCS in section 4, and you need its value again to delete it when you rotate it or uninstall the module. Plesk keeps only a hash of it ("Plesk does not store secret keys. It stores only their hashes") and refuses the key from any other address (Plesk error 11003): https://docs.plesk.com/en-US/obsidian/api-rpc/about-xml-api/reference/managing-secret-keys.37121/

### What the key can do

Read this before you create it. The key carries the full XML API rights of the Plesk administrator on that server: it can do anything the Plesk XML API can do there, to every subscription, not just the Email Archiving operations this module calls. The address binding is the only limit Plesk puts on it. Anyone who controls the WHMCS server, or who can read the WHMCS database together with the encryption hash in WHMCS's `configuration.php`, can administer that Plesk server from the WHMCS server's address. That is wider than the reseller login WHMCS's own Plesk module may use. Keep the WHMCS server, its database and its backups protected accordingly, and create one key per Plesk server.

The module never prints the key: every call is written to WHMCS's module log with the key replaced by `***`, and error messages never carry it.

### Rotating the key

1. Take the current key's value from your password manager. Plesk cannot show it again, and step 3 replaces the copy WHMCS holds, so do not go on without it.
2. On the Plesk server, create a new key for the same address: `plesk bin secret_key --create -ip-address 203.0.113.10`, and store it in your password manager.
3. In WHMCS, open the server record (section 4), put the new key in the **Password** field, save, and press **Test Connection**.
4. Back on the Plesk server, delete the old key by the value from step 1: `plesk bin secret_key --delete -key <old key>`. Then remove the old key from your password manager.

Between steps 2 and 4 both keys work, so nothing is refused while you change over. The old key keeps working until step 4 is done. Rotate the key whenever someone who could read it leaves, and when the WHMCS server moves to another address (the old key stops working from the new address).

## 3. Copy the modules into WHMCS

Check the package against its checksum, then unpack it:

    sha256sum -c relical-for-whmcs-0.1.0.zip.sha256
    unzip relical-for-whmcs-0.1.0.zip

Copy the two module folders into the WHMCS installation's `modules/` folder, keeping their paths:

- `relical-for-whmcs-0.1.0/modules/servers/relical/` to `<whmcs>/modules/servers/relical/`
- `relical-for-whmcs-0.1.0/modules/addons/relicalbilling/` to `<whmcs>/modules/addons/relicalbilling/`

The files must be readable by the user PHP runs as. The addon module loads the provisioning module's library from `../../servers/relical/lib/`, so both folders are always installed together and at the same version.

## 4. The server record for each Plesk server

In WHMCS, go to System Settings > Servers > Add New Server, once for every Plesk server that runs Relical for Plesk:

- **Name**: any name, for example "panel.example.test archiving".
- **Hostname**: exactly the host name of the WHMCS server record that WHMCS's Plesk module uses for the same Plesk server (compared without regard to case). The module finds the Relical server record of an add-on by this host name: its own server record when the add-on has one of type Relical for WHMCS, else the one enabled Relical record whose host name is that of the hosting service's server. Two enabled Relical records for one host are refused, not chosen between.
- **IP Address**: the Plesk server's address. It is used only when the Hostname is empty.
- **Module**: Relical for WHMCS.
- **Username**: leave empty.
- **Password**: the secret key from section 2. WHMCS stores it encrypted.
- **Access Hash**: leave empty; it is not used.
- **Port**: 8443, or the panel port if Plesk listens elsewhere. Empty means 8443.

Press **Test Connection**. It calls Relical for Plesk's `info` operation and passes only a server that speaks control interface version 1 and offers every operation the module calls; the Relical for Plesk version it found is written to the activity log (System Logs > Activity Log), as WHMCS shows no text on success. A failure says what to fix: a key bound to another address, a key that is not the Plesk administrator's, an old Relical for Plesk, a certificate that does not verify.

The Plesk server record that WHMCS's own Plesk module uses for hosting stays as it is. The module reads only its host name, never its login or password.

### A self-signed panel certificate

Certificate verification is always on. When a Plesk panel uses a certificate no public authority signed, pin it in the addon module's setting `tls_pins` (section 5) with its SHA-256 fingerprint, read on the WHMCS server:

    openssl s_client -connect panel.example.test:8443 -servername panel.example.test </dev/null | openssl x509 -noout -fingerprint -sha256

and enter one line per host, `panel.example.test=<the 64 hexadecimal digits, colons allowed>`. The pinned certificate is then the only one trusted for that host, and it must still name the host. A pin does not turn verification off; when the certificate is renewed, update the pin, or the module cannot reach that server (its add-ons carry their last known size and their state changes wait, section 9).

## 5. Activate and configure the addon module

Go to System Settings > Addon Modules, find **Relical for WHMCS** and press **Activate**. Activation creates the module's tables (all named `mod_relical_*`).

Then press **Configure**:

- Under **Access Control**, tick the administrator roles that may open Addons > Relical for WHMCS. That page can raise recovery fees and set an add-on's domain, so give it to the roles that handle billing.
- Fill in the settings below and save.

The hooks, and with them every storage charge and every state sent to Plesk outside a module command, run only while the addon module is active.

### The settings

Amounts are in the WHMCS installation's default currency unless a line of **Prices in other currencies** gives another. An amount has at most two decimals; an amount that is empty or not written that way is "not set", is listed in the daily reconciliation, and bills nothing until it is set. It is never read as zero and never rounded.

| Setting (key) | Label on the Configure page | Shipped | What it does |
|---|---|---|---|
| `archive_addon_id` | Email Archiving add-on ID | empty | The ID of the product add-on created in section 6. Its module must be Relical for WHMCS. It is the add-on the client page orders for a further domain, and the add-on whose price the reconciliation uses. |
| `archive_block_price` | Block price | empty | The monthly price of one storage block, for example 10.00. While it is empty no storage is billed; the months that ran without it are billed once it is set. |
| `archive_prices_other` | Prices in other currencies | empty | One line per currency: `CODE=block price` or `CODE=block price;recovery fee`, for example `EUR=0.50;66.00`. A currency, or a price, not listed is converted from the default currency at WHMCS's exchange rate for that currency and rounded up to the cent; the rate used is recorded. A client whose currency has neither a price nor a rate cannot be set up (the add-on stays Pending and is listed). |
| `archive_block_gb` | Block size (GB) | 100 | The size of one block in decimal gigabytes (1 GB = 1,000,000,000 bytes), 1 to 100,000. Every started block is billed. |
| `archive_floor_blocks` | Minimum blocks | 1 | The fewest blocks billed each month for an archive on your storage, 0 to 1,000. An archive on the client's own storage bills no blocks. |
| `archive_billed_size` | Billed size | `stored` | `stored`: the space the archive takes on your storage; `archived`: the size of the mail archived. |
| `recovery_fee` | Recovery fee | empty | The fee for bringing back an archive that Plesk holds after its add-on ended, for example 1320.00. While it is empty no fee can be raised, and such an archive is not resumed (section 11). |
| `stale_alert_days` | Stale size alert (days) | 3 | An archive whose size Plesk has not measured for this many days is listed, 1 to 30. |
| `catchup_days` | Catch-up after (days) | 40 | Storage growth that no invoice has carried for this many days is raised as a billable item on the next cron invoice, 32 to 90. |
| `pending_alert_hours` | Pending add-on alert (hours) | 24 | A paid add-on still Pending after this many hours is listed, 1 to 168. |
| `overdue_fallback` | Overdue fallback | ticked | Suspends and terminates overdue archiving add-ons at WHMCS's own Suspend Days and Termination Days when WHMCS has not done so itself (section 7). |
| `scope_client_ids` | Only these clients | empty | Client IDs separated by commas. When set, the module bills, provisions and reconciles only these clients (section 12). Empty means every client. |
| `billing_paused` | Pause billing | unticked | While ticked, no storage line, catch-up, final charge or recovery fee is raised. Storage is still measured, and what ran meanwhile is billed when it is unticked. |
| `verbose_usage_log` | Detailed usage log | unticked | Writes the whole usage answer of each Plesk server (every client's domains and sizes) to the module log. Unticked, the log keeps a summary. |
| `tls_pins` | Certificate pins | empty | One line per host, `host=SHA-256 fingerprint`, for a panel with a self-signed certificate (section 4). |
| `alert_type` | Alert type | `system` | The WHMCS administrator notification type (`system`, `account` or `support`) the module's mails are sent as; administrators who receive that type get them. |

The prices, the block size and the minimum blocks are frozen into "terms" each time they change (when the Configure page or the module page is next shown, when WHMCS creates an invoice, and during the daily run). A month of storage keeps the terms in force when it began, so a new price applies to months that start after the change, never to months already running.

## 6. The product add-on

Go to System Settings > Product Addons > Create New Addon. WHMCS documents each field at https://docs.whmcs.com/9-0/products/configuration-options/product-addons/

**Details**

- **Name** and **Description**: what the client reads at checkout, for example "Email archiving" and "Keeps a copy of every email of one domain, restorable from your control panel. Storage is billed per 100 GB used, at least 100 GB; nothing extra on your own storage." Keep it to what a buyer needs.
- **Show on Order**: ticked, so it is offered with the hosting products below.
- **Allow Multiple Quantities**: unticked. One add-on archives one domain; the module refuses a quantity above one.
- **Prorata Billing**: your choice; both earn the same per full month. Ticked, the add-on is due on the hosting service's prorata date: its first invoice charges the add-on's price for the part month plus the next full month, and the archive's storage for the part month is charged at the full block price, never prorated (BILLING.md, example 6). Unticked, the add-on is due on its own order date each month and every invoice carries a full month. Ticked keeps the add-on's dates in line with the hosting service's, so the client gets one invoice a month.
- **Suspend Parent Product**: your choice; see "Income effect of the add-on's options" below.
- **On-Demand Renewals**: choose **Use Addon-Specific Configuration** and leave early renewals off. An early renewal through the cart creates an invoice the module may not see being created; the storage of those months is still billed by a later top-up or the catch-up, but later than it would otherwise be.
- **Applicable Products**: tick the hosting products whose services live on Plesk servers that run Relical for Plesk. The client page offers "Archive another domain" only where the add-on applies to the service's product.
- **Hidden**: unticked to sell it. A hidden add-on can still be added by an administrator, which is how a test add-on is kept out of sight (section 12).

**Pricing**

- Offer **Monthly** only, with a price in every currency your clients are billed in. Under a parent billed annually, WHMCS then bills the add-on monthly ("If the addon has a billing cycle in the pricing matrix, it uses the same billing cycle as the parent product"; otherwise the shortest term available), so storage is collected every month. Longer cycles work and are billed correctly month by month (BILLING.md, example 7), but growth is then collected later.
- One-time and free pricing are refused when the add-on is set up.

**Module Settings**

- **Addon Type**: Independent Product.
- **Module Name**: Relical for WHMCS. It has no options of its own: everything it needs is in the addon module's settings.
- Where the tab offers automatic setup, choose setup on the first payment, so that a paid order switches archiving on.

**Custom Fields**: none are needed. WHMCS keeps product add-on custom fields for internal use, so the client cannot choose the domain there; the module records the domain itself (section 8).

Save, and note the add-on's ID: it is the number after `id=` in the address of the add-on's edit page. Enter it as `archive_addon_id` (Email Archiving add-on ID) in the addon module's settings (section 5).

### Discounts and promotions

Leave the Email Archiving add-on out of every discount: off the add-on list of any discount module (for example Agency Discount, whose add-on list ships empty) and out of WHMCS promotions. The module's own storage lines carry no type a discount module counts. The daily reconciliation lists every invoice where a negative line sits beside an archiving or storage line, with the most it can take off them (section 10, group "Billed below the price").

### Income effect of the add-on's options

- **Suspend Parent Product ticked**: an unpaid archiving invoice then also suspends the client's hosting service, which is the strongest push to pay; unticked, only the archive freezes and the hosting stays up. WHMCS does not document whether paying the add-on's overdue invoice also unsuspends a parent suspended this way. Before relying on it, test it on a test client: if the hosting stays suspended after payment, a client who has paid stays offline until an administrator unsuspends the service.
- **Prorata Billing**: no effect over a full month. The part month before the first due date is charged at the add-on's prorated price and at the full block price for storage.
- **On-Demand Renewals left on**: no storage is lost, but the storage of early-renewed months is collected later, by a top-up on a later invoice or by the catch-up after `catchup_days`.
- **A cycle longer than Monthly**: no storage is lost; growth during the cycle is collected by top-ups and the catch-up instead of on each month's invoice.
- **A discount or promotion that applies to the add-on**: every archived domain then pays less than the add-on's price, by the discount's amount. The reconciliation lists each one with the amount.

## 7. WHMCS's automation settings

The module follows WHMCS's own non-payment settings (System Settings > Automation Settings): **Enable Suspension** with **Suspend Days**, **Enable Unsuspension**, **Enable Termination** with **Termination Days**. It changes none of them.

- Suspending the add-on freezes the archive in Plesk: nothing is copied, removed or deleted while it is frozen.
- Unsuspending it lifts that freeze. A freeze set in Plesk itself (a suspended subscription, or the Plesk administrator's own freeze) stays.
- Terminating, cancelling, marking as fraud or completing the add-on, or deleting it, ends archiving: Plesk holds the archive (it is not deleted) for the hold Relical for Plesk keeps, and the module charges the storage not yet charged up to that day (BILLING.md, "The end").

WHMCS documents these settings for services; whether its cron also suspends and terminates an overdue add-on is not documented. The **Overdue fallback** setting (`overdue_fallback`, ticked when shipped) covers that: once a day, an archiving add-on whose oldest unpaid invoice is overdue by Suspend Days is suspended, and by Termination Days terminated, each only while WHMCS's own switch for it is on. When the overdue invoice is paid and Enable Unsuspension is on, an add-on the fallback suspended is made Active again. Where WHMCS has already acted, the fallback does nothing.

## 8. How a domain is chosen

When an add-on is set up, the module archives, in this order: the domain already chosen for it; else the hosting service's own domain, when no other add-on archives it; else nothing yet. In the last case the add-on stays Pending with the message "Choose which domain of example.test this add-on archives (Addons > Relical for WHMCS, or the client's service page)", the administrators are mailed, and the client sees "Choose the domain" on the service's page. Once a domain is chosen and the add-on's order invoice is paid, the cron switches archiving on and sets the add-on Active.

A client buys archiving for a further domain of the same service with "Archive another domain" on the service's page. The client page lists the service's mail domains that are not archived, shows the price in the client's currency, asks for the Terms of Service where WHMCS requires them, and places an add-on order for the chosen domain with the service's payment method. A domain can be archived by one add-on at a time.

The module follows a domain by its Plesk GUID, so a rename in Plesk, or a move to another subscription of the same Plesk account, is followed and listed. A domain moved to another account or removed in Plesk is listed for an administrator to decide; its add-on keeps being billed until then.

## 9. What the module does, hook by hook

All hooks live in the addon module's `hooks.php`, which WHMCS loads while the addon module is active. Every hook body is guarded: an error is written to the activity log and never stops WHMCS's cron or another client's invoice. Errors are also listed in the next daily mail, except two that go to the activity log only: an error of the daily run's table repair (`DailyCronJob`, first) and one in freezing the settings into terms on the Configure page (`AdminAreaPage`).

| Hook | What the module does |
|---|---|
| `PreCronJob` | Before the daily automation run, reads every Relical server's usage once (one call per server) and keeps one reading per add-on per day. A server that cannot be reached is skipped for the run, and its add-ons carry their last known size. |
| `PreInvoicingGenerateInvoiceItems` | Before WHMCS generates invoices, reads again any server whose add-ons have no reading for today, or one older than six hours. |
| `InvoiceCreation` | When WHMCS creates an invoice carrying an archiving add-on's line, adds the storage lines for the months that line covers and tops up earlier months that used more than they were charged (BILLING.md). It never calls Plesk. |
| `InvoiceCancelled` | Storage charged on the cancelled invoice is no longer counted, so a later invoice charges it again. |
| `InvoiceRefunded` | The same for a refunded invoice whose period has been invoiced again; a recovery fee paid on it is no longer paid. |
| `InvoiceSplit` | Follows storage lines to the invoice WHMCS moved them to. |
| `InvoiceUnpaid` | A cancelled invoice set Unpaid again counts its storage again, and a repeat charge of the same storage on another unpaid invoice is removed, so the client is asked once; a recovery fee on it is no longer paid. |
| `InvoicePaid` | Makes Active again an add-on the overdue fallback suspended; marks a recovery fee paid. |
| `AfterCronJob` | On every cron call: settles storage lines left half-added by a crash (after 30 minutes), settles recovery fees, and sends Plesk every state it has not yet confirmed, retrying after 5, 15 and 60 minutes and then hourly. |
| `DailyCronJob` | Completes the module's tables when an upgrade could not; runs the overdue fallback; sweeps every add-on's status (Fraud and Completed fire no hook); raises catch-up and final storage charges; and last, runs the daily reconciliation and mails its result (section 10). |
| `AddonActivated`, `AddonSuspended`, `AddonUnsuspended`, `AddonTerminated`, `AddonCancelled`, `AddonDeleted` | Records the state the add-on's new WHMCS status asks of Plesk, so a status set by hand reaches Plesk; an ended add-on is handed to the final storage charge. |
| `ClientAreaProductDetailsOutput` | Shows the client one panel per archiving add-on on the hosting service's page. It reads the module's tables only. |
| `AdminAreaPage` | On the Configure page of addon modules, freezes saved prices, block size and minimum blocks into terms. |

The provisioning module's commands are WHMCS's own buttons on the add-on: **Create** (binds the domain and switches archiving on; any failure keeps the add-on Pending and is shown), **Suspend**, **Unsuspend** and **Terminate**. Suspend, Unsuspend and Terminate record the state first and succeed even when Plesk cannot be reached, so WHMCS's status always changes on time; the cron delivers the state to Plesk, and what Plesk has not confirmed after an hour is mailed. The add-on also has two buttons of its own:

- "Check state" asks Plesk for the archive's state now and keeps the answer for the add-on's fields and the module page.
- "Read usage now" reads the add-on's size now, by the daily read's rules.

Neither raises a charge. The add-on's fields show its domain, Plesk ids, state, size and blocks, last read, and this month's charged and peak blocks, with a link to its row on the module page. If WHMCS does not show the buttons or fields on an add-on's page, the module page holds the same facts and its own "Check state".

Plesk's administrator keeps the last word: when the Plesk administrator's switch keeps archiving on or off against WHMCS, the module reports it and never fights it.

## 10. The module page and the daily mail

Addons > Relical for WHMCS has six tabs:

- **Archived domains**: every archiving add-on with its client, service, domain, WHMCS status, Plesk state, whose storage, size, blocks, last run, last read and this month's charged and peak blocks, filterable by a group of differences.
- **Differences**: the open differences of the daily reconciliation.
- **Held archives**: the archives Plesk holds after their add-on ended, matched to WHMCS clients, with "Raise recovery fee" and "Mark credited" (section 11).
- **Charges**: every storage charge by add-on and month, with its invoice, invoice item or billable item, why a charge was voided and which charge bills it again.
- **Pending**: Pending add-ons with the reason they wait, and states Plesk has not confirmed, with "Retry now", "Set domain" and "Raise recovery fee".
- **Servers**: each Relical server record with Test Connection, the Relical for Plesk version found, the last usage read and the certificate pin.

Every action is a form protected by WHMCS's security token. No action deletes or voids anything; only "Raise recovery fee" charges a client.

At the end of WHMCS's daily automation run the module compares every archiving add-on with Plesk and every archived domain with WHMCS, keeps the differences, and, when there are any, sends one mail to the administrators ("Relical for WHMCS: daily reconciliation, <date>: N differences"), with the monthly amount at stake beside each line where there is one. A billing pause is reported first. The groups, in order:

1. Archived with no WHMCS add-on: archives in Plesk that nothing bills, with the add-on price and the storage they would bill.
2. Paid but not running: paid add-ons still Pending, with the reason.
3. Storage not yet collected.
4. Billed below the price: discounts, promotions and recurring amounts below the add-on's price.
5. Overdue and not ended: add-ons suspended past Termination Days.
6. Client wronged: storage charged twice, active add-ons whose archive is not running.
7. State differences between WHMCS and Plesk.
8. Domains renamed, moved or removed in Plesk.
9. Readings that are stale or disagree.
10. Waiting for Plesk: states not confirmed for an hour.
11. Settings that are missing or invalid.
12. Storage charged again after a void, with invoice and amount, so a write-off can be undone.
13. Mail aliases of archived domains (information).
14. Errors caught in hooks.

The reconciliation repairs nothing except Plesk's flags where they differ from WHMCS's status, overdue add-ons (the fallback), and catch-up and final storage charges. Everything else is for an administrator to act on.

### The logs

- **Module log** (System Logs > Module Log; WHMCS records it only while module logging is switched on there): every call to Plesk, under the module name `relical`, with the secret key replaced by `***`. A usage answer is logged as a summary unless `verbose_usage_log` is ticked.
- **Activity log** (System Logs > Activity Log): one line for each state change, charge, recovery fee and error caught in a hook.

## 11. A returning client and the recovery fee

When an add-on ends, Plesk holds its archive for the hold Relical for Plesk keeps. If the client orders archiving for that domain again, the add-on stays Pending: "A held archive exists for <domain>: raise the recovery fee (Addons > Relical for WHMCS > Pending)", and the administrators are mailed. The module sends the client nothing about the hold.

1. On the Pending tab (or the Held archives tab), press "Raise recovery fee". It raises one billable item, `Email archive recovery for <domain>`, at the recovery fee in the client's currency, invoiced on WHMCS's next cron run. It is refused while no fee is set, for an archive past its purge date, while another fee for the same archive is open, while billing is paused and for a client outside the client scope.
2. When the client pays it, and the add-on's own order invoice is paid, the cron sets the add-on up and the held archive resumes.
3. If the client pays a fee but no add-on waits for it, the administrators are mailed to have the client order the add-on (which resumes the held archive) or to restore the mail in Plesk.

A fee paid twice, or paid after Plesk let go of the archive, resumes nothing and is mailed for an administrator to credit; "Mark credited" records that. The module never credits, refunds or deletes anything itself, and never purges an archive.

## 12. Trying it on one client first

The scope guard lets the module run on a live WHMCS for one test client only:

1. Create a hidden test add-on as in section 6 (Hidden ticked), a test client, and a hosting service for it on a throwaway Plesk subscription.
2. Set **Only these clients** (`scope_client_ids`) to the test client's ID.
3. Every hook, the cron's retries, the overdue fallback and the reconciliation then act only on that client's add-ons and invoices, and read nothing of other clients' invoices beyond their line types. Create for a client outside the list answers "Relical for WHMCS is limited to test clients" and the add-on stays Pending.
4. When the test is done, empty the setting to serve every client, and set `archive_addon_id` to the add-on you sell.

**Pause billing** (`billing_paused`) is the other switch: while it is ticked no storage is charged, nothing is lost, and the daily mail says so first.

## 13. What clients see

On the hosting service's page in the client area, the client who owns it sees one panel per archiving add-on: the domain; "Active", "Suspended", "Awaiting your choice of domain" or "Awaiting activation"; the space used and the space billed (for example "Space used: 141.7 GB, billed as 200 GB") or "Stored on your own storage"; when it last archived; and "Manage archiving and restore mail in your control panel". The buttons are "Choose the domain" (for an add-on still waiting for one) and "Archive another domain". Archiving settings and restores stay in Plesk: WHMCS never changes them.

On invoices, the client reads the add-on's own line and the storage lines, worded only with the domain, the space and the dates; BILLING.md lists them.

The client page (`index.php?m=relicalbilling`) acts only for the client who owns the service: the account's owner, or a user the owner allowed to place orders (choosing a domain needs the right to manage products and services). It calls Plesk at most ten times a minute for each client.

## 14. Upgrading

1. Read the new version's `CHANGELOG.md`.
2. Replace both module folders with the new version's (section 3); never mix versions of the two.
3. Open System Settings > Addon Modules. WHMCS sees the newer version and runs the module's upgrade, which adds the tables and columns the new version needs and writes what it did to the activity log. If that could not finish, the next daily run completes the tables.
4. Press Test Connection on each Relical server record.

## 15. Uninstalling

1. Stop selling: tick **Hidden** on the add-on, or remove it from its products.
2. Terminate or cancel the archiving add-ons you no longer want archived, so that Plesk ends their archiving and their last storage is charged, and let the next daily run raise the final charges.
3. Deactivate the addon module (System Settings > Addon Modules > Deactivate). Deactivation keeps every `mod_relical_*` table and record, so activating again continues where it stopped, billing nothing twice and nothing too little. While it is deactivated no hook runs: no storage is charged and status changes do not reach Plesk.
4. Delete the secret key on each Plesk server, by the value in your password manager: `plesk bin secret_key --delete -key <key>`. Do this before step 5, which removes WHMCS's copy of the key; the key keeps working until it is deleted.
5. Remove the server records of type Relical for WHMCS, then the two module folders.
6. Only if you will never need the charge history again, drop the `mod_relical_*` tables from the WHMCS database yourself; the module never drops them.

Archives in Plesk are untouched by all of this: Relical for Plesk keeps or ends them by its own settings.
