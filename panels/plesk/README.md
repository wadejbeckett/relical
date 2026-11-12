# Relical for Plesk

Relical for Plesk is the Plesk extension of Relical. It backs up each
subscription's mail, website files and databases, and the Plesk
configuration, into encrypted restic repositories on an SFTP Storage Box,
and restores them beside the live data without overwriting it. Its email
archiving keeps every message of an archived mail domain in an archive of
its own on the same Storage Box and, where chosen, removes old mail from
the mailboxes once it is proved to be in the archive. The extension
bundles the `relical` core and a pinned restic release, so the server
needs nothing else.

How the core archives, removes, restores, holds and purges is described in
the [repository's README](../../README.md); this file covers what the
extension adds. [docs/admin-guide.md](../../docs/admin-guide.md) walks an
administrator through the daily work, and
[docs/client-guide.md](../../docs/client-guide.md) is written for clients.

## Requirements

Plesk Obsidian 18.0.55 or later on Linux, with systemd and the OpenSSH
client tools (`ssh`, `sftp`, `ssh-keyscan`, `ssh-keygen`; package
`openssh-client` on Debian and Ubuntu, which the `plesk/plesk` Docker
image lacks). Mail restores use Plesk's Dovecot (2.3 or 2.4).

## Installing

Install `relical-<version>.zip` from Extensions > My Extensions > Upload
Extension, or with `plesk bin extension -i relical-<version>.zip`. The
installer prints each step. It:

1. Checks the bundled `relical` and `restic` against the package's
   `SHA256SUMS`, and stops if either is missing or differs.
2. Checks that the saved settings give a valid configuration, by the rules
   of the core it installs. Nothing on the server changes until checks 1
   and 2 pass.
3. When Plesk holds no settings for the extension but
   `/etc/relical/panel-settings.json` does (the extension was removed and
   is installed again), puts the settings back from that file first.
   Otherwise it writes the settings to that file (root, 0600), which stays
   when the extension is removed.
4. Copies a configuration written by release 0.2.x to
   `/etc/relical/config.json.pre-0.3.0` (0600), once, for a rollback.
5. Copies both binaries into `/usr/local/lib/relical/` under staging names,
   checks each copy, and only then renames both into place (root, 0755).
   A failed copy leaves the previous pair in place.
6. Creates `/etc/relical`, `/etc/relical/keys`, `/etc/relical/ssh`,
   `/var/lib/relical` and the email archive's directories
   `/etc/relical/keys/archive`, `/etc/relical/subscriptions`,
   `/etc/relical/domains`, `/var/lib/relical/archive`,
   `/var/lib/relical/archive/exempt`, `/var/lib/relical/locks` and
   `/var/lib/relical/panel` (root, 0700).
7. Generates the Storage Box key `/etc/relical/ssh/id_ed25519` if there is
   none yet, under a staging name renamed into place. Its public half goes
   into the Storage Box's `authorized_keys`.
8. Writes `/etc/relical/mysql.cnf` (0600) for the database dumps, and
   `/etc/relical/config.json` (0600) once the Storage Box destination is
   saved in the extension's settings.
9. Installs `relical-backup.service`, `relical-backup.timer`,
   `relical-check.service`, `relical-check.timer`,
   `relical-archive.service`, `relical-archive.timer`,
   `relical-escrow.service`, `relical-escrow.timer` and
   `relical-notify@.service` into `/etc/systemd/system/` and enables the
   four timers. While a backup job exists (a record in `/etc/relical/jobs`),
   it also installs `relical-jobs.service` and `relical-jobs.timer`, which
   runs `relical backup --due` every 15 minutes, and enables that timer;
   a server without a job gets neither. Saving the first job installs them
   too, and removing the extension removes them.

The nightly backup starts at the backup time in the settings (01:00 server
local time by default, within a random delay of up to 30 minutes) and
applies the retention policy afterwards. The weekly repository check runs on
Sunday, twelve hours after the backup time. Both run at the lowest CPU and
disk priority (`Nice=19`, `IOSchedulingClass=idle`), so the sites and mail
they back up come first. Until the destination is saved, both are skipped
rather than failed. A run is stopped after 20 hours, and a stop waits at
most 15 minutes.

The email archive run starts every hour at five past (within a random delay
of up to 5 minutes) and archives only the domains that are due; it is
stopped after 21 hours. The key escrow upload runs daily at 05:30 (within
15 minutes). Both run at the same low priority and are skipped while there
is no configuration.

When any of the four services fails, `relical-notify@.service` adds a line
to the run log, records the failure for the settings page and mails the
Plesk administrator. The same failures of the same service (the same
failed subscriptions, archives and critical entries in the report) are
mailed at most once in six hours; anything new, such as a new critical
entry, is mailed at once.

The default backup time is 01:00. Phase 1 builds used 02:30; on a server
where the backup time was never saved, an upgrade moves the timer to 01:00.
Save a backup time in the settings to keep another one.

If any step fails, the installer exits with an error that names the failed
step, the steps already completed and the steps not done. A saved setting
the new core would refuse (for example a Storage Box host with a trailing
dot, which 0.2.x accepted) stops it before anything changes, naming the
field. Running it again is safe, because every step checks what is already
there:

    plesk bin extension --exec relical post-install.php

## Upgrading

An upgrade runs the same steps. It replaces the binaries and units that
changed and rewrites the configuration from the settings. It never changes
the repository keys in `/etc/relical/keys`, the pinned host key in
`/etc/relical/ssh/known_hosts` or an existing SSH key.

### Upgrading from 0.2.x to 0.3.0

The upgrade keeps the old configuration as
`/etc/relical/config.json.pre-0.3.0`, adds the archive and escrow units
and the archive's directories, and changes what the plan item
`relical-mail` means: in 0.2.x it was "Mail backup (Relical)"; in 0.3.0 it
is "Email archiving and backup (Relical)" and switches email archiving on
for the main domain of every subscription whose plan carries it. What
happens to that mail's nightly backup depends on which subscriptions are
backed up. With every subscription backed up, the domain stays in the
nightly mail backup until the archive's first pass is complete, and goes
back into it whenever the archive stops (frozen, held, an open alarm, or
no success for twice its interval). With only the subscriptions whose
plan includes a Relical plan item backed up, the item no longer gives a
mail backup at all: the nightly mail backup of such a subscription ends
with the upgrade, before the archive's first pass is complete, and the
archive is that mail's only copy from then on. Nothing else is archived
until an administrator switches a domain on or a billing system enables
one.

1. Keep a copy of `/etc/relical/keys` away from the server, as always
   before an upgrade.
2. Write down every place that carries the plan item
   `urn:ext:relical:plan-item-sdk:relical-mail` (each service plan:
   `plesk bin service_plan --show-custom-plan-items <plan>`; each add-on
   plan; each subscription whose plan items were changed by hand). Each of
   these starts archiving its main domain within the hour after the
   upgrade, and the first pass copies all of its mail. Take the item off
   where that is not wanted yet; a rollback needs this list too. With
   only the subscriptions whose plan includes a Relical plan item backed
   up, taking the item off also leaves that subscription's mail with
   neither an archive nor a backup: set "Back up" to "Every
   subscription" first, or keep the item.
3. Install the package:

       plesk bin extension -i relical-0.3.0.zip

   or upload it on Extensions > My Extensions. The installer prints each
   step. A saved setting the new core refuses (a Storage Box host with a
   trailing dot or a label ending in `-`, a path with an `_archive` or
   `_escrow` component) stops it before anything changes, naming the
   field; correct it and install again.
4. Check that it took: `systemctl list-timers 'relical-*'` lists four
   timers (backup, check, archive, escrow);
   `/etc/relical/config.json.pre-0.3.0` exists; Extensions > Relical for
   Plesk shows the Email archiving section.
5. Set up key escrow before anyone uses copy and delete: make a key pair
   on your own computer (`relical escrow-keygen` or `age-keygen`), keep
   the secret identity in your password manager, paste the public key
   into "Escrow recipients", save, and click "Upload now". The page then
   shows the last verified upload.
6. Choose the email archiving defaults and what clients may change (see
   Email archiving), and switch archiving on where it is wanted.

### Rolling back to 0.2.2

Release 0.2.2's core refuses a 0.3.0 configuration and knows nothing of the
archive, so a rollback puts the old configuration back and stops the
archive timers. Removing the extension takes its plan item off the service
plans that carry it, so record those first:

1. Write down every place that carries the plan item
   `urn:ext:relical:plan-item-sdk:relical-mail`: each service plan
   (`plesk bin service_plan --show-custom-plan-items <plan>`), each add-on
   plan that carries it, and each subscription whose plan items were
   changed by hand and that carries it itself.
2. Stop the archive and escrow timers, which 0.2.2 does not know (left
   enabled, they would start a core without the `archive` command every
   hour):

       systemctl disable --now relical-archive.timer relical-escrow.timer

3. Install the 0.2.2 package over this one:

       plesk bin extension -i relical-0.2.2.zip

   This keeps the settings and the plan item. Only if Plesk refuses the
   lower version, remove the extension first
   (`plesk bin extension -u relical`), install 0.2.2, enter the settings
   again from `/etc/relical/panel-settings.json`, and put the plan item
   back everywhere step 1 found it: for a service plan
   `plesk bin service_plan --add-custom-plan-item <plan> -custom-plan-item-name urn:ext:relical:plan-item-sdk:relical-mail`,
   for a subscription
   `plesk bin subscription --add-custom-plan-item <subscription> -custom-plan-item-name urn:ext:relical:plan-item-sdk:relical-mail`,
   and for an add-on plan on its own page in Plesk. Without it, a later
   return to 0.3.0 finds those domains switched off and holds their
   archives.
4. Put the 0.2.x configuration back:

       cp /etc/relical/config.json.pre-0.3.0 /etc/relical/config.json

   then save the settings once in Extensions > Relical Backup (the name
   0.2.2 shows).
5. Remove the four units 0.2.2 does not install:

       rm /etc/systemd/system/relical-archive.service /etc/systemd/system/relical-archive.timer \
          /etc/systemd/system/relical-escrow.service /etc/systemd/system/relical-escrow.timer
       systemctl daemon-reload

What stays: the archive repositories under `_archive/` on the Storage Box
(0.2.2 never reads them), `/etc/relical/keys/archive`,
`/etc/relical/subscriptions`, `/etc/relical/domains` and
`/var/lib/relical/archive`. Mail that copy-and-delete removed from a
mailbox is only in its archive and cannot be restored through 0.2.2;
installing 0.3.0 again picks everything up from the same state. A plan
carrying the plan item means "Mail backup" again under 0.2.2.

## Removing

Removing the extension stops and disables the four timers, stops a backup,
check, archive run or escrow upload that is still running, and removes the
nine units and the two
binaries in `/usr/local/lib/relical/`. It deletes nothing else it did not
install: if other files are in that directory, the directory is kept and the
removal names them.

It keeps `/etc/relical` and `/var/lib/relical`, with the copy of the
settings in `/etc/relical/panel-settings.json`, from which installing the
extension again puts them back. The repository keys in
`/etc/relical/keys` are the only way to read the backups. Keep them, with a
copy away from the server, for as long as the backups matter. Reinstalling
the extension carries on with the same keys and repositories.

## Settings and status

Extensions > Relical for Plesk is for administrators only. It holds:

- At the top, when the last report has critical entries for email
  archiving (an open alarm, lost mail, a domain that two archives claim,
  an archive owner file that cannot be read), a red box "Email archiving
  needs attention" that lists them. Then the last successful backup, how
  many units failed or were skipped in the last report, and the last
  failed run.
- The settings: which subscriptions are backed up (every subscription, or
  those whose plan includes a Relical plan item: "Website and database
  backup" backs up the website files and databases, and "Email archiving
  and backup" switches email archiving on for the subscription's main
  domain, whose archive is then that mail's only copy: in this scope no
  subscription has a nightly mail backup, so mail is not backed up while
  its archive is stopped, nor once the item is taken off), the Storage
  Box host,
  SFTP port (23), user and path (`relical`), how many daily, weekly and
  monthly backups are kept, the backup time and an upload limit (20480
  KiB/s, 20 MiB/s, when left blank; 0 for none). Saving
  writes `/etc/relical/config.json`; a new backup time also updates the
  timers.
- Email archiving: the defaults for a subscription without settings of its
  own, what clients may change, the hold period, automatic purge and the
  escrow recipients (see Email archiving), and the key escrow: how many
  recipients, the last verified upload, the last run and "Upload now".
- The extension's public key, to add to the Storage Box's
  `authorized_keys`.
- Check connection: shows the fingerprint of the Storage Box's host key.
  "Trust this host key" pins it in `/etc/relical/ssh/known_hosts`, but only
  if the host still offers a key with that fingerprint, then tests the
  connection. Test connection opens an SFTP session with the extension's
  key and the pinned host key, lists the backup path and changes nothing.
- "Adopt repository" on a subscription whose repository key has no
  recorded owner (the core then refuses to back it up and names
  `relical adopt`): records the subscription as the owner, after a
  confirmation.
- The status of each subscription: the units backed up, the last success,
  the last error, the space used and, in the Archive column, its archived
  domains by state with their errors and warnings (and the key escrow's
  last run on the Plesk configuration's row). "Manage" opens the
  subscription's email archiving page. "Back up now" backs up one
  subscription and "Run everything now" backs up all of them and the Plesk
  configuration, in the background. Neither starts while another run is in
  progress.
- "Held email archives" opens the archives that no live domain uses any
  more (see Email archiving).
- The last report and the last 200 lines of `/var/lib/relical/relical.log`.
  The key, the status and the report come from one root call
  (`overview.php`), each core call cut off after a few seconds.
- Every save also re-installs the timers (only changed units are
  restarted). A blank path or backup time takes its default (`relical`,
  01:00).

Every privileged step runs as root through the extension's
`sbin/relical-root` with checked arguments; the panel itself never runs
the backup tools. Plesk installs it as
`/opt/psa/admin/sbin/modules/relical/relical-root` and lets the panel
start it as root through its `mod_wrapper` (the mechanism of
`pm_ApiCli::callSbin`). It runs only the extension's own scripts, by name.
`plesk bin extension --exec relical <script>` runs scripts as the panel
user, so each root script started that way hands itself to
`relical-root` with the same arguments: the commands in this README work
either way, and as root `relical-root <script>` runs one directly.

## Email archiving

### Which domains are archived

Archiving is switched on and off per mail domain. For each domain the
extension works out whether it is archived from four sources, the first
that applies deciding:

1. The administrator's switch on the subscription page: Off, or On.
2. The client's switch-off, where the provider lets clients switch a
   domain off.
3. The control interface (a billing system): ended, or enabled.
4. The plan item "Email archiving and backup (Relical)": it switches on
   the subscription's main domain only.

Further domains of a subscription are switched on by the administrator or
the control interface; a client can switch a domain off where allowed but
never switch one on. An archived domain is frozen while Plesk suspends or
disables its subscription (or the domain), while the administrator freezes
the subscription, or while the control interface freezes it: nothing is
copied or removed and clients cannot restore or change settings; backups
go on. Lifting a freeze lifts only its own source.

The switches are kept per domain GUID in `/etc/relical/domains/<guid>.json`,
so they go with the domain when Plesk moves it to another subscription of
the same customer, and its archive carries on. Moved to another customer,
the switches no longer apply ("switches set under another account") and
the archive is held until an administrator adopts it. When a plan item is
removed, the main domain resolves to off at the next inventory and its
archive is held; when the item comes back before a purge, archiving
resumes on the same archive.

### Settings

Three levels decide how an archived domain's subscription is archived:

- Global defaults (Extensions > Relical for Plesk, Email archiving):
  "Archive mail every" 24, 12 or 6 hours; the default mode, "Keep a copy
  and leave the mail in the mailboxes" or "Keep a copy and remove mail
  older than the age below from the mailboxes" (this needs at least one
  escrow recipient); "Age in days" (30 to 36,500); "Keep flagged messages
  in the mailboxes"; "Clients may change" (how often, copy and delete with
  the age, how many backup copies are kept, switching archiving off for a
  domain); the intervals clients may choose; the youngest age a client
  may choose (90 days by default); the most backup copies a client may
  keep; the hold period after archiving ends (365 days; 30 to 3,650);
  "Purge held archives automatically" (off; it deletes every archive whose
  hold period has ended, with all its mail); and the escrow recipients,
  one `age1...` public key per line. A secret key pasted there is refused
  and never stored. The settings are mirrored to
  `/etc/relical/panel-settings.json` on every save.
