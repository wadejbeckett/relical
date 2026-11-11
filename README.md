# Relical

Backup and email archiving for hosting servers, built on restic. Relical is the panel-neutral core (`core/`). Relical for Plesk is its Plesk extension (`panels/plesk/`, see [its README](panels/plesk/README.md)), and Relical for WHMCS sells and bills the email archiving through the extension's control interface (`billing/whmcs/`, see [its README](billing/whmcs/README.md)).

- **Backup**: mail, website files and databases per subscription, and the panel configuration into its own repository; each can be restored next to the live data.
- **Email archiving**: every message of every mailbox of an archived mail domain is copied into that domain's own archive repository and read back before it counts as archived. Where the client chooses it, mail older than a chosen age is removed from the mailboxes once it is proved to be in the archive. Archived mail is restored into a new folder of a live mailbox.

Status: 0.3.0 (email archiving) in development, pilot pending. Administrators and clients have their own guides: [docs/admin-guide.md](docs/admin-guide.md) and [docs/client-guide.md](docs/client-guide.md). The exact interface between the core and a panel extension (configuration, inventory, command line, documents, control interface) is [docs/contract/0.3.0.md](docs/contract/0.3.0.md).

## Build and test

    make tools        # pinned restic 0.19.1 and rest-server 0.14.0 into .tools/
    make test         # unit tests
    make integration  # against real restic and an append-only rest-server
    make contract     # the 0.3.0 contract fixtures against the core, verbose (make test runs them too)
    make e2e          # backup and restore through a real Dovecot and MariaDB in Docker
    make e2e-archive  # email archiving, copy to removal, through a real Dovecot 2.3 in Docker
    make build        # dist/relical, static
    make plesk-ext    # dist/relical-<version>.zip, Relical for Plesk with the core inside
    make whmcs-test   # Relical for WHMCS: its PHPUnit suites and PHPStan

`make e2e` runs a `debian:12` container, installs Dovecot and MariaDB inside it (so it needs network access), and runs the whole backup and restore cycle against it. `make e2e-archive` does the same for email archiving (what each step checks is in `core/tests/e2e/README.md`) and prints `E2E ARCHIVE A PASS` (copy, confirmation, restores, rebuild, escrow) and `E2E ARCHIVE B PASS` (removal, clean-up, races, interruptions, a rolled-back destination); `RELICAL_E2E_NAME` names its container. The extension's own tests are `cd panels/plesk && composer install && vendor/bin/phpunit`, and its test on a real Plesk in Docker is `panels/plesk/tests/docker/run.sh` (see `panels/plesk/tests/docker/TEST-PLAN.md`). Set `RELICAL_DOCKER_ARGS` to pass extra arguments to `docker run`, for example `RELICAL_DOCKER_ARGS="--network host" make e2e` on a host whose default container network has no outbound access.

The core builds with Go 1.22 and `CGO_ENABLED=0`. Its Go dependencies are vendored in `core/vendor/` and every `make` target builds with `-mod=vendor`, so `make build`, `make test` and `make plesk-ext` need no network and no module cache. They are:

| Module | Version | Licence |
|---|---|---|
| `go.etcd.io/bbolt` | v1.3.11 | MIT |
| `filippo.io/age` | v1.2.1 | BSD-3-Clause |
| `golang.org/x/crypto` | v0.24.0 | BSD-3-Clause |
| `golang.org/x/sys` | v0.21.0 | BSD-3-Clause |

Each module's licence text is kept with its source under `core/vendor/`. To change a version: `cd core && go get <module>@<version> && go mod tidy && go mod vendor`, then commit `go.mod`, `go.sum` and `vendor/` together.

## Commands

    relical [-config PATH] COMMAND [flags]

The configuration file defaults to `/etc/relical/config.json`. Every command prints JSON on stdout, except usage errors (exit code 2), which print plain text to stderr. A panel adapter calls `relical` and parses the result. **Panel adapters never run restic**: every repository operation goes through the core, which holds the keys. Errors that stop a command before it has results are printed as `{"error": "..."}`.

Relical backs up **subscriptions** (a hosting account, named by its main domain). Each subscription has its own restic repository and key. The list of subscriptions is the inventory (see Configuration).

| Command | What it does |
|---|---|
| `version` | Prints the version. |
| `inventory` | Prints the inventory after `inventory_command` has run and every entry has been validated. |
| `mailboxes --subscription S` | Lists the mailboxes of every mail domain of the subscription found on disk, with login, path, and owner uid and gid. |
| `backup --subscription S` or `--all` [`--unit mail\|files\|db\|panel-config`] [`--no-forget`] | Backs up a subscription's units (or those of every subscription in the inventory) into that subscription's restic repository: mail, then files, then each database, each only when it is among the subscription's `features`. With `--all`, the panel configuration (`panel-config`, into the `_server` repository) runs last when the inventory's `server` lists it. `--subscription _server` backs up the panel configuration alone, as does `--all --unit panel-config`. `--unit` restricts the run to one unit. Creates the repository and its key on first use. `--all` without `--unit` then applies retention to every repository, as `forget --all` does, unless the run was interrupted or `--no-forget` is given. |
| `forget --subscription S` or `--all` | Applies the retention policy to each unit's snapshots separately and prunes. `--all` includes the `_server` repository when the inventory's `server` lists `panel-config`; it uses the default `retention`. |
| `check --subscription S` or `--all` [`--read-data-subset 5%`] | Checks repository integrity, optionally reading a share of the stored data. `--all` includes `_server` as `forget` does. |
| `snapshots --subscription S` [`--unit U`] | Lists the subscription's snapshots, or only those of one unit. `--subscription _server` names the panel configuration's repository. |
| `restore` [`--subscription S`] [`--unit mail`] `--domain D --mailbox M` [`--snapshot ID`] [`--folder F`] | Restores a mailbox, or one IMAP folder, into a new folder (see Restores). Without `--subscription`, the subscription is the one whose mail domains include `D`; with it, `D` must be one of that subscription's mail domains. `--snapshot` takes `latest` (the default) or an id of 8 to 64 hex characters. |
| `restore --subscription S --unit files` [`--snapshot ID`] [`--path P`] | Restores the webspace, or the path `P` under it, into `<home>/restored-<snapshot date>-<short id>/` (see Restores). `P` is relative to `home`, for example `httpdocs` or `httpdocs/wp-content`. |
| `restore --subscription S --unit db --database D` [`--snapshot ID`] | Writes database `D`'s dump to `<home>/restored-<snapshot date>-<short id>/D.sql`; it is not imported. |
| `restore --subscription _server --unit panel-config` [`--snapshot ID`] | Writes the panel configuration file to `<state_dir>/restore/panel-config-<snapshot date>-<short id>.<ext>` (the backed-up file's extension, from `config_ext`; `tar` when it has none), readable by root only. |
| `ls --subscription S --snapshot ID` [`--path P`] | Lists one directory level of a snapshot, at most 5,000 entries (`"truncated": true` when there are more). `P` is relative to `home` for a `files` snapshot and to `/` for a `db` or `mail` one (a `db` snapshot holds `/<name>.sql`); for `_server` it lists the panel configuration file and takes no `--path`. `ID` must be an id (8 to 64 hex characters), not `latest`. A path that is not in the snapshot is an error. |
| `adopt --subscription S` | Records the inventory's id as the owner of an existing repository that has a key but no owner file, after confirming that the repository opens (see Repository owners). Needed once per such repository when the inventory comes from `inventory_command`. |
| `status` | Prints the last recorded result per subscription, unit and action, and each repository's stored size from the last `backup --all` (see State, report and log). |
| `report` | Prints the nightly summary from the state file: counts, failures, stored bytes, a row per subscription and unit, the inventory's renames and warnings, and the email archives with their critical entries (see State, report and log). Never runs restic. |
| `commands` | Prints every command with the flags it takes (the extension builds its allow-list from it). Needs no configuration. |
| `archive --due`, or `--domain D` or `--archive A` [`--no-remove`] [`--dry-run`] | Archives mail (see Archiving). `--due`, which the hourly timer runs, copies every archive that is due, moves archives between lifecycle states by the inventory, and runs the due purges when `archive.auto_purge` is on. `--domain` (a live archived domain) or `--archive` (an archive id, `a` and 16 hex digits) runs one archive at once, due or not, and attempts removal every time. `--no-remove` copies without removing. `--dry-run`, only with `--domain` or `--archive`, copies and removes nothing and prints what copy-and-delete removal would take from each mailbox now. |
| `archive-status --domain D` or `--archive A` | Prints one archive: its state, mode, interval, last run, last success and next due time, counts and sizes, how far it is behind, open alarms, a removal waiting for its grace period, and each mailbox (deleted ones included). Reads stored facts only. |
| `archive-list` [`--held`] | Lists every archive with its last domain, subscription, account, state, counts and whether its repository holds mail; `--held` only the held ones and every archive whose domain another archive also claims (`duplicate_of`). |
| `archive-points` (`--domain D` or `--archive A`) `--from MBX` | Lists what can be restored from one archived mailbox (`MBX` is its number in `archive-status`): its folders by GUID, with every name each had and the messages a restore brings back, and the runs it can be restored as of. |
| `archive-restore` (`--domain D` or `--archive A`) `--from MBX --into LOGIN` [`--folder-guid G` or `--as-at RUN`] [`--since U`] [`--before U`] [`--request ID`] [`--ignore-quota`] [`--other-account-ok --confirm-account LOGIN`] | Restores archived mail of one mailbox into a new folder of the live mailbox `LOGIN` of the same subscription (see Restores). |
| `archive-cleanup --domain D` [`--mailbox LOCAL`] `--before U --dry-run`, then `--plan P --confirm D` | Removes a domain's mail received before a date from its mailboxes (or one), in either mode, after archiving it (see Archiving). The dry run stores a plan for 24 hours; the run carries out only that plan. |
| `archive-rebuild --domain D` or `--archive A` [`--dry-run`] | Rebuilds an archive's index from its repository (its newest valid checkpoint and the manifests after it); the replaced index is kept beside it. |
| `archive-repair --archive A` (`--dry-run` or `--actor L`) | For an integrity alarm that names damaged packs: the dry run lists the archived messages in them (those still in a mailbox are archived again by the next run; those in no mailbox are lost unless restic salvages them); the run repairs the repository with restic and records what was lost. |
| `archive-ack --archive A --alarm ID --actor L` | Acknowledges an alarm, which lets removal from that archive run again. |
| `archive-adopt --archive A --domain D --confirm D --actor L` [`--other-account-ok --confirm-account LOGIN`] | Gives a held archive to a live domain (see Archiving, Lifecycle). |
| `archive-purge --archive A` (`--dry-run` or `--confirm NAME --actor L` [`--live-name-ok`]), or `--due` | Deletes a held archive at the destination once its hold period is over and every guard holds; the dry run prints each guard. `--due` purges what is due, only when `archive.auto_purge` is on. |
| `escrow` [`--dry-run`] | Uploads every key, encrypted to the escrow recipients, and verifies the upload (see Key escrow). |
| `escrow-keygen` | Prints a new escrow key pair once and stores nothing. Needs no configuration. |
| `escrow-decrypt --identity F --in F --out DIR` | Decrypts an escrow bundle into an empty directory and checks every file against its manifest. Needs no configuration. |
| `usage` [`--write`] | Prints the usage document: every archived domain with its subscription, account, state and sizes, the held archives and every subscription (see Archiving). `--write` also writes it to `<state_dir>/usage.json`. Reads stored facts only. |

Units are `mail`, `files`, `db` and `panel-config`. This version backs up and restores all four. `restore` without `--unit` restores mail. Email archiving gives its results the unit `archive` (and the key escrow upload the unit `escrow`), recorded beside the backup results but never as backup rows.

`relical COMMAND -h` lists only that command's own flags. The exact output of every archive, escrow and usage command, with examples, is in [docs/contract/0.3.0.md](docs/contract/0.3.0.md), section 4.3; this README says what each does.

`backup`, `forget` and `check` need exactly one of `--subscription` or `--all`. They and `adopt` take an exclusive lock so two runs never overlap; a second run fails at once with "another relical run holds the lock", except `check --all`, which waits up to 2 hours for the lock (see Scheduling) and fails only after that. `--all` runs the subscriptions one at a time, in inventory order. Each unit gives its own result and snapshot:

- `mail`: one snapshot tagged `mail` per subscription per run, covering the mailboxes of all its mail domains, except a domain that its email archive now holds (see Archiving, The mail backup of an archived domain). Dovecot's index and cache files and each Maildir's `tmp/` are left out. restic picks the parent snapshot by host and tags (`--group-by host,tags`), so adding or removing a mailbox does not make it read all of the subscription's mail again. A subscription whose mail domains have no mailbox (panels switch mail on by default, so many website-only subscriptions have mail domains without one) is OK with the note "no mailboxes", and restic is not run.
- `files`: one snapshot tagged `files` of the subscription's `files` paths. restic stays on each path's file system (`--one-file-system`) and skips directories marked with a `CACHEDIR.TAG` (`--exclude-caches`); each `file_excludes` pattern is applied relative to each path.
- `db`: one snapshot per database, tagged `db` and `db:<name>`, holding the single file `/<name>.sql`. `mysqldump --defaults-file=<mysql.defaults_file> --single-transaction --quick --routines --triggers --events --no-tablespaces -- <name>` is streamed into restic (`backup --stdin-from-command`), so the dump is never written to disk. A failing dump fails that database only, and restic saves no snapshot for it. Before any dump, `mysql.defaults_file` must exist and be a regular file, not a symlink, with mode 0600 or stricter and, when Relical runs as root, owned by root; otherwise every database of the subscription fails with that error. Databases of a type other than `mysql` are reported as OK with the note "skipped: type X not supported".
- `panel-config` (subscription `_server`): Relical runs the inventory's `server.config_command` with `{output}` replaced by `<state_dir>/staging/panel-config-<UTC time>.<config_ext>` (the staging directory must be mode 0700 and, when Relical runs as root, owned by root), backs that file up into the `_server` repository tagged `panel-config`, and deletes it, also when the command or restic fails; a file left by a killed run is deleted by the next command that takes the run lock (`backup`, `forget`, `check` or `adopt`). The command runs with `PATH` as its only environment variable, plus `PLESK_BACKUP_PASSWORD` set to the `_server` repository's key when `server.encrypt_with_repo_key` is on (the default), so the passwords inside Plesk's backup are encrypted with that key too. It runs in its own process group and gets 3 hours (the limit ends a command that hangs; a panel's configuration backup of several hundred subscriptions can run for close to half an hour); on a timeout or an interruption the whole group is killed and the unit fails. The group is also killed when the command exits, so no child it left behind can still write the file. A non-zero exit, or no file written, fails the unit and nothing is backed up; the end of the command's standard error is in the error, with the `_server` key, should it appear there, replaced by `***`. **Relical never restores the panel configuration into Plesk**: a restore only writes the tar back to a root-only file, and the administrator restores from it by hand with `plesk bin pleskrestore`, giving the same `PLESK_BACKUP_PASSWORD` (the `_server` key in `keys_dir`).

