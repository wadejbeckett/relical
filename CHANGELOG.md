# Changelog

All notable changes to Relical. Versions follow [Semantic Versioning](https://semver.org/).

## 0.3.0 (unreleased)

### Fixed

- A mail restore holds the target mailbox's lock (`<state_dir>/locks/mbox-<first 16 hex digits of sha256(login)>.lock`) from before its check that the target folder is new until the import is checked, or the incomplete folder removed. Two restores into one mailbox now run one after the other; before, both could find the target new and import into the same folder, and a failing one removed the other's mail with its own. A restore waits up to 2 minutes for another holder, then stops with "mailbox LOGIN is busy: ...; nothing was restored, try again in a few minutes" before anything is read from the backup.

## 0.2.2 (unreleased)

### Fixed

- The panel's configuration backup (`panel-config`) gets 3 hours instead of 30 minutes. Plesk's configuration backup works through every subscription in turn, and on a server with several hundred subscriptions it can run for close to half an hour, so a slower night would have ended it at the limit and failed the unit. The limit is only there to end a command that hangs; a command that does hang now delays retention, and the weekly check waiting for the run to end, by up to 3 hours instead of 30 minutes.

## 0.2.1 (unreleased)

A fix for Plesk servers with subscriptions that have no web hosting, and for mail restores of folders whose names are not plain ASCII.

### Fixed

- Mail restores keep folders whose names are not plain ASCII. On Dovecot 2.4 with `mailbox_list_utf8 = yes` (Plesk's), `doveadm import` from the staged copy left every such folder out and exited 0, so a whole-mailbox restore reported fewer messages as success and a single-folder restore failed with "doveadm import reported success but no folder exists". The core now asks Dovecot once per restore (`doveadm config -h mailbox_list_utf8`) and passes `-p mailbox_list_utf8=yes`, before `--`, only when the answer is exactly `yes`; Dovecot 2.3 answers with an empty line and gets no `-p`, which it refuses. A restore stops before anything is restored when Dovecot cannot be asked.
- A mail restore checks what arrived, folder by folder: before the import it counts the messages in `cur/` and `new/` of every staged folder, and afterwards it compares them with `doveadm -f tab mailbox status messages`. Any short folder fails the restore with "the restore of LOGIN brought back fewer messages than snapshot S holds: "FOLDER" N of M, ...", and the incomplete folder is removed.
- The check after the import asks Dovecot for `TARGET*` and takes the hierarchy separator from its answer, so a namespace with an empty prefix and `separator = /` is checked correctly; a separator worked out from `mail_folder_prefix` alone made every restore there fail as short.
- A mail restore is refused before the import when two staged folder directories map to one folder name, which Dovecot would bring back only once (a raw UTF-8 `.Träger` beside `.Tr&AOQ-ger` on a store that is not UTF-8, or a `.INBOX` beside the Maildir's own INBOX): "snapshot S of LOGIN holds two folders that Dovecot names "FOLDER" (directories ...); nothing was restored". A single-folder restore is refused only for that folder. Modified UTF-7 that Dovecot does not decode (a base64 run that encodes printable ASCII, or two runs side by side) is no longer decoded either.
- A mail restore refuses a snapshot that holds the Maildir itself as a symlink, before the staged copy is read or pruned as root: "mailbox LOGIN in snapshot S is not a directory but a symlink; nothing was restored".
- A message held twice in the staged copy (two file names that differ only in the flags, from a backup taken while Dovecot renamed the file) is kept once, the copy in `cur/` with the most flags, so Dovecot no longer renames one and leaves it out of the import.
- A folder restore of a folder without messages, or a restore of a mailbox without any, stops with "... holds no messages; nothing to restore" before the import.
- `make e2e` makes folders with names that are not ASCII (one nested), with `&` and with a space through Dovecot 2.3, and checks a whole-mailbox restore and two single-folder restores by exact folder names and counts.

### Changed

- `sys_user`, `uid`, `gid` and `home` are required only when `features` contains `files`. A subscription without a webspace can now have `db`: a dump needs neither, and a database restore of such a subscription is refused ("nowhere to restore to") because there is no home to write it into.
- `ls` of a files snapshot of a subscription that has no `home` in the inventory (its web hosting was switched off after the snapshot) lists from the one path the snapshot was taken of, when that is `<files root>/<name>`; before, it listed a relative path and found nothing.
- An adapter's `skipped` entry with `"invalid": true` is a failure, like an entry validation refuses: an `--all` run lists it as a failed result and exits `1`, and `report` has a failed row (unit `inventory`) for it. The result's error ends with "; left out of this run" when the subscription is not in the inventory, and with "; the rest of the subscription is in this run" when it is (an adapter marking only its website files). Without the flag a skipped entry stays informational.

### Plesk extension (`panels/plesk/`)

- The inventory no longer fails with "Site without PhysicalHosting cannot be Webspace" on a server with a subscription that has no web hosting (hosting type "none" or forwarding, such as a mail-only customer). Plesk throws that from `pm_Domain::getHomePath()` and `getSysUserLogin()` for such a subscription; both are now read only when `hasHosting()` is true, and the subscription is backed up for mail and for any databases Plesk still lists for it (Plesk keeps them when web hosting is switched off).
- A hosted subscription whose website files cannot be backed up (its system user, uid, gid or home is not usable) is listed under `skipped` as a failure (`"invalid": true`), so each nightly run reports it; its mail and databases are still backed up.
- A subscription that Plesk cannot report (`pm_Domain` throws for its id, name, hosting or plan items) is left out of the inventory and listed under `skipped` with what could not be read, Plesk's message and `"invalid": true`, so each nightly run fails for it (exit `1`, a failure notice, a failed row in the report) until Plesk reports it again, and every other subscription is still backed up. The inventory still fails when not one subscription can be read. When only its system user or home cannot be read, the subscription stays in the inventory for mail and databases, and its website files are listed as such a failure only when its coverage includes them: with scope `plan-items`, a plan without `relical-web` gives no failure.
- The restore screens of a subscription without web hosting offer mail only, for customers and administrators: the restore page says there is no web hosting, and the website files and database screens show a page that says there is no home directory to restore into, instead of starting a restore the core refuses. Both say that the earlier website and database backups are kept and can be restored once web hosting is switched back on.
- `run.sh` step 9 switches web hosting off for the test subscription and checks the inventory, a mail and database backup, a listing of an earlier files snapshot, a mail restore, refused files and database restores and the restore screens without it.
- Folder names and paths that are not plain ASCII reach the root scripts. Plesk's `mod_wrapper`, which runs `sbin/relical-root` for the panel user, refuses any argument holding a byte that is not printable ASCII, so a single-folder mail restore of such a folder never started (the customer saw "running" and then "No restore with this reference was found"), and the same held for a website path or browsed folder with such a name. `Command::rootArgv()` and `ScriptIO::runAsRoot()` now send each such argument as `-b64:` and its bytes in base64url (`RootArgs`); `cli.php`, `restore-run.php` and `restore-read.php` decode it before `Command` validates the decoded value in full. An encoded value must be canonical base64url of valid UTF-8 that is not plain ASCII, without control characters and at most 4096 bytes.
- The screens ask `restore-run.php --check <id> ...` through `relical-root` whether a restore would start before they start it detached, so a refused start shows an error at once (the server's words for an administrator, a plain sentence for a customer) instead of a status page that waits for a restore that never began.
- Customers read the core's new mail restore errors (a short folder whose incomplete copy was removed, a folder or mailbox without messages) as they are; when removing the incomplete copy failed too, they get the generic sentence.
- `Command::folder()` and `Command::path()` also refuse the line and paragraph separators (U+2028, U+2029) and the bidirectional embeddings, overrides and isolates (U+202A to U+202E, U+2066 to U+2069), raw or decoded, so a name cannot show reversed in records, logs and errors; other format characters (right-to-left marks, emoji joiners) stay allowed.
- `run.sh` steps 2 and 6 make folders with names that are not ASCII (one nested), with `&`, with a space and a literal `Tr&AOQ-ger` through Dovecot, check the whole-mailbox restore by exact folder names and counts, restore `INBOX.Träger` alone through `relical-root` as the panel user and `INBOX.Projekte.Übersicht` through the web form, and browse and restore a website file with a non-ASCII name through `relical-root` and through the files screens. Step 7 makes `relical-root` refuse a customer's start and checks that the mail form goes back to the index with the error and writes no record.

## 0.2.0 (unreleased)

Phase 2: full backup per hosting subscription, and the core the Plesk extension calls.

### Added

- Configuration version 2 with an inventory of subscriptions, given statically or by a panel adapter's `inventory_command` (run as root with `PATH` only, 60-second timeout, 16 MiB output cap), validated against the configured file and mail roots.
- One restic repository and key per subscription, named by the subscription; the repository string must contain `{subscription}`.
- Repository owners: the inventory's `id` is recorded next to each key, and a repository recorded as another id's is refused. `adopt --subscription S` records the id of an existing repository that has a key but no owner file.
- Units per subscription: `mail`, `files` (with `file_excludes`, `--one-file-system`, `--exclude-caches`) and `db` (MySQL dumps streamed into restic, one snapshot per database), chosen by the subscription's `features`.
- `panel-config`: the panel's own configuration backup, run by `server.config_command` into the `_server` repository, encrypted with that repository's key by default.
- Restores of files and database dumps into a new `restored-<date>-<id>/` folder in the webspace, and of the panel configuration into a root-only file; nothing live is overwritten.
- `ls` to list one level of a snapshot, and `snapshots --unit`.
- `report`: the nightly summary from the state file (counts, stored bytes, a row per subscription and unit, the inventory's renames and warnings for stale backups and checks and for subscriptions no longer in the inventory). It never runs restic, and an inventory that cannot be loaded is a warning.
- The run log, `<state_dir>/relical.log`: one JSON line per result of `backup`, `forget`, `check`, `adopt` and `restore`, plus start and end lines; repository passwords and secret destination variables redacted; rotated at 10 MiB to `relical.log.1`.
- `sftp_args` for `sftp:` destinations (passed as `-o sftp.args=`), and a Hetzner Storage Box example in the README.
- `prune: remote` reports the exact `restic forget` command the destination host must run, with credentials redacted.
- `forget` and `check` report a repository not yet created as a note rather than a failure, and fail on a lost key.
- File and database restores build the finished `restored-<date>-<id>` folder in root-only staging, `<files root>/.relical/`, and move it into the webspace with one `renameat2(RENAME_NOREPLACE)`, so a customer cannot swap the folder for another directory while it is filled; the fallback for another file system or an old kernel accepts only the empty, root-owned 0700 directory it made.
- Restores clear set-user-id and set-group-id bits and leave out device nodes, fifos and sockets, listing them as `dropped` in the result (a Plesk chroot webspace has some under `dev/`).
- File and database restores refuse to start without room on the webspace's file system for the estimated size plus 10% plus a reserve of 5% of the file system (at least 10 GiB), and without the free inodes for it; block counts use the fragment size (`f_frsize`). Disk quotas are not checked. Mail restores check both the staging file system (`<state_dir>/restore`) and the mailbox's, and need room for both copies when those are one file system.
- Staging left by a killed restore is removed after 24 hours, by the next restore or `backup --all`; a running restore holds a `flock` on its staging directory, which is never removed while it is held.
- Every `sftp:` destination gets `-o ConnectTimeout=30 -o ServerAliveInterval=30 -o ServerAliveCountMax=4 -o BatchMode=yes` unless its `sftp_args` set those options, so a destination that accepts the connection and never answers cannot hang the run.
- A `mail` backup of a subscription without mailboxes is OK with the note "no mailboxes" instead of failing every night.
- A subscription whose inventory entry is invalid, or that conflicts with another (both are left out), is listed under `skipped` with `"invalid": true` and its reasons instead of failing the whole inventory; `--all` runs report it as a failed result and exit 1, and `report` gives it a failed `inventory` row. Only `server` errors and malformed output stay fatal.
- Exit code `4` for a run stopped by SIGINT or SIGTERM; the systemd units list it in `SuccessExitStatus=`, so `systemctl stop` or a reboot is not a failure and sends no notice.
- `report` lists the inventory's `skipped` subscriptions (`skipped: [{"name", "reason"}]`), and `--all` runs write them to the run log (`"event": "skipped"`). The count of rows skipped for an unsupported database type moves from `skipped` to `skipped_rows`.
- System user names may contain `.` (Plesk allows `john.smith`), still never as the first character.
- `server_id` is passed as `--host` on `backup` only; `RESTIC_HOST` is no longer set, since restic 0.17 also takes it as the host filter of `snapshots`, `forget` and restores, which hid (and never pruned) the snapshots of an earlier `server_id`.
- `backup`, `forget` and `check` record each subscription's results in `state.json` and the run log as soon as they are known, not only when the run ends.
- Mail restores pass `--` before doveadm's positional arguments (`import`, `mailbox delete`, `mailbox status`), refuse a `--folder` that is not in the restored copy with a clear error before importing, and glob-escape the mailbox path in restic's `--include`.
- `snapshots`, `ls`, restores, `dump` and `stats` wait up to 2 minutes for a repository lock (`--retry-lock 2m`), and restic's exit 11 reads "the backup is being checked or pruned, try again in a few minutes". `check --all` waits up to 2 hours for Relical's run lock instead of failing at once. Retention still prunes every night.
- `report` warns about each unit the inventory covers that has never been backed up, and leaves out the rows of units it no longer covers (a dropped database, a removed subscription): those are reported once, within 48 hours of their last backup, as "no longer backed up", instead of a stale-backup warning every day.
- A files or database restore refused because a root-owned partial folder from an interrupted restore on the fallback path is in the way says to ask the server's administrator to remove it.
- As root, `config.json` must be owned by root. `config_command`'s stderr in an error has the `_server` key replaced by `***`. The mail backup passes `--group-by host,tags`, so a new or removed mailbox does not make restic read all the subscription's mail again. restic runs with `TMPDIR=<state_dir>/tmp`.
- In `--all` runs, a destination that three subscriptions in a row could not connect to is given up on: the rest fail at once with "destination NAME unreachable; not tried". `relical-backup.service` has `TimeoutStartSec=20h` as a last resort.

### Changed

- The systemd units run `/usr/local/lib/relical/relical`, at `Nice=19` and `IOSchedulingClass=idle`; the weekly check runs on Sunday at 03:00.
- `backup --all` applies retention itself at the end (`--no-forget` skips it, and an interrupted run or one restricted with `--unit` never runs it). `relical-backup.service` no longer runs `forget --all` through `ExecStopPost=`, which made a stop or a reboot during the backup wait for a prune of every repository; its stop timeout is 15 minutes instead of infinity.
- `relical-check.service` passes `--read-data-subset 5%%`, since a bare `%` in a unit file is a specifier.
- `restic_bin`, `doveadm_bin` and `mysqldump_bin` must be clean absolute paths when given.
- Database names must start with a letter, a digit or `_`, and `mysqldump` gets `--` before the name.
- Repository URLs are redacted from `://` to the last `@` (`***`), whatever the user information holds.
- `restored-*` is among the default `file_excludes`.
- Mail restores pass `doveadm import` a plain `maildir:<path>` source, which Dovecot 2.4 (Plesk 18.0.81) requires, and put the new folder after `mail_folder_prefix` (`INBOX.` on Plesk, whose Dovecot refuses a top-level folder); a `--folder` given with that prefix is found in the restored copy without it.
- The version is set at build time by the Makefile (`VERSION`, default 0.2.0); a build without it reports `0.2.0-dev`.

### Plesk extension (`panels/plesk/`)

- Tested in the official `plesk/plesk` Docker image (Plesk 18.0.81.4, Ubuntu 24.04, Dovecot 2.4.5) by `panels/plesk/tests/docker/run.sh`; results in `panels/plesk/tests/docker/TEST-PLAN.md`.
- Root work runs through the package's `sbin/relical-root` and Plesk's `mod_wrapper`, not `plesk bin extension --exec`, which runs scripts as the panel user; root scripts started as the panel user (the install hooks included) hand themselves over to it.
- Saving the settings reloads systemd again (the steps were collected in a memory stream that `proc_open` could not pass to `systemctl`).
- Redirects no longer repeat the extension's base URL.
- `restored-*` is excluded from the files backup, as in the core.
- The backup and check services run at `Nice=19` and `IOSchedulingClass=idle`.
- A subdomain without mail service is not reported as skipped in the inventory.
- The configuration sets `mail_folder_prefix` to `INBOX.`; the status page names the restored mail folder without it.

### Removed

- Configuration version 1 (`domains` and `{domain}` repositories) is refused; there is no automatic migration.

## 0.1.0 (not released)

Phase 1: mail backup per domain with restic and restore of a mailbox or folder into a new IMAP folder through `doveadm import`; systemd units for a nightly backup and a weekly check.