- The administrator's settings per subscription (the subscription page):
  an override of the mode, age, interval, flagged messages and backup
  copies kept (daily, weekly, monthly, latest), what the client may not
  change, and "Freeze archiving of every domain of this subscription".
- The client's choices (the client's Email archive settings page), where
  the provider allows them and within its limits. Copy and delete needs
  the client to tick that removed mail is then kept only in the archive. A
  client's value outside the limits is ignored, never adjusted, and the
  pages say which value is in force and why.

For each setting the client's value counts when it is allowed and valid,
else the administrator's override, else the global default; flagged
messages are the administrator's alone. Subscription settings are kept in
`/etc/relical/subscriptions/<subscription id>.json`. Every change takes
effect at the next archive run, within the hour. A change that makes
removal take more (copy and delete switched on, a younger age, flagged
messages no longer kept) waits 24 hours before anything more is removed;
the subscription page and the client's overview show what will be removed
and when.

### The subscription page

"Manage" in the status table opens a subscription's page:

- Domains: each domain with mail service, its switch (Automatic, On, Off),
  the sources that decide it and the result. "Save switches" writes them.
  Notes say when a domain's switches were set under another account, and
  when a held archive exists for an earlier domain of the same name (with
  its previous account).
- Settings: each setting in force, where it comes from (client,
  administrator, global default) and whether it is locked for the client;
  below it the administrator's overrides, locks and the freeze ("Save
  settings").