A unit that is not among the subscription's `features` is not run, even if mail domains, files or databases are listed; with `--unit`, it is reported as OK with a note. A subscription with none of the features is reported as OK with a note, and nothing is run for it. If restic saved a snapshot but could not read some files (exit code 3), `mail` and `files` are still OK, with a note. After a `backup --all`, Relical runs `restic stats --mode raw-data` on each repository that received a snapshot and records its stored size; a failed `stats` is a note on that result, never a failure, and the previous size is kept.

Each run is recorded in `state.json` in the state directory, which `status` reads. `backup`, `forget` and `check` record each subscription's results, and write them to the run log, as soon as that subscription is done, so a run that is killed or hangs still leaves what it did. `forget` makes one call per repository with `--group-by tags`, so the mail, files and each database's snapshots are kept by the retention policy independently of each other. `backup`, `forget` and `check` wait up to 30 minutes for a repository lock held by another restic process, and `snapshots`, `ls`, restores and size estimates up to 2 minutes; a repository still locked after that (restic's exit 11, usually a weekly check or a prune holding it) gives "the backup is being checked or pruned, try again in a few minutes", and `forget` and `check` first remove stale locks left by a restic that was killed. A subscription whose repository does not exist yet (it has no key, because nothing has been backed up for it, such as a `db`-only subscription without databases) is OK for `forget` and `check`, with the note "no repository yet (nothing has been backed up)"; a key readable by others, a repository recorded as another id's, or an owner file (`<subscription>.id`) without its key (the repository may exist, and its key is lost) still fails. With `prune: remote`, `forget` only reports the command the destination host must run; the repository in that note has the whole user information of its URL (everything between `://` and the last `@`) replaced by `***`.

Exit codes: `0` success; `1` an error, or at least one subscription's job failed (the JSON still lists every subscription's result); `2` a usage error: an unknown command, an unexpected argument, a flag the command does not take, an unknown `--unit`, neither or both of `--subscription` and `--all` on `backup`, `forget` or `check`, a missing `--subscription` on `mailboxes`, `snapshots` or `adopt`, any flag on `report`, a missing `--subscription` or `--snapshot` on `ls`, or a `restore` without the flags its unit needs (`--domain` and `--mailbox` for mail, `--database` for db, `--subscription` for every unit but mail) or with one it does not take (`--folder` is for mail only, `--path` for files only). `4` interrupted: the run was stopped by SIGINT or SIGTERM (`systemctl stop`, a reboot), whatever it had done by then; it prints `interrupted` on stderr, its results so far are in the JSON, `state.json` and the run log, and `backup --all` skips retention. The systemd units list `4` in `SuccessExitStatus=`, so a deliberate stop is not a failure; a run stopped by `TimeoutStartSec=` is still one, because systemd records it as a timeout whatever the exit code. A subscription that is not in the inventory, or an inventory that cannot be read or whose `server` is invalid, prints `{"error": ...}` and exits `1`. A subscription whose own entry is invalid is left out instead (see The inventory): an `--all` run lists it first as a failed result and exits `1`, and backs up the others.

### Sample output

`relical backup --subscription example.test`:

    [
      {
        "subscription": "example.test",
        "unit": "mail",
        "action": "backup",
        "time": "2026-10-15T01:00:41.220517304Z",
        "ok": true,
        "snapshot": "b9e9540af49ca5d668c11272f8542eba4fc2faf5bc0f8b4a4f3dd0aece0111c0",
        "mailboxes": 2,
        "files_new": 3,
        "data_added": 3746,
        "seconds": 0.666874786
      }
    ]

If restic saved a snapshot but could not read some files, `ok` is still `true` and a `note` field explains. A failed job has `"ok": false` and an `error` field instead.

