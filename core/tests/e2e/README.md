# End-to-end tests on a real Dovecot

Each test builds `relical` from the tree, copies it and the pinned restic
into a throwaway Debian 12 container with Dovecot 2.3 (Plesk's layout:
`/var/qmail/mailnames/<domain>/<mailbox>/Maildir`, the `INBOX.` namespace
with `.` as separator) and runs a script inside it. Nothing is published:
the container's Dovecot listens on no port, the destination is a local
directory, and the container is removed when the run ends.

| Make target | Host script | Inside | Prints on success |
|---|---|---|---|
| `make e2e` | `restore-dovecot.sh` | `inside.sh` (and `dovecot-forms.sh`) | `E2E PASS` |
| `make e2e-archive` | `archive-dovecot.sh` | `archive-inside.sh` | `E2E ARCHIVE A PASS`, then `E2E ARCHIVE B PASS` |

Both need Docker and the image `debian:12`, and install their Debian
packages with apt inside the container. On a host whose containers have
no egress of their own, pass the host network for apt:

```sh
RELICAL_RESTIC=$PWD/.tools/restic RELICAL_DOCKER_ARGS='--network host' make e2e-archive
```

`archive-dovecot.sh` names its container `relical-e2e-archive-<pid>`, or
`RELICAL_E2E_NAME` when that is set.

## `make e2e`: backup and restore (0.2.x)

Backs up a subscription's mail, files, a MariaDB database and a stand-in
for the panel configuration, then restores each next to the live data,
including mail folders whose names are not ASCII. It also runs
`dovecot-forms.sh`, which pins the exact `doveadm` forms the archive
pipeline uses (contract, "Pinned Dovecot behaviour").

## `make e2e-archive`: email archiving, part A (no removal)

Plan section 9.3, part A (task C18). Copy mode only: no step removes
mail, and the test fails if Relical ever runs `doveadm expunge`. Every
`doveadm` call Relical makes goes through a wrapper that logs it
(`/var/log/relical-doveadm.log` in the container), so the test can say
what Relical asked Dovecot to do.

Setup: mailboxes `alice@example.test` and `bob@example.test`, the maildir
quota plugin with a 1 GiB rule (so `maildirsize` exists), folders INBOX,
Sent, Work, Work.Projects, `My Folder`, `Träger`, `R&D`, `-dash`, a
0.2.0 restore folder `Restored 2026-01-01 deadbeef` and a user folder
`Restored furniture invoices`; messages received 2, 400, 800 and 900
days ago (the file's mtime), flagged ones, one in `new/`, one content in
two folders and two mailboxes, a 3 MB message. The inventory comes from
`inventory_command` (a JSON file) with the domain archived in copy mode;
the destination is `/srv/repo/{subscription}` with archive repositories
at `/srv/repo/_archive/{archive}` and escrow below `/srv/repo/_escrow/`.
The escrow identity is made by `relical escrow-keygen`.

| Step | What is checked |
|---|---|
| A1 first copy | `archive --due` creates the archive and copies every message (34 instances, 32 contents) with one content snapshot; the live message files (names and bytes) and `doveadm search ALL` are unchanged; Relical ran no `doveadm` command that changes mail; every content dumped straight from restic hashes to its name, and the names are exactly the SHA-256 of the live messages; the 3 MB message is whole; the new key was escrowed and the bundle decrypts to the keys directory |
| A2 second run | nothing added, nothing uploaded, no new snapshot |
| A3 a flag change and a move | Dovecot keeps the moved message's GUID under a new file name; the run records one new instance and one gone, uploads no content, and writes one events snapshot whose manifest has exactly one flags line, one gone line and one add line with the moved message's GUID |
| A4 a lost `dovecot-uidlist` | after a client's reads give the folder a new GUID, the run records its three messages again under it and the old instances gone, with no upload; `archive-points` lists both folder GUIDs |
| A5 restores | everything (each content once, in its newest folder, with its last flags), bob's `Träger` by folder GUID, alice's `R&D` by folder GUID, alice as after the first run (every folder as made), a received-date range, and bob's whole mailbox into alice after bob's Maildir is deleted; each folder's count is compared with Dovecot's status and with the result's `folders`; the same restore again is refused and creates nothing; the next run archives the 70 restored messages with no upload |
| A6 the 0.2.x mail restore | `restore --folder` of `INBOX.Träger` and `INBOX.R&D` from the mail backup taken before archiving began, with their counts; no import passes `-p` on Dovecot 2.3 |
| A7 state directory deleted | `rm -rf /var/lib/relical`, then `archive-rebuild` (dry run, then real): the rebuilt index has the lost one's counts, mailboxes and `archive-points`; the next run confirms the 32 contents again and uploads nothing |
| A8 backups and forget | `backup --all` and `forget --all` three times leave the archive repository's snapshots, packs and config id unchanged |
| A9 ssh argument lists | with a `/root/.ssh/config` of `Host *` / `IdentityFile /x` / `ProxyCommand false` (which plain `ssh -G` is shown to read), every argument list Relical gives ssh (the backup repository through restic, the archive repository through restic, the escrow batch through the real `sftp`) starts with `-F /dev/null` and, read by `ssh -G`, offers only the destination's key and no proxy; a stand-in `ssh` records the lists and connects nowhere |
| A10 a change of `server_id` | the next run archives a new message with no alarm; the owner file's `hosts` names both ids; the newest snapshot carries the new one |
| A11 escrow | `relical escrow` uploads a verified bundle for the new `server_id`; `escrow-decrypt` gives exactly the keys directory and refuses an output directory that is not empty |

## `make e2e-archive`, part B: removal

Plan section 9.3, part B (task C23). It runs after part A in the same
container, on the same mail, with the domain switched to copy and delete
(minimum age 365 days, keep flagged) and `removal_grace_hours` 1. The
present is moved past the grace with `RELICAL_TEST_ENV=1
RELICAL_TEST_NOW` (two hours after the switch); the clock check of
removal still reads the real clock. bob gets a mailbox again with old
mail, a flagged message and a content alice holds too.

What removal must take is worked out from Dovecot's own answer
(`doveadm fetch` of every message: folder, GUID, flags, received date,
size, subject, folder GUID, UID): received before the cut-off, not
flagged, outside the folders Relical's restores made (their generated
names). Each step compares that list, message by message, with what
went from Dovecot.