- Archives: per domain the archive's id and state, messages, archived and
  stored size, oldest and newest message, last run and next due time, how
  much is confirmed, what was removed in the last 24 hours, open alarms
  and each mailbox (deleted ones included). Its buttons:
  - "Archive now": runs the archive at once (`archive --domain`).
  - "Show what would be removed now": the removal dry run.
  - "Rebuild index (dry run first)", then "Rebuild index": rebuilds the
    archive's index from its repository; the real rebuild is offered only
    after its own finished dry run.
  - "Repair (dry run first)", then "Repair": for an integrity alarm; the
    dry run lists the messages in the damaged packs, those still in a
    mailbox and those that would be lost.
  - "Acknowledge" on each alarm, with a reason that is kept in the audit:
    removal from that archive runs again.
  - "Clean-up": removes the domain's mail received before a date (or older
    than a number of days) from every mailbox or one, in either mode. The
    first step is a dry run that shows what would be removed and what must
    be archived first; the run then needs the domain name typed and
    carries out exactly that dry run's plan (valid 24 hours).
  - "Restore archived mail": the restore page of the client, with every
    mailbox of the subscription and the option to ignore the target's
    quota.
  - While a removal waits for its grace period: "Cancel (set the mode back
    to copy)", which sets the mode to copy as the administrator's override
    for the whole subscription (and locks it when the client had chosen
    copy and delete).