Result fields: `subscription`; `unit` (`mail`, `files`, `db`, `panel-config`; absent for `forget`, `check` and `stats`, which concern the whole repository); `database` (for `db`); `action` (`backup`, `forget`, `check`, `stats`); `time`; `ok`; and when they apply `snapshot`, `mailboxes`, `files_new`, `data_added` (bytes added to the repository after compression), `stored_bytes` (`stats`: the repository's size), `seconds`, `note` and `error`.

`relical backup --all` for a subscription with all three units ends with a `stats` result per repository (shortened):

    [
      {"subscription": "example.test", "unit": "mail", "action": "backup", "ok": true, "snapshot": "b9e9...", "mailboxes": 2},
      {"subscription": "example.test", "unit": "files", "action": "backup", "ok": true, "snapshot": "4f1c..."},
      {"subscription": "example.test", "unit": "db", "database": "example_wp", "action": "backup", "ok": true, "snapshot": "7a02..."},
      {"subscription": "example.test", "action": "stats", "ok": true, "stored_bytes": 52428800}
    ]

`relical snapshots --subscription example.test`:

    [
      {
        "id": "b9e9540af49ca5d668c11272f8542eba4fc2faf5bc0f8b4a4f3dd0aece0111c0",
        "time": "2026-10-15T01:00:42.181532906Z",
        "paths": [
          "/var/qmail/mailnames/example.test/alice/Maildir",
          "/var/qmail/mailnames/shop.example.test/bob/Maildir"
        ],
        "hostname": "host.example.test",
        "tags": [
          "mail"
        ]
      }
    ]

`relical mailboxes --subscription example.test` (one entry shown):

    [
      {
        "domain": "example.test",
        "mailbox": "alice",
        "login": "alice@example.test",
        "path": "/var/qmail/mailnames/example.test/alice/Maildir",
        "uid": 10001,
        "gid": 10001
      }
    ]

`relical forget --subscription example.test` and `relical check --subscription example.test`:

    [
      {
        "subscription": "example.test",
        "action": "check",
        "time": "2026-10-15T05:00:12.903471882Z",
        "ok": true
      }
    ]

`relical status` prints `state.json`: subscription, then unit (`mail`, `files`, `db:<name>` per database, or `repository` for `forget`, `check` and `stats`), then action, then the last result (shortened):

    {
      "example.test": {
        "mail": {
          "backup": {"subscription": "example.test", "unit": "mail", "action": "backup", "time": "2026-10-15T01:00:41Z", "ok": true, "snapshot": "b9e9...", "mailboxes": 2}
        },
        "files": {
          "backup": {"subscription": "example.test", "unit": "files", "action": "backup", "time": "2026-10-15T01:02:10Z", "ok": true, "snapshot": "4f1c..."}
        },
        "db:example_wp": {
          "backup": {"subscription": "example.test", "unit": "db", "database": "example_wp", "action": "backup", "time": "2026-10-15T01:02:14Z", "ok": true, "snapshot": "7a02..."}
        },
        "repository": {
          "stats": {"subscription": "example.test", "action": "stats", "time": "2026-10-15T01:02:20Z", "ok": true, "stored_bytes": 52428800},
          "check": {"subscription": "example.test", "action": "check", "time": "2026-10-15T05:00:12Z", "ok": true}
        }
      }
    }

`relical restore --subscription example.test --domain example.test --mailbox alice`:

    {
      "subscription": "example.test",
      "unit": "mail",
      "domain": "example.test",
      "mailbox": "alice",
      "snapshot": "b9e9540af49ca5d668c11272f8542eba4fc2faf5bc0f8b4a4f3dd0aece0111c0",
      "restored_to": "INBOX.Restored 2026-10-15 b9e9540a",
      "messages": 3
    }

`relical restore --subscription example.test --unit files --path httpdocs`:

    {
      "subscription": "example.test",
      "unit": "files",
      "snapshot": "4f0a3c2e9d1b7a6c5e8f0a1b2c3d4e5f60718293a4b5c6d7e8f90a1b2c3d4e5f",
      "path": "httpdocs",
      "restored_to": "/var/www/vhosts/example.test/restored-2026-10-15-4f0a3c2e",
      "files": 1824,
      "bytes": 73400320,
      "dropped": []
    }

`relical restore --subscription example.test --unit db --database example_wp`:

    {
      "subscription": "example.test",
      "unit": "db",
      "database": "example_wp",
      "snapshot": "7c1d9e0f2a3b4c5d6e7f8091a2b3c4d5e6f708192a3b4c5d6e7f8091a2b3c4d5",
      "restored_to": "/var/www/vhosts/example.test/restored-2026-10-15-7c1d9e0f/example_wp.sql",
      "bytes": 1048576,
      "note": "the dump is not imported; load it into a database with the mysql client or phpMyAdmin"
    }

`relical ls --subscription example.test --snapshot 4f0a3c2e --path httpdocs`:

    {
      "subscription": "example.test",
      "snapshot": "4f0a3c2e9d1b7a6c5e8f0a1b2c3d4e5f60718293a4b5c6d7e8f90a1b2c3d4e5f",
      "path": "/var/www/vhosts/example.test/httpdocs",
      "entries": [
        {"name": "index.php", "type": "file", "size": 405, "mtime": "2026-09-30T10:12:44Z"},
        {"name": "wp-content", "type": "dir", "size": 0, "mtime": "2026-10-14T21:03:10Z"}
      ],
      "truncated": false
    }

`relical inventory` (one subscription; `file_excludes` shows the defaults that apply when none are given):

    {
      "version": 2,
      "subscriptions": [
        {
          "id": "17",
          "name": "example.test",
          "renamed_from": "",
          "sys_user": "exampleuser",
          "uid": 10001,
          "gid": 1004,
          "home": "/var/www/vhosts/example.test",
          "features": ["mail", "files", "db"],
          "mail_domains": ["example.test", "shop.example.test"],
          "files": ["/var/www/vhosts/example.test"],
          "file_excludes": ["logs/**", "statistics/logs/**", "tmp/**", ".cagefs/**", "restored-*"],
          "databases": [{"type": "mysql", "name": "example_wp"}],
          "destination": "",
          "retention": null
        }
      ],
      "server": {
        "features": ["panel-config"],
        "config_command": ["/usr/sbin/plesk", "bin", "pleskbackup", "--server", "-exclude-mail", "-exclude-files", "-exclude-databases", "-exclude-logs", "-include-server-settings", "-output-file", "{output}"],
        "config_ext": "tar",
        "encrypt_with_repo_key": true
      },
      "renamed": [],
      "skipped": []
    }

## State, report and log

`state.json` in the state directory holds the last result per subscription, unit (`mail`, `files`, `db:<name>`, `panel-config`, or `repository` for `forget`, `check` and `stats`) and action. `status` prints it as it is. An archive run's result is kept under the subscription as `archive:<domain>` (action `archive`, or `cleanup` for a clean-up), and the key escrow upload's under `_server` as `escrow`; they are not backup rows of the report. Every write of `state.json` takes `<state_dir>/state.lock` (waiting up to 30 seconds), so the backup and the archive process, which run at the same time, never lose each other's results.

`report` summarises it for a panel or a nightly mail. It reads the state file and the inventory and never runs restic:

- `generated`: when the report was made (RFC 3339, UTC).
- `rows`: the latest `backup` of each unit the inventory covers, sorted by subscription and then unit (when the inventory cannot be loaded, of every unit in the state file), with `ok`, `time`, `error` and `stored_bytes`: the subscription repository's size from its last `stats`, repeated on each of its rows.
- `ok`, `failed`, `skipped_rows`: those rows counted. A row is skipped when it is OK with a note that starts with "skipped" (a database of an unsupported type); skipped rows are not counted as OK.
- `skipped`: the subscriptions the inventory left out, as `{"name", "reason"}`: those the panel adapter skipped (informational), and those whose entry is invalid, which also have a failed row with unit `inventory` (see The inventory).
- `subscriptions`: the subscriptions with at least one row, not counting `_server`.
- `stored_bytes`: every repository's size from its last `stats`, each counted once.
- `renamed`: the inventory's renames (`name`, `renamed_from`, `note`). A rename starts a new repository under the new name and leaves the old one in place, untouched; `status` does not show this, because it reads only the state file.
- `warnings`: a backup older than 48 hours, a `check` older than 10 days (or none at all for a subscription first backed up more than 10 days ago), a unit the inventory covers that has never been backed up ("in the inventory but never backed up", such as a subscription added since the last run, or one a hung run never reached), and an inventory that could not be loaded. A unit the inventory no longer covers (a dropped database, a removed subscription) has no row and no stale-backup warning: it is reported as "no longer backed up" only in the reports made within 48 hours of its last backup, then left out; its repository and snapshots are kept.

Email archiving adds two keys:

- `archives`: one entry per archive that is `active`, `frozen` or `held`, with its domain, subscription, archive id, state, `ok` and `error` of its last run, `last_run`, `last_success`, `messages`, `stored_bytes`, `behind_bytes` (mail still to copy), `removed_24h` and its own `warning`; and one entry with `"archive": null` and state `blocked` for a domain that two archives claim.
- `critical`: what needs an administrator: every open alarm (lost mail, a rolled-back or replaced repository, an integrity fault, a writer the index does not know), domains that two archives claim, and an archive owner file that cannot be read (while one cannot be read, no archive on the server is copied).

The archive warnings are an archive behind for more than 3 days, removal skipped for 3 days (with the reason), a held archive (every day it is held) and its purge once it is due, escrow without a verified upload for 48 hours, and a mailbox-level problem on 3 runs in a row.

`report` exits 0 whenever the state file can be read; an inventory that fails to load (the `inventory_command` failing, for example) is a warning, so the report always renders. Only an unreadable state file is an error.

Sample `relical report` (one database failed, one of an unsupported type, one subscription removed from the panel yesterday, one parked domain the adapter skipped, one subscription renamed and not backed up for three days):

    {
      "generated": "2026-10-29T06:04:40Z",
      "subscriptions": 2,
      "ok": 4,
      "failed": 1,
      "skipped_rows": 1,
      "stored_bytes": 1684013056,
      "rows": [
        {"subscription": "_server", "unit": "panel-config", "ok": true, "time": "2026-10-29T01:25:00Z", "error": "", "stored_bytes": 20971520},
        {"subscription": "example.test", "unit": "db:example_pg", "ok": true, "time": "2026-10-29T01:15:02Z", "error": "", "stored_bytes": 1610612736},
        {"subscription": "example.test", "unit": "db:example_wp", "ok": false, "time": "2026-10-29T01:15:02Z", "error": "mysqldump: exit status 2: Got error: 1045: Access denied", "stored_bytes": 1610612736},
        {"subscription": "example.test", "unit": "files", "ok": true, "time": "2026-10-29T01:14:40Z", "error": "", "stored_bytes": 1610612736},
        {"subscription": "example.test", "unit": "mail", "ok": true, "time": "2026-10-29T01:12:04Z", "error": "", "stored_bytes": 1610612736},
        {"subscription": "shop.test", "unit": "mail", "ok": true, "time": "2026-10-26T01:05:00Z", "error": "", "stored_bytes": 52428800}
      ],
      "renamed": [
        {"name": "shop.test", "renamed_from": "oldshop.test", "note": "renamed from oldshop.test: backups now go to a new repository for shop.test; the repository for oldshop.test is kept as it is and is no longer backed up, pruned or checked"}
      ],
      "skipped": [
        {"name": "parked.test", "reason": "no hosting and no mail"}
      ],
      "warnings": [
        "closed.test: no longer in the inventory, so no longer backed up; its repository is kept",
        "example.test: the last check (2026-10-12T03:10:00Z) is older than 10 days",
        "shop.test mail: the last backup (2026-10-26T01:05:00Z) is older than 48 hours"
      ]
    }

`backup`, `forget`, `check`, `adopt` and `restore`, and every archive command that changes something (`archive`, `archive-restore`, `archive-cleanup`, `archive-rebuild`, `archive-repair`, `archive-ack`, `archive-adopt`, `archive-purge`, `escrow` and `usage --write`), also append to the run log, `<state_dir>/relical.log` (mode 0600): one JSON line when the command starts (`"event": "start"`, with its arguments and process id), for an `--all` run one line with the subscriptions the inventory left out (`"event": "skipped"`, the inventory's `skipped` list) when there are any, one per result (`"event": "result"`, the result as the command prints it, or `"error"` when the command stopped before it had results) and one when it ends (`"event": "end"`, with the exit code). Every line has `time` (UTC) and `command`. Removal adds one line per expunged batch (`"event": "expunge"`, with the domain, login, folder GUID, count and bytes, never a subject or an address beyond the login). Archive lifecycle events (an archive created, a host added, an owner change, adoption, retirement, a duplicate binding, an acknowledgement, a repair, a purge) are also appended to the archive ledger, `<state_dir>/archive/ledger.jsonl`, which is never rotated. The user information of repository URLs (everything between `://` and the last `@` of the word), and the values of destination `env` variables whose names contain `PASSWORD`, `SECRET`, `KEY`, `TOKEN` or `CREDENTIAL`, are replaced by `***`. When the log would grow past 10 MiB it is renamed to `relical.log.1`, replacing the previous one, and a new log is started. A log that cannot be written is a warning on stderr, never a failure.

## Archiving

Email archiving keeps every message of every mailbox of an archived mail domain in an archive of its own: one restic repository per domain, beside the subscription's backup repository, under the destination's `archive_repository` (`<base>/_archive/<archive id>`, see Configuration). An archive is named by a generated id (`a` and 16 hex digits) and bound to the panel's stable id of the domain (the domain GUID in Plesk), so a renamed domain keeps its archive, and a new domain that reuses an old name gets a new one. The archive's key is `<keys_dir>/archive/<id>.key`, and its owner file `<keys_dir>/archive/<id>.owner` records the binding, the domain's names, the subscription and account it belongs to and every `server_id` that has written it; both go into the key escrow.

Which domains are archived, and how, comes from the inventory: a subscription's `archive` object gives the mode, the age, whether flagged mail is kept, the interval and the destination, and lists its archived domains, each `active` or `frozen` (see The inventory). The panel adapter works these out from its own settings; the core checks them again. The core never switches a domain on or off by itself.

### Copy

`relical archive --due` runs every hour (see Scheduling) and copies each archive that is due: its interval (6, 12 or 24 hours) has passed since its last successful run began, less 30 minutes; or it is behind (its first pass, or a run that stopped at its budget); or its last run failed and the back-off (1, 2, 4, then 6 hours) has passed. Punctual archives go first, most overdue first, then those behind, so a large first pass never starves the others.

For each archive it lists every folder of every mailbox through Dovecot, one `doveadm mailbox status` per mailbox, and fetches only the folders that changed. Each new message is hashed (SHA-256) from the open file and that file is hard-linked into a root-only stage below `archive.stage_dir`, named by its hash, so a message held in several folders or mailboxes is stored once. The stage and its manifest become one snapshot per batch (at most `batch_max_bytes` or `batch_max_contents` new messages); a run copies at most `run_budget_bytes` and starts no batch after `max_run_hours`, and an archive that is behind continues at its next run. Every batch is read back from the destination at once and each message compared with its hash; only then does it count as archived (`confirmed`). This is done in both modes, because the archive is also the domain's mail backup.

Each archive has an index, `<state_dir>/archive/<id>/index.db`, which records every message, folder and run, so a mailbox can be restored as it was after any run; `summary.json` beside it holds the counts the screens and the usage document read. Every snapshot carries its manifest, and every `checkpoint_every_batches` batches a checkpoint snapshot carries the whole index, so `archive-rebuild` can rebuild a lost index from the repository. A run that finds the index missing for an archive whose key exists rebuilds it first.

Archiving copies what is in the mailboxes when it runs: a message that arrives and is deleted between two runs is not archived. Mail that a user deletes or moves after it was archived stays in the archive.

### Copy and delete

In mode `copy` (the default) the mail stays in the mailboxes. In mode `copy-delete`, mail received more than `age_days` ago is also removed from the mailboxes once it is archived, except flagged messages while `keep_flagged` is on, and the folders a restore from the archive created. Removal trusts no confirmation stored earlier. In the run that removes, Relical:

1. restores each candidate's copy from the destination, by snapshot id from a listing read now, and hashes it against its name;
2. hashes the live message file again;
3. reads the folder (GUID, UIDVALIDITY) and the message (UID, GUID, received date, flags) live again;
4. checks the server's clock against the destination, which must agree within `max_clock_skew_seconds`;
5. has Dovecot expunge exactly those messages in one query (folder GUID, UID and message GUID, received before the cut-off, not flagged), which Dovecot evaluates at the moment of removal;
6. lists the folder again and checks that exactly those messages went.

Removal also needs:

- the archive's key in the last verified key escrow upload (see Key escrow), so copy and delete needs at least one escrow recipient;
- no open alarm on the archive;
- the grace period: after any change that widens removal (copy and delete switched on, a younger age, `keep_flagged` switched off, an archive that resumes), removal waits `removal_grace_hours` (24 by default); a run in the grace only counts what it would remove, and `archive-status` shows when and how much;
- under `--due`, at most one removal per archive in 20 hours (`archive --domain` and `--archive` attempt it every time unless `--no-remove`);
- each removal takes from each mailbox at most `removal_cap_messages` or `removal_cap_percent` of its live messages, whichever is more; the rest waits for the next removal.

A check made during removal that fails (the inventory cannot be reloaded, the domain is frozen meanwhile) stops it; what was removed stays removed and the rest waits. `archive --domain D --dry-run` prints what removal would take from each mailbox now, from the index alone.

Once mail is removed, the archive holds the only copy of it: the mail backup no longer covers the domain (below). What protects that copy is the read-back of every batch and of everything removed, the archive checks, restic's authenticated format, the alarms and the escrowed key. Relical keeps no second copy of an archive; switch on the destination's own snapshots where it has them.

### Alarms and checks

A fault in an archive's repository raises an alarm, and removal from that archive stops until an administrator acknowledges it with `archive-ack`; copying goes on. The alarms are: snapshots that disappeared (a rolled-back or emptied destination; the alarm names the removed messages that lost their copy, which a restore of everything brings back where another copy exists), a replaced repository, a snapshot written by something the index does not know, an integrity fault found by a check, an expunge that did not take effect, and a UID that Dovecot used again. A snapshot listing that restic could not complete changes nothing and is never read as a rollback. `report` lists open alarms under `critical`; Relical for Plesk mails the administrator each new one at once.

The archive process checks each archive's repository itself (restic's `check` locks a repository exclusively, so it cannot run beside a copy): once a week it reads one part of the data, so every pack is read every `check_parts` weeks. A check that finds damaged packs raises an integrity alarm that names them. `archive-repair --dry-run` lists the archived messages in those packs: a message still in a mailbox is archived again by the next run; one in no mailbox is lost unless restic salvages it. `archive-repair` then runs `restic repair index` and `restic repair packs`, restores every affected message to see whether it came back whole, and records the ones that did not as lost; an interrupted repair is finished by the next one. The alarm stays until it is acknowledged.

### The mail backup of an archived domain

While a domain's archive is `active` and its first pass is complete, the nightly `mail` unit leaves the domain out, with the note "left to their email archive: ...", so its mail is stored once. The domain goes back into the mail backup when its archive is frozen, held or purged, the inventory lists the domain frozen, the archive has an open alarm, its last success is older than twice its interval, or an archive owner file cannot be read, provided the subscription's features include `mail`; where they do, switching archiving on never leaves a gap without a copy. Where they do not (for example the Plesk extension's scope `plan-items`, where the item that switches archiving on gives no mail backup), the archive is that mail's only copy: while it is stopped no new copy of its mail is made, and when archiving ends for the domain its mail has neither an archive nor a backup. A subscription with only archived domains can have no backup features at all (`features: []`); its earlier mail snapshots stay, thinned by retention.

### Lifecycle

| State | Meaning | Copy | Removal | Restore |
|---|---|---|---|---|
| `active` | the domain is listed archived and not frozen | yes | in copy and delete | yes |
| `frozen` | listed archived, but the panel suspended the subscription or an administrator or the control interface froze it | no | no | no |
| `held` | no longer archived for this domain, the domain moved to another account, or retired by an adoption | no | no | by an administrator, into any live mailbox |
| `purged` | deleted at the destination; key and owner file kept in `<keys_dir>/archive/.purged/` | | | |

Frozen and held archives are still checked and escrowed. Only `archive --due` changes a state, per archive under its own lock, and only from an inventory that loaded and was validated in that run:

- A domain listed with archiving on gets an archive at its first run; listed frozen, the archive is frozen; listed active again, it is active again.
- A domain absent from the archived domains of two inventories at least an hour apart is held (reason `off`), unless an invalid inventory entry names it: then its state is unknown and nothing happens. An inventory that failed, a skipped subscription, a renamed domain or a deleted mailbox never changes a state.
- A held archive whose domain is listed archived again before a purge resumes on the same archive, with a new grace period.
- A domain listed under another account than the one its archive recorded (the domain moved to another client) is held with reason `owner-changed` until an administrator adopts it; a move to another subscription of the same account carries on.

A held archive has `held_since` and `purge_due` (`held_since` plus `archive.hold_days`). There are three ways back to its mail: switch archiving on again for the same domain; adopt it into a domain; or restore its mail into any live mailbox (the restored folders are then archived by that domain's archive).

`archive-adopt --archive A --domain D --confirm D --actor L` gives a held archive to the live domain D: its own domain under a new account (the only way out of `owner-changed`); a domain whose current archive is empty in its repository (that archive is retired); or one of several archives that claim one domain (the others are retired, and one that holds mail is never purged). Across accounts it needs `--other-account-ok --confirm-account <previous account's login>`. An adoption interrupted part way is completed by repeating it.

`archive-purge` deletes a held archive at the destination. Every guard is checked as root and printed by `--dry-run`:

1. the archive is held, its hold period is over, its reason is not `owner-changed`, and a retired archive holds no mail;
2. a fresh inventory does not list its domain archived, and the domain is not live or was switched off explicitly (by the administrator, the control interface or the client), so a live domain that lost its plan item is switched off by the administrator first;
3. the destination is the provider's;
4. the repository is the one the archive recorded, at `<base>/_archive/<id>`;
5. nothing was written to it after the hold began;
6. no live archived domain has its name or belongs to its account, unless `--live-name-ok`;
7. `--confirm` is the archive's last domain name.

The guards of the inventory are checked again just before the first delete. The first delete removes the repository's keys and config, after which it can no longer be opened, and the purge then runs to the end; an interrupted purge is completed by the next call. The archive's key and owner file are kept in `<keys_dir>/archive/.purged/`. With `archive.auto_purge` on (off by default), the hourly run purges archives whose hold is over without the typed name, at most 5 a day and none on a day when more than 10% of all archives fell due.

### Clean-up

`archive-cleanup` removes a domain's mail received before a date from every mailbox or from one (`--mailbox LOCAL`), in either mode, for example to free space at once. The dry run (`--domain D --before U --dry-run`, `U` in unix seconds and at least a day ago) lists the mailboxes as a copy does and stores a plan, valid 24 hours, that names each message; it prints what would be removed and what must be archived first. The run (`--domain D --plan P --confirm D`) archives the plan's mail first, past the run budget, then removes only the messages the plan named that are still unchanged, with the same proof as removal and no mode, grace or cap: mail that arrived after the dry run, and messages flagged, moved or changed since, stay. A clean-up that leaves planned mail for any other reason fails and says to run a new dry run.

### Usage

`relical usage` prints, from stored facts only (each archive's `summary.json`, `state.json` and the last validated inventory, never restic or Dovecot), the usage document: every domain whose archive is `active` or `frozen`, with its subscription, account, archive state, messages, `archived_bytes` (what the mail occupies) and `stored_bytes` (what the archive occupies at its destination); every held archive with the domain, subscription and account it last belonged to; and every subscription of the inventory. A domain that two archives claim, or one whose archive cannot be found because an owner file cannot be read, is listed `blocked`. `usage --write` writes it to `<state_dir>/usage.json` (0600); the archive process does so after every run. The document names no billing system and no price; its fields are in [docs/contract/0.3.0.md](docs/contract/0.3.0.md), section 4.5.

### Locks

`archive --due` holds `<state_dir>/archive.lock` (a second one exits 0 at once). Each archive has `run.lock` (every command that writes it; `--due` skips a busy archive, the others wait 2 minutes) and `use.lock` (restores share it, a purge takes it alone). A removal and every mail restore into a mailbox, from the archive or from a backup, hold that mailbox's lock, `<state_dir>/locks/mbox-<first 16 hex digits of sha256(login)>.lock`. None of these is the backup's run lock, so a long nightly backup never delays archiving.

## Restores

A restore never overwrites mail. It restores the snapshot into a staging directory and imports it with `doveadm import` into a new IMAP folder named `Restored <snapshot date> <short id>` (with `--folder`, only that folder is imported). The user then copies what they need back. Restoring the same snapshot twice is refused while the first "Restored" folder still exists; delete or rename that folder first. Before anything is restored, Relical estimates the mailbox's size (the file sizes `restic ls --recursive` lists under it) and refuses with "not enough free space for this restore in DIR (need X, free Y)" unless the staging file system (`<state_dir>/restore`) and the mailbox's file system each have that size plus 10% plus the reserve (5% of the file system, at least 10 GiB) free, and the inodes for it; when they are the same file system it must hold both copies.

Folder names that are not plain ASCII are kept. Relical asks Dovecot once per restore whether it stores folder names in UTF-8 (`doveadm config -h mailbox_list_utf8`, which Dovecot 2.3 and 2.4 both answer); only when the answer is exactly `yes` (Plesk's Dovecot 2.4 sets `mailbox_list_utf8 = yes`) does it pass `-p mailbox_list_utf8=yes` to `doveadm import`, without which Dovecot 2.4 silently leaves such folders out. Dovecot 2.3 answers with an empty line and its default store names non-ASCII folders in modified UTF-7 on disk, which import reads as they are. When Dovecot cannot be asked, the restore stops with "cannot tell whether Dovecot stores folder names in UTF-8" before anything is restored. A `--folder` takes the live name, prefix and all (`INBOX.Träger`).

Exit 0 from `doveadm import` is not taken as success. Before the import Relical counts the messages of every folder in the restored copy (regular files in `cur/` and `new/`) and keeps one file per message: a backup taken while Dovecot renamed a message file (a flag change) can hold it under two names that differ only after the `:`, and Dovecot would rename one copy and leave it out of the import, so Relical keeps the one in `cur/` with the most flags and removes the other from the staging copy. After the import it compares, folder by folder, what arrived (`doveadm -f tab mailbox status messages` for the target and everything below it, the hierarchy separator read from that answer) with those counts; any folder with fewer messages fails the restore with "the restore of LOGIN brought back fewer messages than snapshot S holds: "FOLDER" N of M, ...", and the incomplete folder is removed. Two staged folder directories that Dovecot would give one name (a raw UTF-8 directory beside its modified UTF-7 form on a store that is not UTF-8, or a `.INBOX` beside the Maildir's own INBOX) would arrive only once, so such a restore is refused before the import, and a restored copy whose Maildir is a symlink is refused before it is read. Empty folders are not created by the import and are not expected. A `--folder` must be in the restored copy (Maildir++ on disk), or the restore stops with "folder F is not in snapshot S of LOGIN" before anything is imported; a folder, or a whole mailbox, without messages stops with "... holds no messages; nothing to restore". The lookup stays inside the restored Maildir: a name that would not be one folder directory in it (a `/` left after the namespace mapping, or `..`) is not there, and no symlink is followed; Relical passes `--` before doveadm's positional arguments (and `-p` before it), so a folder whose name starts with `-` is a name, never an option, and escapes the mailbox path in restic's `--include`. A restore also fails, and removes any partial folder it created, if the mailbox is not in the snapshot or if `doveadm` reports that it could not read the restored copy. Restores need `doveadm` and run as root.

A mail restore holds the target mailbox's lock (see Archiving, Locks) from its check that the target folder is new until the import is checked, or the incomplete folder removed, so two restores into one mailbox run one after the other. It waits up to 2 minutes for another holder, then stops with "mailbox LOGIN is busy: ...; nothing was restored, try again in a few minutes" before anything is read from the backup.

File and database restores never write into the live webspace either. Before anything runs, Relical checks that `sys_user` exists with the inventory's `uid` and `gid`, that `home` is `<files root>/<name>`, is a directory and not a symlink, and is owned by `uid`; a `--path` must be relative and clean, at most 4096 bytes, without `..`, a leading `-` or control characters, and must exist in the snapshot (checked with `restic ls`, because `restic restore` succeeds having restored nothing for a path it does not have). Relical then estimates the restore's size (`restic stats --mode restore-size` for a whole snapshot, the file sizes `restic ls --recursive` lists for a path or a dump) and refuses with "not enough free space for this restore in DIR (need X, free Y)" unless the webspace file system has that size plus 10% free plus a reserve: 5% of the file system, at least 10 GiB. It also needs as many free inodes as the restore has entries, plus 10%, plus 5% of the file system's inodes ("not enough free inodes"; file systems that report no inode count, such as btrfs, are not checked). Disk quotas are not checked: the restore is written as root and handed to the subscription's user, so a large restore can take the subscription over its quota, and its site may then fail to write files until the restored copy is deleted.

The finished `restored-<snapshot date>-<short id>/` folder is built in full in a root-only staging directory, `<files root>/.relical/` (mode 0700, owned by root; created when missing, and a restore is refused if it is a symlink or has another owner or mode). It sits next to the homes, so it is on the same file system and inside none of them. There the folder and everything in it are handed to the subscription's user (owners changed with `lchown`, so a symlink is never followed), and then the folder is moved into `home` with a single `renameat2(RENAME_NOREPLACE)` relative to the opened `home`: it appears complete or not at all, never replaces an entry (a folder of that name created meanwhile makes the restore fail with "already exists") and never follows a symlink. Only when that rename is not possible (`home` on another file system than its files root, or a kernel older than 3.15) does Relical create the folder in `home` and fill it there, after checking that what it opened is the empty, root-owned, mode 0700 directory it just made; anything else (the user having swapped it for another directory) stops the restore without touching it. Then:

- `files`: the snapshot is restored with `restic restore` into the staging directory, keeping its layout under `home`: `--path httpdocs` gives `restored-…/httpdocs/`. Set-user-id and set-group-id bits are cleared from files and directories, device nodes, fifos and sockets are left out (a Plesk chroot webspace holds some under `dev/`), and the result lists them as `dropped` (paths relative to `restored_to`, at most 100 and then `... and N more`). On the copy path (another file system), modes and owners are kept and times are not.
- `db`: the dump (`/<name>.sql` in a snapshot tagged `db:<name>`) is streamed with `restic dump` into a temporary file (with a random suffix) in the staging folder, and renamed to `<name>.sql` (mode 0600, owned by the user) once complete; a failed dump leaves nothing in `home`. The database does not have to be in the current inventory, so a database deleted since can still be restored: a `db:<name>` snapshot in the subscription's own repository is enough, because only a backup of that subscription's database can have written it. The name must still pass the inventory's database name rule. The dump is never imported.
- `panel-config`: the file is streamed with `restic dump` into a temporary file with a random suffix in `<state_dir>/restore`, then renamed, without replacing anything, to `panel-config-<snapshot date>-<short id>.<ext>` (mode 0600, root). Relical never runs `plesk bin pleskrestore`: the administrator restores from the file with it, giving the `_server` key as `PLESK_BACKUP_PASSWORD` when `encrypt_with_repo_key` is on, and deletes the file afterwards.

As for mail, a second restore of the same snapshot is refused while its `restored-…` folder (or panel configuration file) exists; delete or rename it first.

A restore that is killed (SIGKILL, out of memory, power loss) leaves its staging behind and, on the usual path, nothing in `home`. On the fallback path (`home` on another file system, or no `renameat2`) the folder is created in `home` first, so a restore killed while filling it leaves a partial `restored-…` folder there, owned by root with mode 0700, which the customer cannot remove; restoring the same snapshot again is then refused with an error that asks them to have the server's administrator remove it. Every restore holds an exclusive `flock` on its own staging directory while it runs. Every restore, and every `backup --all` after it takes the run lock, removes staging older than 24 hours whose lock nobody holds (so a restore that runs for more than a day keeps its staging): everything in each `<files root>/.relical/`, and mail staging (`run-*`), staging from earlier builds (`files-*`) and temporary `.*.part` files in `<state_dir>/restore`.

### Archived mail

`archive-restore` brings archived mail of one archived mailbox (`--from`, its number in `archive-status`) back into a new folder of a live mailbox (`--into`, a login `local@domain`): the same mailbox or another mailbox of the archive's subscription; from a held archive (named by `--archive`, which a held archive needs) or one of several archives that claim one domain, a mailbox of any subscription. Nothing in the target mailbox is changed. What comes back:

- everything the archive holds of that mailbox (the default), every message under the folder it was last in;
- one folder (`--folder-guid`, from `archive-points`), under all of its names;
- the mailbox as it was after one run (`--as-at`, a run id from `archive-points`);
- any of these limited to mail received from `--since` and before `--before` (unix seconds).

The new folder is `Restored archive <date> <id>` after `mail_folder_prefix`, or `Restored archive of <source local part> <date> <id>` in another mailbox than the source (the source mailbox's local part with each dot as a hyphen: `alice` for `alice@example.test`); each folder of the source lands below it, and the source's INBOX as `<new folder>.INBOX`. Each message gets the last flags the archive recorded. `--request` gives the restore an id (`<UTC YYYYMMDDHHMMSS>-<24 hex digits>`, as a panel names its restore records); without it the core makes one. The new folders are registered as restore folders, so removal never takes from them, and the domain's archive copies them again (so mail brought back from a held archive no longer depends on it).

A restore is refused before anything is restored when the archive is frozen, the target is outside the archive's subscription where that rule applies, the target belongs to another account than the archive records (unless `--other-account-ok --confirm-account <that account's login>`), the target folder exists, the mailbox lock is held past 2 minutes, nothing matches, or the target would go over its quota or its quota cannot be read (unless `--ignore-quota`, which the extension offers only to administrators), or there is too little space.

Unlike a mail restore from a backup, which removes an incomplete folder, an archive restore keeps what arrived: every message is fetched from its snapshot and checked against its hash, and a restore where any message did not arrive or any folder came back short exits 1 with the document plus `error`, listing each message not restored with the reason (`read-back mismatch`, `missing from snapshot`, `snapshot not in the repository`, `snapshot could not be read`) and each short folder with its counts. An archive restore can be many gigabytes, and its result says exactly what is missing. When nothing could be fetched, nothing is imported.

## Configuration

Copy `packaging/config.example.json` to `/etc/relical/config.json` and set mode `0600`; Relical refuses a configuration readable by others and, when it runs as root, one not owned by root (its owner chooses the commands Relical runs as root). Unknown keys are rejected. The main settings:

- `version`: must be `2`. A version 1 configuration (with `domains` and `{domain}` repositories) is refused; there is no automatic migration.
- `server_id` (required): the host name every backup is recorded under (`restic backup --host`). It is only a label: `snapshots`, `ls`, restores and `forget` see every snapshot in a subscription's repository, whichever `server_id` made it, so changing it, or moving a subscription to another server that writes to the same repository, hides nothing and leaves nothing unpruned.
- `roots`: the directories inventory paths must lie under: `files` (default `["/var/www/vhosts"]`) and `mail` (default `["/var/qmail/mailnames"]`).
- `mailbox_pattern`: where a mail domain's mailboxes live, with `{domain}` and `{mailbox}` once each, under a mail root (default `/var/qmail/mailnames/{domain}/{mailbox}/Maildir`, the Plesk layout).
- `mail_folder_prefix`: the prefix of Dovecot's inbox namespace, put in front of the `Restored <date> <id>` folder a mail restore creates. Plesk's Dovecot needs `"INBOX."` (its folders are `INBOX.Sent` and the like); empty (the default) suits Dovecot's default namespace. A `--folder` given with this prefix (`INBOX.Sent`) is the same as without it (`Sent`).
- `destinations`: named restic repositories. `repository` must contain `{subscription}` once, so each subscription gets its own repository (the panel configuration uses the name `_server`); `env` holds the variables restic needs to reach it. For an `sftp:` repository, `sftp_args` (one line) is passed to restic as `-o sftp.args=<value>`, for example `-p 23 -i /etc/relical/ssh/id_ed25519`. restic splits the value on spaces and cannot quote, so it must not contain `"` and no path in it may contain a space; commas are kept. When an `sftp://host:port/` repository URL carries a port, `sftp_args` must not set one as well (`-p` or `-o Port`). `{subscription}` must be a whole path component of the repository (after `/` or `:`, followed by `/` or the end). `default_destination` applies to every subscription that does not name its own `destination`.

  Email archiving adds to a destination `archive_repository`, where its archives live: it contains `{archive}` once, ends in `/_archive/{archive}`, has the same scheme and server (for `sftp:`, the same user, host and port) as `repository`, and its base (the part before `/_archive/{archive}`) may not lie at or below any expansion of a `repository` of that server, so a backup can never reach an archive. No `repository` may have `_archive` or `_escrow` as a path component, and neither path may have an empty, `.` or `..` component. The base also holds the key escrow (`<base>/_escrow/<server_id>/`). Every destination an archive uses needs one. `owner` is `provider` (the default; `client` is for the client's own destinations of a later release, never in `config.json`). `env` may not set `RESTIC_REPOSITORY`, `RESTIC_REPOSITORY_FILE`, `RESTIC_PASSWORD`, `RESTIC_PASSWORD_FILE`, `RESTIC_PASSWORD_COMMAND`, `RESTIC_CACHE_DIR`, `TMPDIR`, `PATH` or `RESTIC_HOST`, which Relical sets itself (`RESTIC_HOST` would hide the snapshots of an earlier `server_id`).

  `sftp_args` may hold only options: `-4 -6 -C -q -v`; `-p`, `-i`, `-c` and `-m` with a value; `-F /dev/null`; and `-o Key=Value` with one of the keys `Port`, `IdentityFile`, `IdentitiesOnly`, `UserKnownHostsFile`, `StrictHostKeyChecking`, `BatchMode`, `ConnectTimeout`, `ConnectionAttempts`, `ServerAliveInterval`, `ServerAliveCountMax`, `TCPKeepAlive`, `Compression`, `Ciphers`, `MACs`, `KexAlgorithms`, `HostKeyAlgorithms`, `PubkeyAcceptedAlgorithms`, `PubkeyAcceptedKeyTypes`, `AddressFamily`, `IPQoS`, `RekeyLimit`, `LogLevel`, `CheckHostIP`, `PreferredAuthentications`, `PubkeyAuthentication`, `PasswordAuthentication`, `KbdInteractiveAuthentication`; no quote, backslash, bare word or control character but a tab. Anything that could take ssh to another server, account or host key, or run a program (`-l`, `-J`, `-W`, forwarding, `HostName`, `ProxyCommand`, `ProxyJump`, `User`, `LocalCommand` and the like), is refused when the configuration loads. Every ssh and sftp command Relical runs starts with `-F /dev/null`, added first when `sftp_args` lacks it, so root's own ssh configuration (`/root/.ssh/config`, `/etc/ssh/ssh_config`) can never add an identity or a proxy; every option needed is given in `sftp_args`. This also applies to the backups. An `sftp:` host must be lower-case letters, digits, dots and hyphens (no trailing dot, no label ending in `-`) or an IPv4 address, and a user `^[a-z0-9_][a-z0-9_.-]{0,63}$`.
- `prune` (required in each destination, `"local"` or `"remote"`): `local` runs `forget --prune` from this server. `remote` is for append-only destinations (for example rest-server with `--append-only`): the server cannot delete there, so `relical forget` does nothing but report that pruning runs on the destination host. Its note gives, per repository, the exact command the destination host must run, with that subscription's retention, `--group-by tags`, `--keep-tag archive` and `--keep-tag relical-job` (for example `restic forget --group-by tags --keep-daily 14 --keep-weekly 8 --keep-monthly 12 --keep-tag archive --keep-tag relical-job --prune`, with `--keep-last N` before `--keep-tag` when `retention.last` is above 0); without `--group-by tags`, restic groups by host and paths, and the mail, files and database snapshots would not be kept as intended. Every `forget` Relical runs keeps snapshots tagged `archive`, and the forget of `--subscription` and `--all` also keeps every job's snapshots (tagged `relical-job`), which only that job's own `forget --job` thins. A subscription with none of the features mail, files or db is still forgotten once its repository has a key, so its existing snapshots are thinned to its retention (note "no backup unit; retention still applies to existing snapshots"). When restic finds no repository at the subscription's destination (exit 10 on the `unlock` that starts every `forget` and `check`), the result fails, as it always has: the repository behind the key is lost or unreachable. The one exception is a subscription that a job covers at another destination: a job's run gives a key to every subscription it covers, while their repositories are made only at the job's destination, so there the result is OK with the note "no repository at this destination; this subscription's copies are at its job's destination". They do not all go: restic's `--keep-daily`, `--keep-weekly` and `--keep-monthly` count the last days, weeks and months that have a snapshot, not time back from today, so once no new snapshots arrive the newest of them are kept.
- `retention`: snapshots to keep (daily, weekly, monthly; default 14, 8, 12), and `last` (0 to 10,000, default 0): the latest snapshots kept whatever their age, which a client's choice of backup copies sets per subscription. A subscription's own `retention` overrides it.
- `limit_upload_kib` and `low_priority`: limit upload bandwidth and run restic under `nice` and `ionice`.
- `mysql.defaults_file`: the MySQL client options file (mode 0600, owned by root, not a symlink) used for database dumps. `mysqldump_bin` names the `mysqldump` binary (default `/usr/bin/mysqldump`). `restic_bin`, `doveadm_bin` and `mysqldump_bin` must be clean absolute paths when given; left out, `restic` and `doveadm` are found on `PATH`.
- `keys_dir`: a random restic password per subscription is created here on the first backup (`<subscription>.key`, mode 0600). Create the directory beforehand with mode 0700; `state_dir` is created automatically. Losing a key loses that subscription's backups, so keep a copy somewhere safe. The panel configuration's key is `_server.key`; with `encrypt_with_repo_key` it is also the password of the Plesk backups inside that repository. `state_dir` holds `staging/` (mode 0700), where the panel configuration is written for the moment it takes to back it up, and `tmp/` (mode 0700), restic's `TMPDIR` (a `check` builds its temporary cache there rather than in `/tmp`).
- Repository owners: on a subscription's first backup, its inventory `id` is written next to its key (`<subscription>.id`, mode 0600). Every later `backup`, `snapshots`, `restore`, `forget` and `check` compares the inventory's id with it and refuses on a mismatch, naming both ids. This stops a subscription that reuses a name (a deleted subscription's name taken by a new customer, or a rename onto an old name) from writing into, or restoring from, the previous owner's repository. To give the name a new repository, move the old `.key` and `.id` files and the repository itself aside; Relical never deletes them. The `_server` repository records the owner id `_server`. A subscription without an `id` (possible only in a static inventory) records no owner, so its repository has no protection against a reused name.

  A repository can have a key but no `.id` file: it was first backed up from a static inventory without ids, or by a build from before owner files. With a static inventory, the first subscription with an id to use it is recorded as its owner, as before. With `inventory_command`, Relical refuses such a repository (backup, snapshots, restore, forget and check), because it may be an earlier subscription's of the same name; when it is this subscription's, run `relical adopt --subscription S` once. `adopt` confirms that the repository opens with the key, then records the inventory's id; it never creates a key or a repository and never replaces a recorded owner.
- `archive` (all optional; the defaults are shown in `docs/contract/0.3.0.md`, 4.1): `stage_dir`, the root-only directory messages are hard-linked into while they are archived (directly below a mail root, named `.<letters, digits or ->`; default `.relical-archive` below the first `roots.mail`, so it is on the mailboxes' file system); `batch_max_bytes` (8 GiB) and `batch_max_contents` (50,000), the size of one snapshot; `run_budget_bytes` (32 GiB), what one archive copies in one run; `max_run_hours` (20), after which no new batch starts; `hold_days` (365), how long a held archive is kept before it can be purged; `auto_purge` (false), purging held archives from the hourly run; `check_parts` (12), the weeks in which every pack is read once; `checkpoint_every_batches` (20); `expunge_batch` (500), the messages one expunge takes; `removal_cap_messages` (5,000) and `removal_cap_percent` (10), the most one removal takes from a mailbox; `removal_grace_hours` (24); `max_clock_skew_seconds` (3,600), how far the server's clock and the destination's may differ before removal refuses; `doveadm_timeout_seconds` (600). Each value is checked against its range; a value given as 0 is refused, never read as the default.
- `escrow`: `recipients` (0 to 10 age public keys, `age1...`), `destination` (empty for the default destination, which needs `archive_repository` while there are recipients), `keep_daily` (30) and `keep_monthly` (12) (see Key escrow).
- Relical asks Dovecot whether it stores folder names in UTF-8 (`doveadm config -h mailbox_list_utf8`) wherever it uses folder names, so there is no setting for it.

### Hetzner Storage Box

A Storage Box is reached over SFTP on port 23, with one sub-account per server so that no server can read or delete another's backups. Install the server's SSH key in the sub-account and pin the Storage Box's host key in a `known_hosts` file, then:

    "destinations": {
      "storagebox": {
        "repository": "sftp:u000000-sub1@u000000-sub1.your-storagebox.example:relical/{subscription}",
        "archive_repository": "sftp:u000000-sub1@u000000-sub1.your-storagebox.example:relical/_archive/{archive}",
        "env": {},
        "sftp_args": "-F /dev/null -p 23 -i /etc/relical/ssh/id_ed25519 -o IdentitiesOnly=yes -o UserKnownHostsFile=/etc/relical/ssh/known_hosts -o StrictHostKeyChecking=yes -o ConnectTimeout=30 -o ServerAliveInterval=30 -o ServerAliveCountMax=4 -o BatchMode=yes",
        "prune": "local"
      }
    }

`relical/{subscription}` is relative to the sub-account's home directory; the archives go to `relical/_archive/<archive id>` and the key escrow to `relical/_escrow/<server_id>/` beside the backups. `packaging/config.example.json` carries this destination as `storagebox`, its `default_destination`, beside an append-only rest-server one (`restserver`) that has no `archive_repository` and so holds backups only; set `default_destination` to the one in use, and keep it one with an `archive_repository` where domains are archived. `StrictHostKeyChecking=yes` refuses a host key that is not in `known_hosts`, rather than trusting it on first use. `ConnectTimeout`, `ServerAliveInterval` and `ServerAliveCountMax` stop a Storage Box that accepts the connection and never answers, or a session that stalls, from hanging the run; `BatchMode=yes` stops ssh from ever waiting for a password. Relical adds these four options (`-o ConnectTimeout=30 -o ServerAliveInterval=30 -o ServerAliveCountMax=4 -o BatchMode=yes`) to every `sftp:` destination whose `sftp_args` do not set them, so they apply even when left out.

In `--all` runs (`backup`, `forget` and `check`), a destination that three subscriptions in a row could not reach (restic or ssh reports a refused, reset or timed-out connection, or the SFTP session could not start) is given up on: the remaining subscriptions on it fail at once with "destination NAME unreachable; not tried", and restic is not run for them. Any subscription that reaches the destination resets the count. The nightly unit also stops a run that is still going after 20 hours (`TimeoutStartSec=20h`).

A Storage Box cannot run rest-server, so there is no append-only mode: the server's key can delete snapshots, and `prune` is `local`. Protection against deletion by a compromised server comes from the Storage Box itself: its own snapshots (enable automatic snapshots in the Storage Box settings, kept for longer than an attacker is likely to go unnoticed) and the separation of per-server sub-accounts. Where a destination that refuses deletion is needed, use rest-server with `--append-only` and `prune: remote` instead.

### The inventory

The inventory says which subscriptions are covered. It is given in one of two ways, never both:

- statically, in the configuration, as `subscriptions` (and optionally `server`), as in `packaging/config.example.json`;
- or by a panel adapter, as `inventory_command`: a command (first element an absolute path) that Relical runs as root before every command that needs the inventory, and whose standard output is the inventory JSON. The Plesk extension writes:

      "inventory_command": ["/opt/psa/admin/sbin/modules/relical/relical-root", "inventory.php"]

  The output must be `{"version": 2, "subscriptions": [...]}`, optionally with `server` (unless the configuration has one) and `skipped`; every subscription must have an `id`. The command runs with `PATH` as its only environment variable, in its own process group. It gets 60 seconds and at most 16 MiB of output; on a timeout the whole process group is killed. A non-zero exit fails the run with its exit code and standard error.

Each subscription has:

- `name`: the subscription's main domain (lower case), which names its repository and key; `_server` is reserved. `id` is the panel's stable id, which ties the repository to the subscription (see Repository owners); required from `inventory_command`, optional in a static inventory.
- `renamed_from`: the subscription's previous name, when the panel renamed it (two subscriptions cannot give the same one). Backups then go to a new repository under the new name; the old repository is left as it is, and `relical inventory` lists the rename under `renamed`.
- `features`: which units are backed up: `mail`, `files`, `db`.
- `mail_domains`: the domains whose mailboxes belong to the subscription. A mail domain belongs to one subscription only, and may not be another subscription's name.
- `sys_user`, `uid`, `gid`, `home`: the system user (lower case, digits, `_`, `-` and `.`, not starting with `-` or `.`, at most 32 characters) and webspace root, which file and database restores write into. They may be left empty (uid and gid 0) only when `features` does not contain `files`: mail and database backups need no webspace, but a database restore of a subscription without one is refused ("nowhere to restore to"). `home` must be `<files root>/<name>`; no two subscriptions' homes may be equal or nested. `uid` and `gid` must be those of `sys_user` on the system: they are not checked against it here; file and database restores check them before writing.
- `files`: the backed-up directories (usually `[home]`), each equal to `home` or under it; `file_excludes`: patterns relative to each of them (default `logs/**`, `statistics/logs/**`, `tmp/**`, `.cagefs/**`, `restored-*`). `restored-*` keeps restored copies, which are earlier backups, out of the next backups; a list given by the inventory replaces the default, so an adapter that sends its own should include it. The restore staging directory `<files root>/.relical/` is outside every home, so no files backup ever includes it.
- `databases`: `{"type": "mysql", "name": "..."}` entries. A name is 1 to 64 of `A-Z a-z 0-9 _ $ -` and starts with a letter, a digit or `_`, so that it can never be read as a `mysqldump` option. A database (type and name) may be listed by one subscription only, and MySQL's and the panel's own databases are refused: `mysql`, `information_schema`, `performance_schema`, `sys`, `psa`, `apsc`, `horde`, `roundcubemail`, `atmail`, `sitebuilder5` and any name starting with `phpmyadmin` (compared without regard to case). Dumps run with the administrator's credentials, so either mistake would put another customer's, or every customer's, data into one subscription's repository.
- `destination` and `retention`: overrides of the defaults, or empty and `null`. `retention` may carry `last`.

For email archiving, a subscription also has:

- `archive`: `null`, or the subscription's archive settings: `mode` (`copy` or `copy-delete`), `age_days` (30 to 36,500), `keep_flagged`, `interval_hours` (6, 12 or 24), `destination` (empty for the default, else a destination with `archive_repository`), `single_copy_ack`, and `domains`: 1 to 1,000 archived domains, each with the panel's `id` and `guid` of the domain, its `name` (one of the subscription's `mail_domains`), `state` (`active` or `frozen`), `enabled_by` (what switched it on: `admin`, `api`, `plan`) and `frozen_by` (`panel`, `admin`, `api`; not empty exactly when frozen, and `panel` exactly when the subscription is suspended). Every key is required. An `archive` object that breaks a rule fails only the subscription's archiving ("archive settings invalid: ..."), never its backups, and no archive it named is held because of it.
- `panel_status` (`active` or `suspended`) and `owner` (`id`, `login`, `type`: `admin`, `reseller` or `customer`, the account the subscription belongs to), both required with `archive`.
- `features` may be `[]` when `archive` lists a domain: a subscription that is archived only.

The inventory also has `domains_off`: every live domain of the panel that is in no `archive.domains`, as `{guid, name, off_by}`, `off_by` naming who switched its archiving off (`admin`, `api`, `client`; empty when nothing switched it on). A purge reads it to know whether a held archive's domain is still live and how it was switched off; an inventory without it never purges. A domain whose GUID is listed twice, or both here and in an `archive.domains`, is treated as live with an unknown state. `skipped` entries may carry `id` (the subscription's) and `guids` (the domain GUIDs the adapter knows for it): while an invalid entry names a domain, that domain's archive is neither held nor purged, and an invalid entry whose domains are unknown blocks every hold for that run. The rules in full are in [docs/contract/0.3.0.md](docs/contract/0.3.0.md), section 4.2.

A subscription that breaks any of these rules is left out of the inventory, with the reasons, and the others still load: it is listed under `skipped` with `"invalid": true` and a `reason` that starts with "invalid inventory entry", is not backed up, restored or listed, fails each `--all` run (exit `1`, without a state file entry), and has a failed row (unit `inventory`) in `report` until the entry is fixed. A conflict between two subscriptions (the same name, id, mail domain or database, a mail domain that is another subscription's name, equal or nested homes, or the same `renamed_from`) leaves both out. So one wrong entry, such as a database whose name is reserved, never stops the backups and restores of every other subscription. Only a `server` that fails validation, or output that is not the inventory's JSON shape, stops the command.

`server` describes the panel's own configuration backup: `features` (`["panel-config"]`), `config_command` (first element an absolute path, `{output}` exactly once, where the command must write the file), `config_ext` (the file's extension, 1-8 lower-case letters or digits) and `encrypt_with_repo_key` (default `true`; see the `panel-config` unit under Commands). `skipped`, from an adapter, lists subscriptions it left out (names, or objects with `name`, `reason` and optionally `invalid`); it is informational, and `report` and the run log list it. An entry with `"invalid": true` is the exception: the adapter knows of the subscription but could not describe it (the panel failed to report it), so it counts as a failure exactly like an invalid entry above (a failed result in each `--all` run, exit `1`, a failed `report` row with unit `inventory`). Such an entry can also name a subscription that is still listed, for a part of it that cannot be backed up (for Plesk, the website files of a hosted webspace whose system user or home Plesk cannot report); its failed result then ends with "; the rest of the subscription is in this run" instead of "; left out of this run". Any other skip does not fail the run (it does not change the exit code, so it starts no failure notice): the skipped subscriptions are shown in the `skipped` list of `report`, in the run log's `skipped` line of each `--all` run, and, as a count, on the panel extension's settings page (for Plesk, "Skipped in the last report").

## Scheduling

`packaging/systemd` holds a nightly backup and a weekly check as systemd units and timers, which run `/usr/local/lib/relical/relical` with the default configuration `/etc/relical/config.json`. Both timers use the server's local time: the backup starts between 01:00 and 01:30 daily (`RandomizedDelaySec=30min`), the check on Sunday at 03:00, which reads back 5% of each repository's data. A run missed while the server was off starts at the next boot (`Persistent=true`). Override the times with `systemctl edit relical-backup.timer` or `relical-check.timer`. `relical backup --all` applies retention itself once every subscription has been backed up (its `forget` results are part of its output), also when some backups failed, so the unit runs nothing else. Stopping the backup (`systemctl stop relical-backup`, a reboot, or `TimeoutStartSec=20h` running out) sends SIGTERM: Relical stops restic (which gets 60 seconds to remove its lock), records the results it has, skips retention and exits with code `4`; `TimeoutStopSec=15min` bounds that. Both services list `4` in `SuccessExitStatus=`, so `systemctl stop` or a reboot does not mark the unit failed (and does not start any `OnFailure=` notice), while a run ended by `TimeoutStartSec=` is still a failure. Retention then runs again at the end of the next complete run. The weekly check has the same `TimeoutStartSec=20h` and `TimeoutStopSec=15min`, so a check that hangs is stopped before the next one. Both services run with `Nice=19` and `IOSchedulingClass=idle`. If the weekly check starts while a backup is still running, `check --all` waits up to 2 hours for Relical's run lock (every other command that takes it fails at once); after that it fails and is not retried until the next week. It also holds the hourly email archive run (`relical-archive.timer` at five past each hour within 5 minutes, `archive --due`, `TimeoutStartSec=21h`) and the daily key escrow upload (`relical-escrow.timer` at 05:30 within 15 minutes, `escrow`), with the same `SuccessExitStatus=4`, `Nice=19` and `IOSchedulingClass=idle`; the Plesk extension installs the same two pairs of units, which add only an `OnFailure=` notice.

`packaging/systemd` also holds the email archive run and the key escrow upload. `relical-archive.timer` starts `relical-archive.service` (`archive --due`) every hour at five past (`RandomizedDelaySec=5min`, `Persistent=true`); a run still going when the timer fires again is left alone. Each run copies only the archives that are due by their interval, so a long first pass or a 20-hour nightly backup never delays the others; it starts no batch after `archive.max_run_hours`, and systemd stops it after 21 hours (`TimeoutStartSec=21h`). `relical-escrow.timer` starts `relical-escrow.service` (`escrow`) every day at 05:30 (`RandomizedDelaySec=15min`); an archive run that created a new archive key uploads the keys at its end as well. Both run at `Nice=19` and `IOSchedulingClass=idle`, list exit `4` in `SuccessExitStatus=` and are skipped while there is no `/etc/relical/config.json`.

## Key escrow

Every archive key is needed to read its archive, and copy and delete leaves the archive as the only copy of the mail it removed. Key escrow keeps an encrypted copy of every key away from the server: `relical escrow` writes a tar of `keys_dir` (the backup keys and owner files, the archive keys and owner files, and those of purged archives), preceded by `MANIFEST.json` with each file's size, mode and SHA-256, encrypted with [age](https://age-encryption.org) to every `escrow.recipients` key, and uploads it outside every repository, to `<base>/_escrow/<server_id>/relical-keys-<server_id>-<UTC time>.tar.age` of the escrow destination. The upload goes under a `.part-` name, is renamed, then read back and compared byte for byte; only then is it recorded in `<state_dir>/escrow.json` (the bundle's name, time, recipients and the SHA-256 of every key file). Removal from an archive needs that archive's key, with its current hash, in this record. A bundle with the same files and recipients as the last verified one is uploaded again only after 7 days. After each verified upload the newest `keep_daily` bundles and the first of each of the last `keep_monthly` months are kept and the others removed, never the one just uploaded. `escrow --dry-run` reads and hashes the keys and says what would be uploaded, and uploads nothing. With no recipient, `escrow` fails once a day with "key escrow is not configured", copy and delete cannot be chosen in Relical for Plesk, and no mail is removed. `report` warns when there has been no verified upload for 48 hours.

The key pair is made away from the server: `relical escrow-keygen` (the core binary is static and needs no configuration) or `age-keygen` prints a public key (`age1...`) and a secret identity (`AGE-SECRET-KEY-1...`) once and stores nothing. Keep the identity in a password manager and give Relical only the public key. To change keys, add the new recipient, wait for a verified upload with both, then remove the old one; keep the old identity for `keep_monthly` months, until the bundles made only for it have aged out.

To recover the keys on a new server:

1. Fetch the newest bundle from `<base>/_escrow/<server_id>/` with the destination owner's access.
2. On your own computer: `relical escrow-decrypt --identity key.txt --in relical-keys-....tar.age --out ./keys-restore` (the directory must be empty or not exist), which checks every file against `MANIFEST.json`; `age -d -i key.txt relical-keys-....tar.age | tar -x` does the same without the check.
3. Copy `keys-restore/keys/` to `/etc/relical/keys` on the new server (root, files 0600, directories 0700) before Relical is installed, so the hourly archive run cannot create a second archive for a domain whose owner file is not there yet. Where Relical is already installed, run `systemctl disable --now relical-archive.timer` first and enable it again after copying.
4. Install Relical and configure the same destination.
5. Run `relical archive-rebuild --archive <id>` for each archive (`ls /etc/relical/keys/archive/*.owner`); a new `server_id` is fine, since the rebuild learns every earlier run from the manifests. A backup repository whose subscription has a new id is refused, naming both ids (see Repository owners): once you are sure it is that subscription's, move its `<subscription>.id` aside and run `relical adopt --subscription S`. Archives whose domain GUID changed in a migration are held; give each to its domain with `relical archive-adopt` (`archive-list --held` lists them by their last name and account).

Licensed GPLv3.

## Support this project

Relical is free software from Noiz. If it is useful to you, the main way to support its development is a donation in Monero (XMR):

```text
44BtMn9izxH8mK2yFbSdY6Di7TNobkLbnHdZ6gZQjukCME5vsNhtPRtH4TcVkDHKHLhSpAJbsjv8gCdYuSZVMpXgMkUC1hV
```

You can also help by reporting bugs, sending fixes or starring the repository.
