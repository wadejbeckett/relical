# How Relical for WHMCS bills Email Archiving

This is for the administrator who sets the prices and answers clients' questions about their invoices. Installing the module is in [INSTALL.md](INSTALL.md). All names are examples, and the amounts are the example settings below, in whatever currency your installation bills.

## What a client pays

Each archived domain is one Email Archiving add-on on the client's hosting service, and costs:

- **the add-on's price**, which WHMCS bills like any other add-on (its pricing, currency, proration and cycle are WHMCS's own); and
- **the storage** its archive uses on your storage, which the module adds to the client's invoices: every started block of space is billed at the block price each month, with a minimum number of blocks.

An archive kept on the client's own storage (a destination the client set in Plesk) pays the add-on's price only.

The examples in this document use these settings: add-on price 85.00 a month; **Block price** 10.00; **Block size (GB)** 100; **Minimum blocks** 1. So the lowest monthly bill for an archive on your storage is 95.00, an archive of 141.7 GB pays 85.00 + 2 × 10.00 = 105.00, and one on the client's own storage pays 85.00.

Blocks are decimal: 100 GB is 100,000,000,000 bytes. 205 GB is 3 blocks (30.00); against a binary 100 GiB block it would be 2 (20.00).

Each domain has its own blocks and its own minimum. Three domains of one hosting service with 141.7 GB, 40 GB and 30 GB pay 3 × 85.00 + (2 + 1 + 1) × 10.00 = 295.00 a month.

## How the size is read

- Once a day, before WHMCS creates the day's invoices, the module asks each Plesk server for the size of every archive (one call per server), and asks again just before invoices are generated when the day's figure is missing or more than six hours old. Invoices themselves never wait for Plesk.
- **Billed size** decides which size counts: `stored` (the space the archive takes on your storage) or `archived` (the size of the mail archived).
- Each add-on keeps one figure per day, the highest read that day, placed on the day Plesk measured it.
- **A failed read never bills zero.** When Plesk cannot be reached, or does not report a domain, the last known size is carried forward. A size not measured for **Stale size alert (days)** is listed in the daily mail.
- Until the first size is read, a new archive on your storage counts as the minimum blocks; one on the client's own storage counts as none.

## Months and their terms

An add-on's life is cut into **months** on its due day: an add-on due on the 3rd has months 3 November to 2 December, 3 December to 2 January, and so on. A first period that starts before the first due date (Prorata Billing) begins with a part month.