Long jobs run in the background through `archive-job.php` and show a
status page; one archive job per subscription runs at a time. Every change
is recorded in `/var/lib/relical/panel/audit.jsonl` with the
administrator's login, an acknowledgement with its reason.

### Held email archives

"Held email archives" lists every held archive (archiving ended for its
domain, its domain moved to another customer, or it was retired by an
adoption) and every archive that shares one domain with another, with its
last domain, subscription, account, state, held since, purge due, size,
messages and whether it holds mail. The actions:

- "Restore into a mailbox": restores its mail into a new folder of any
  live mailbox; a mailbox of another customer needs the login of the
  archive's previous account typed (the account the list shows).
- "Adopt into a domain": gives the archive to a live domain: its own
  domain under a new customer, a domain whose current archive is empty, or
  one of several archives that claim a domain. The domain name is typed to
  confirm.
- "Purge (dry run first)", then "Purge": the dry run shows every guard
  (held past its hold period, not archived for any live domain, on the
  provider's destination, the repository is this archive's, nothing
  written since the hold began, no live domain with that name or owner
  account); the purge is offered only after its own finished dry run of
  the last hour, needs the old domain name typed and, when a live domain
  matches, a second tick. A purge deletes the archive at the Storage Box
  for good and is recorded in Plesk's Action Log.