Two wrappers stand in for `doveadm` and restic. They log every call
(`doveadm`'s standard error too) and act only when a step arms them, and
only on the `relical` process that called them: the `doveadm` one can
hold an expunge until the step lets it go, or kill `relical` right
before or right after the expunge; the restic one can send `relical`
SIGTERM or SIGKILL at a given restic command.

| Step | What is checked |
|---|---|
| B1 grace | the first copy-and-delete run only counts: `removal.state` `grace`, due an hour after the switch, `candidates` the old mail; `archive-status` shows the grace; half an hour later still the same grace; nothing is expunged; the removal dry run at the moved clock counts the old mail per mailbox |
| B2 cap | with `removal_cap_messages` 3 and `removal_cap_percent` 1, one run removes 3 messages of each mailbox, all old mail of the list, none newer than one it left; `capped` and `removed_bytes` match; `maildirsize` falls by exactly the removed sizes and messages, and `doveadm quota get` agrees with it |
| B3 removal under load | an IMAP session (`doveadm exec imap`) holds alice's INBOX open; a loop delivers to alice and flags and unflags a message all through the run; the first expunge is held while a message it names is flagged and an old message that was never archived arrives in the folder that expunge is for and gets a UID above the held one. Exactly the old unflagged mail outside restore folders goes, except the message flagged in the window; everything that arrived is there, the old message in that folder, and the run reports no warning (the mailbox was not stopped); the generated-name folder `Restored 2026-01-01 deadbeef` keeps its message and the user's `Restored furniture invoices` loses its old mail; flagged old mail stays; the IMAP session sees one EXPUNGE per INBOX message removed and no error |
| B4 SIGTERM during the upload | a 48 MB message makes the upload span several restic packs; restic starts, and `relical` gets SIGTERM once restic has written a pack to the repository's `data/`: the run exits 4, says the upload was cancelled, removes nothing and asks for no expunge; the repository holds new packs and no new content snapshot; the next run removes the new old mail (the 48 MB message too) and the message that arrived in B3's window, now archived |
| B5 SIGKILL during the confirmation | killed at the read-back of the batch it just uploaded: nothing removed, one pending batch; the next run confirms it and removes; every content in the repository hashes to its name and holds the removed messages |
| B6 SIGKILL at the expunge | killed after the removal journal and before the expunge: nothing went, and the next run removes the two messages, counted once; killed right after the expunge: the two went, nothing was recorded, and the next run records them once (a `gone` line with the reason `removed`) and removes nothing else |
| B7 clean-up | mail of 330 days that removal keeps; the clean-up dry run (before 300 days ago) plans it, one message to archive first, and counts the flagged mail kept; a clean-up confirmed with another name is refused; the run removes exactly the planned messages, not one that arrived after the dry run and not the flagged one; the same plan again removes nothing |
| B8 rolled-back destination | the archive repository copied aside, two runs removing four messages, the copy put back: the next run fails with one `repository-rollback` alarm whose list names exactly the four messages; nothing is removed until `archive-ack`, then the waiting message is |
| B9 records and restores | every removed message is recorded in the repository exactly once (a `removal` line, or B6's `gone` line), but the four whose records went with the rollback; `archive-status` counts every removal; a restore of everything of each mailbox brings back every removed message except those four, which it names as not restored by their contents; no `doveadm` command printed `Error:`, and the Dovecot daemon's log (`log_path = /var/log/dovecot.log`) holds no `Error:`, `Fatal:` or `Panic:` line from either part |