- A month is charged the **highest** number of blocks the archive reached in it (its peak).
- A part month is charged the full block price, never prorated.
- Each month keeps the **terms** (block price, block size, minimum blocks, and the price in the client's currency) in force on the day it began, and the currency of its first charge. A price change applies to months that start after it.
- Prices in other currencies come from **Prices in other currencies**, or from the default price at WHMCS's exchange rate rounded up to the cent (10.00 at a rate of 0.05 is 0.50; a recovery fee of 1,320.00 is 66.00).
- Every month from the start of the add-on's first invoiced period to the end of the latest period WHMCS has invoiced or that is paid is billable, whether or not an invoice line of its own covered it.

## How storage reaches an invoice

When WHMCS creates an invoice that carries an Email Archiving add-on's line, the module adds:

- **an advance line** for the months that line covers, at the current number of blocks less what each of those months already carries, for example `Email archiving storage for example.test: 200 GB, 03/12/2026 - 02/01/2027`;
- **a top-up line** for each earlier month whose peak is above what it carries, for example `Email archiving storage for example.test: additional 100 GB used, 03/11/2026 - 02/12/2026`.

There is no line when nothing is owed. Each storage line is added as taxable or not exactly as the add-on's own line on that invoice is. Dates follow WHMCS's date format setting.

Every charge is recorded before its line is added and tied to the invoice item WHMCS creates, so a block is never charged twice: a month carries the sum of its live charges, and only what its peak exceeds is charged again.

Storage that no invoice picks up is still billed:

- **Catch-up.** A month whose extra space has gone uncharged for **Catch-up after (days)** (40 when shipped) is raised as a billable item on WHMCS's next cron invoice, with a top-up line's wording. For a monthly add-on the next renewal usually picks it up first.
- **The end.** When an add-on is terminated, cancelled, marked fraud or completed, or deleted, every month up to the day it ended is charged the space not yet charged, as one billable item on the next cron invoice, for example `Email archiving storage for example.test: additional 100 GB used to 26/07/2027`. When several months carried the same extra space, the line says so per run of months ("additional 200 GB a month used from ... to ...").
- **Recovery.** A returning client's held archive is resumed only after the recovery fee is paid: `Email archive recovery for old.example.test`.
- **An invoice already paid by credit** when the storage lines are added: the lines are taken off again and the same storage is raised as billable items on the next cron invoice.

Nothing is refunded or credited by the module. When usage falls, the next advance is smaller; what was charged stays charged.

## When an invoice is cancelled, refunded, split or deleted

A storage charge is judged by the invoice item it was added as, wherever WHMCS moves that item.

- **Void, and charged again later:** a charge whose item was deleted, whose invoice was cancelled, or whose invoice was refunded (or is in Collections) while another invoice now carries the add-on for the same period. The month no longer counts that charge, so the next top-up, catch-up or final charge bills it again. Each such repeat is listed in the daily mail ("Storage charged again") with its invoice and amount, so if you cancelled an invoice on purpose to write the storage off, you can remove the repeat line before the client pays it.
- **Live again:** when a cancelled invoice is set back to Unpaid, its charges count again, and a repeat of them on an invoice that is still Unpaid is removed, so the client is asked once. If the repeat is already paid, the daily mail lists "storage charged twice" with both invoices and the amount for you to credit.
- **Split:** the charges follow their items to the new invoice.

## Settings that change billing

- **Pause billing**: while ticked, no storage line, catch-up, final charge or recovery fee is raised; sizes are still read, and the months that ran are billed once it is unticked.
- **Only these clients**: when set, clients outside the list are not billed storage by the module (their add-on's own price is still WHMCS's to bill).
- **Block price** empty: no storage is billed and the setting is listed; once it is set, every month that ran without it is topped up.

## Worked examples

Settings as above; monthly add-ons; the example installation creates invoices 7 days before the due date. The amounts in these examples are checked by the module's tests.

### 1. A new domain on your storage, Prorata Billing off

| Date | Event | Lines | Invoice total |
|---|---|---|---|
| 3 Nov 2026 | Order for example.test | add-on 85.00 | 85.00 |
| 3 Nov | Paid; archiving switched on (minimum, 1 block); the first run stores 141.7 GB (2 blocks), measured 4 Nov | | |
| 26 Nov | Renewal invoice for 03/12-02/01 | add-on 85.00; storage 200 GB 20.00 (month 03/12: 2 − 0); top-up month 03/11-02/12 (peak 2, charged 0) 20.00 | 125.00 |
| 15 Dec | The archive passes 200 GB (3 blocks) | | |
| 27 Dec | Renewal invoice for 03/01-02/02 | add-on 85.00; storage 300 GB 30.00; top-up month 03/12-02/01 (peak 3, charged 2) 10.00 | 125.00 |

Three invoices: 335.00. Billing storage only at the size read when each invoice is made would have given 305.00.

### 2. The client's own storage

Every invoice carries the add-on, 85.00, and no storage line. The client moves the archive to your storage on 10 January, in month 03/01-02/02 (charged 0). The invoice of 27 January (for 03/02-02/03) carries: add-on 85.00; storage 100 GB 10.00 (0.4 GB, the minimum); top-up month 03/01-02/02 (peak 1, charged 0) 10.00. Total 105.00.

### 3. Usage that falls

Month 03/02-02/03 was charged 4 blocks (40.00) at 305 GB. The archive measures 296 GB on 8 February. That month keeps its 40.00; the next advance is 3 blocks (30.00). Nothing is refunded.

### 4. Plesk cannot be reached

Months 03/03-02/04 and 03/04-02/05 were advanced at 3 blocks (296 GB) by the invoices of 24 February and 27 March. Reads fail from 10 to 28 March: 296 GB is carried, and the administrators are mailed on 13 March (the size is stale). The read of 29 March gives 312 GB (4 blocks), placed on 29 March and not on the days before it. The invoice of 26 April (for 03/05-02/06) carries: add-on 85.00; storage 400 GB 40.00; top-up month 03/03-02/04 (peak 4, charged 3) 10.00; top-up month 03/04-02/05 (peak 4, charged 3) 10.00. Total 145.00.

### 5. Three domains on one hosting service

example.test 141.7 GB, shop.example.test 40 GB, mail.example.test 30 GB: three add-ons, 3 × 85.00 + (2 + 1 + 1) × 10.00 = 295.00 a month. Pooled over the hosting service (211.7 GB, 3 blocks) it would be 285.00.

### 6. A prorated first period

The add-on has Prorata Billing ticked; the hosting service is due on the 1st; the add-on is ordered on 20 November. With WHMCS's default of always including the next month in the first invoice, the first period is 20/11-31/12: months 20/11-30/11 (a part month) and 01/12-31/12. The order invoice carries the prorated add-on only (no domain bound yet). The archive holds 141.7 GB from 21 November. The invoice of 25 December (for 01/01-31/01) carries: add-on 85.00; storage 200 GB 20.00; top-up month 20/11-30/11 20.00; top-up month 01/12-31/12 20.00. Total 145.00.

### 7. An annual add-on

Only where the add-on is offered with an annual price. Add-on 1,020.00; at 141.7 GB the advance is 12 months × 2 blocks × 10.00 = 240.00. In month 11 the archive reaches 3 blocks: months 11 and 12 each top up 10.00 on the add-on's next invoice, or by the catch-up 40 days after the growth: 20.00 in all. Growth in month 2 is caught up within 40 days, not a year later.

### 8. Non-payment and the end

The invoice of 26 April for 03/05-02/06 (125.00) is not paid; it was due on 3 May. With Suspend Days 20 and Termination Days 84:

- 23 May: the add-on is suspended (by WHMCS, or by the overdue fallback); the archive is frozen, nothing is copied, and its size stops growing.
- 27 May: the invoice for 03/06-02/07 carries its storage line, if WHMCS invoices the suspended add-on; if not, those months are settled by the final charge.
- 26 July: the add-on is terminated; archiving ends and Plesk holds the archive; the final charge settles every open month (here nothing: the archive was frozen and every month already carries its blocks).

### 9. Archives nothing bills

A Plesk administrator switches archiving on for shop.example.test (40 GB on your storage) and for blog.example.test (on the client's own storage) without an add-on in WHMCS. The daily mail lists both first, under "Archived with no WHMCS add-on": shop.example.test, 95.00 a month not billed; blog.example.test, 85.00 a month not billed. The module does not invoice a client for something they did not order: add the add-on for them, or switch archiving off in Plesk.

### 10. A returning client

old.example.test's add-on was terminated on 26 July and Plesk holds its archive. On 1 September the client orders the add-on again and pays 85.00. The held archive is found, and the add-on stays Pending; the administrators are mailed. An administrator presses "Raise recovery fee": 1,320.00 on the next cron invoice, as `Email archive recovery for old.example.test`. Once it is paid, the cron sets the add-on up, the archive resumes, and the storage of the months since 1 September is topped up on the next invoice.

### 11. A cancelled invoice that carried a top-up

Month 03/12-02/01 was advanced at 2 blocks on invoice A. Invoice B of 20 December carries a top-up of month 03/12 to 3 blocks, 10.00. An administrator cancels invoice B: its charge is void and month 03/12 carries 2 blocks again. Invoice C of 27 December carries the 10.00 top-up for month 03/12 again, and the daily mail lists it under "Storage charged again". If the administrator then sets B back to Unpaid before C is paid, the repeat line is removed from C and B's charge counts again: the client is asked for the 10.00 once.