A domain that lost its plan item but is still live has an empty "off"
source; switch it Off on its subscription page before its archive can be
purged.

### Notifications

When the archive run or the key escrow upload fails, `relical-notify@`
mails the Plesk administrator as for backups. A mailbox-level problem
(one mailbox that cannot be listed) is a warning in the run's result and a
report warning after three runs in a row, so one odd mailbox does not
mail every hour; a new critical entry is mailed at once.

## Restores for customers

A covered subscription has a "Backups" button on its page, for the customer
and for administrators. It lists the restore points of the subscription's
mail, website files and databases, and restores:

- mail of one mailbox (or one of its folders) into a new folder
  `Restored <date> <id>` in that mailbox;
- website files, one folder or everything, into a new folder
  `restored-<date>-<id>/` in the subscription's home directory, beside
  `httpdocs`, owned by the subscription's user and not served by the
  website;
- a database as `<database>.sql` in such a folder, to import with
  phpMyAdmin.

For one folder of a mailbox, the customer types its name in the "Only this
folder" field, as their mail program shows it (`INBOX`, `Sent`,
`Projekte.Übersicht`; names with umlauts, other scripts, `&` and spaces are
fine). Every folder comes back under its own name, and a restore that
brings back fewer messages than the backup holds for any folder fails,
names the folders that are short and removes the incomplete copy, so a
finished restore always holds everything it reports.

