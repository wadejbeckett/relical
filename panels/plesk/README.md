# Relical Backup for Plesk

Relical Backup is a Plesk extension. It backs up each subscription's mail,
website files and databases, and the Plesk configuration, into encrypted
restic repositories on an SFTP Storage Box, and restores them beside the
live data without overwriting it. The extension bundles the `relical` core
and a pinned restic release, so the server needs nothing else.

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
   four timers.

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

The upgrade from 0.2.x to 0.3.0 keeps the old configuration as
`/etc/relical/config.json.pre-0.3.0` and adds the archive and escrow
units and the archive's directories. Nothing is
archived until a service plan carries the email archive item, an
administrator switches a domain on, or a billing system enables one.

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

   then save the settings once in Extensions > Relical Backup.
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

Extensions > Relical Backup is for administrators only. It holds:

- At the top: the last successful backup, how many units failed or were
  skipped in the last report, and the last failed run.
- The settings: which subscriptions are backed up (every subscription, or
  those whose plan includes a Relical plan item: "Website and database
  backup" backs up the website files and databases, and "Email archiving
  and backup" switches email archiving on for the subscription's main
  domain, whose archive is that mail's backup), the Storage Box host,
  SFTP port (23), user and path (`relical`), how many daily, weekly and
  monthly backups are kept, the backup time and an upload limit (20480
  KiB/s, 20 MiB/s, when left blank; 0 for none). Saving
  writes `/etc/relical/config.json`; a new backup time also updates the
  timers.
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
  the last error and the space used. "Back up now" backs up one
  subscription and "Run everything now" backs up all of them and the Plesk
  configuration, in the background. Neither starts while another run is in
  progress.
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

## Building

From the repository root, with Go, zip and the pinned tools (`make tools`):

    build/build-panel.sh plesk 0.3.0

This writes `dist/relical-0.3.0.zip` and `dist/relical.zip`. The version
must match `meta.xml`. The package is built from the committed tree only:
the core is compiled from the same commit, restic is extracted from the
release archive pinned in `tools/SHA256SUMS.pinned`, and both checksums go
into `plib/bin/SHA256SUMS`.

## Developing

    composer install
    composer test