Folder names and paths that are not plain ASCII cross Plesk's
`mod_wrapper`, which refuses such arguments, encoded (`-b64:` and
base64url); the root scripts decode them and check them as before. Folder
names and paths may not hold control characters, line or paragraph
separators, or the bidirectional overrides and isolates that would make a
name show reversed in the records and logs. The
screens first ask `restore-run.php --check` whether a restore would start,
so a restore that the root helper refuses shows an error at once instead
of a status page that waits for a restore that never began.

A subscription without web hosting (a mail-only customer) is backed up for
mail and for any databases Plesk still lists for it (Plesk keeps them when
web hosting is switched off). Its restore page offers mail only: it has no
home directory to restore website files or databases into, and those
screens say so.

Nothing live is overwritten. A restore runs in the background
(`restore-run.php`, one at a time per subscription and two at a time on the
server) and a status page shows
where the copy is when it has finished; its record is kept for 30 days in
the extension's var directory (`restores/`, root only). A customer only
ever reaches their own subscription, and never the Plesk configuration;
one whose plan does not include Relical sees a page that says so. A
customer cannot start a files or database restore while five `restored-*`
copies are in the home directory, nor more than three of them in 24 hours
for one subscription (administrators are exempt from both). The nightly files backup leaves those
`restored-*` copies out (beside `logs/`, `statistics/logs/`, `tmp/` and
`.cagefs/`), so a restored copy is not backed up again. The screens' answers about restore points,
mailboxes and folders are reused for five minutes, only one read of a
subscription's backups runs at a time and at most four on the server, so
reloading the page cannot tie up the Storage Box's connections (`cache-clear.php [<subscription>]` forgets
them at once). The permission "Restore from Relical backups"
(`relical_restore`, on by default) on the Permissions tab of a plan or
subscription switches the screens off for it.

## Email archive for customers

A subscription with a domain whose email archive is active or frozen shows
a second button, "Email archive", on its domain card (`ArchiveController`).
It opens an overview of each archived domain (messages, size, oldest and
newest message, the last run, and each mailbox, deleted ones included); a
frozen archive shows only that it is not available at the moment. From
there the client restores archived mail into a new folder of any live
mailbox of the subscription (everything archived, one folder, or a mailbox
as it was after one run, optionally between two received dates), and,
where the settings allow it, chooses how often mail is archived, whether
mail older than an age is removed from the mailboxes (with a tick that it
is then kept only in the archive, and a dry run of what would be removed),
how many backup copies to keep (with website backups only), and switches
archiving off for a domain. Settings the provider locked or did not allow
read "Set by your provider".

Which domains are archived comes from the core's usage document (no
inventory run); the screens act on the viewer's own subscription only and
send the root scripts nothing but identifiers (domain, mailbox number,
folder GUID, run id, dates as unix seconds and a live mailbox of the
subscription). `restore-run.php` checks as root that the archive's domain
and the target's domain belong to the subscription, and allows customers
three restores from the archive per subscription in 24 hours, apart from
the files and database restores (refusals before anything was restored do
not count; administrators are exempt and may also ignore the mailbox's
quota). The permissions "Email archive" (`relical_archive`) and "Email
archive settings" (`relical_archive_settings`), both on by default on the
Permissions tab, switch the pages and the settings off; the settings
permission is checked again as root when they are saved. While an archive
of the subscription is frozen (by the administrator, the billing interface
or a suspension in Plesk), the settings page shows only that the archive
is not available, and `subscription-settings.php` refuses the client's
changes as root, whoever makes them; `restore-run.php` refuses restores
from the archive as root in the same case, administrators' included, and
the administrator's freeze closes the overview and the restore page at
once, before the next archive run. Customers may start six removal dry
runs per subscription per hour (`archive-job.php` counts them as root;
administrators are exempt).

## The control interface

A billing system (Relical for WHMCS, or any other) reads usage and
switches archiving through Plesk's own XML API: `POST
https://<panel>:8443/enterprise/control/agent.php`, authenticated as a
Plesk administrator, with `HTTP_AUTH_LOGIN` and `HTTP_AUTH_PASSWD` or a
secret key bound to the caller's address (`plesk bin secret_key --create
-ip-address <caller ip>`). The extension's `ApiRpc` hook refuses anyone
who is not an administrator ("Permission denied", 1006). A request is

    <packet><extension><call><relical><OPERATION>flat fields</OPERATION></relical></call></extension></packet>

and the answer is one JSON document in
`<relical><OPERATION><json>...</json></OPERATION></relical>`. Business
errors are JSON (`"ok": false, "error": {"code", "message"}`).

| Operation | Does |
|---|---|
| `info` | the interface version, the extension version, the server and the operations |
| `subscription-get` | a subscription's status, account and every domain with its archiving state |
| `archive-get` | one domain's archiving: state, sources, sizes, last run, a held archive of the same domain |
| `archive-enable` | switches archiving on for a domain; a held archive of the same domain resumes |
| `archive-freeze`, `archive-unfreeze` | sets or lifts the control interface's own freeze |
| `archive-end` | ends archiving; the archive is held as usual, nothing is deleted |
| `usage` | the usage document, for the server, a subscription or a domain |

A subscription is named by `subscription_id`, `subscription_name` or both,
a domain by `domain_id`, `domain_name` or both; `request_id` is optional
and recorded. Every change is idempotent (repeated in the same state it
answers `"changed": false`), and an administrator's switch On or Off
decides over it (`"overridden": true`). Nothing in this interface deletes
an archive or removes mail. A domain moved to another subscription of the
same customer is still found when both its id and name are sent
(`moved_from`); moved to another customer, the answer is `moved`. The
exact fields and answers are in
[docs/contract/0.3.0.md](../../docs/contract/0.3.0.md), section 7b.

The hook only passes the call on: the root script `control.php` checks and
answers it, and records every call, refusals included, in
`/var/lib/relical/panel/audit.jsonl` (calls refused for not being an
administrator in `audit-denied.jsonl`, with no values). Changes also go to
Plesk's Action Log. On the server the same operations run as

    plesk bin extension --exec relical control.php <op> [--subscription-id N] [--subscription-name D] [--domain-id N] [--domain-name D] [--request-id R]

The usage document itself is `/var/lib/relical/usage.json` (root only),
written by the core after every archive run;
`plesk bin extension --exec relical usage.php [<subscription id> [<domain id>]]`
prints it, filtered as the `usage` operation filters it.

## Building

From the repository root, with Go, zip and the pinned tools (`make tools`):

    build/build-panel.sh plesk 0.4.0

This writes `dist/relical-0.4.0.zip` and `dist/relical.zip`. The version
must match `meta.xml`. The package is built from the committed tree only:
the core is compiled from the same commit, restic is extracted from the
release archive pinned in `tools/SHA256SUMS.pinned`, and both checksums go
into `plib/bin/SHA256SUMS`.

## Developing

    composer install
    composer test
