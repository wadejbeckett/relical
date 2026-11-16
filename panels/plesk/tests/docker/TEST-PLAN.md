# Docker Plesk test plan

What the test in the `plesk/plesk` image (plan Task 10) must confirm, beyond
what PHPUnit covers. Each line names the assumption and where it lives.

## Run of 29 October 2026

`run.sh` passed end to end against `plesk/plesk:latest` (Plesk Obsidian
18.0.81.4 on Ubuntu 24.04, Dovecot 2.4.5, MariaDB 10.11, the image's trial
licence: one domain, one customer) with `atmoz/sftp:alpine` on port 2222 as
the Storage Box. Repeat it with:

    make plesk-ext && panels/plesk/tests/docker/run.sh    # KEEP=1 keeps the containers

What it needed on this workstation:

- systemd in the container: on a cgroup v2 host the image's documented
  command (`-v /sys/fs/cgroup:/sys/fs/cgroup:ro`) exits at once (status
  255); `--cgroupns=host -v /sys/fs/cgroup:/sys/fs/cgroup:rw` boots it, and
  systemctl works, so no "no systemd" mode was needed.
- `openssh-client` installed in the container with apt: the image has no
  `ssh`, `sftp`, `ssh-keyscan` or `ssh-keygen`.
- The Plesk UI pages (`/cp/...`, `/smb/...`) redirect to the EULA until it
  is accepted; this test does not accept it, so the "Backups" button and the
  Permissions tab were not seen. The extension's own pages are not gated and
  were tested with sessions from `plesk login <user>`.

Defects found and fixed (each with a commit and, where a unit test can pin
it, a test): root scripts did not run as root (`extension --exec` and the
install hooks run as psaadm: now `sbin/relical-root`); saving the settings
never reloaded systemd; redirects repeated the base URL; mail restores
failed on Dovecot 2.4 and on Plesk's `INBOX.` namespace (core); a
subdomain without mail was reported as skipped; whole-webspace restores
failed on a chroot webspace's device nodes (core, Part A); `restored-*`
copies were backed up by the extension's excludes; the services did not
run at idle priority.

Legend: [x] checked here (the result says what was and was not covered),
[~] not or only partly testable here, with the reason.

## Plesk SDK bootstrap

- [x] `pm_Context` in lifecycle scripts: `post-install.php` and
      `pre-uninstall.php` run on install, upgrade and removal with
      `pm_Context::init('relical')` already called by the script, and
      `pm_Settings::get()` works in post-install (it reads the backup time).
      Also confirm that calling `init()` when Plesk has already set the
      context is harmless. (Header of every `plib/scripts/*.php`.)
      **Result (2026-10-29):** Confirmed, with a change. Plesk sets the module context for every script (`pm_Context::getModuleId()` is `relical` under `--exec` without `init()`), and calling `init('relical')` again is harmless. `pm_Settings::get()` works in post-install. But Plesk runs post-install and pre-uninstall as the panel user `psaadm`, not root, so the first install failed with "post-install must run as root". Fixed: the package ships `sbin/relical-root` and the hooks hand themselves to it (see the next item).
- [x] The same for `plesk bin extension --exec relical <script>` run as root
      from the web UI: `write-config.php`, `install-timers.php`, `cli.php`,
      `inventory.php`, `hostkey.php`, `probe.php`, `overview.php`,
      `log-tail.php`.
      **Result (2026-10-29):** Refuted, fixed. `plesk bin extension --exec` runs every script as `psaadm` (`posix_geteuid()` 999), even when root starts it, through `sh -c '/opt/psa/admin/bin/php' -dauto_prepend_file=sdk.php <script> 2>&1` (stderr merged into stdout). Root work now goes through `sbin/relical-root`, which Plesk installs under `/opt/psa/admin/sbin/modules/relical/` with a `mod_wrapper` link in `/opt/psa/admin/bin/modules/relical/` (the path `pm_ApiCli::callSbin` uses; checked: it runs as uid 0 from the web and from the CLI, with arguments, environment and stdin). relical-root starts `/opt/psa/admin/bin/php -dauto_prepend_file=sdk.php <script>` as root, where the SDK works (`pm_Settings`, `pm_Domain`, `pm_ApiRpc`, `getVarDir()`). Every listed script ran as root this way, and also through `plesk bin extension --exec` (the script hands itself to relical-root: `ScriptIO::requireRoot`; write-config.php and inventory.php now do too). The core's `inventory_command` is now `relical-root inventory.php`. Side note: `pm_Domain::getPlanItems()` in a CLI script logs "Call to a member function getParam() on null" twice in panel.log (Plesk's own noise) but returns the right items.

## Install, upgrade and removal

- [x] A fresh install and an upgrade print every step; both binaries are
      staged as `.relical.new` and `.restic.new` and renamed into place.
      **Result (2026-10-29):** Confirmed for the steps and staging: run as root through relical-root, post-install prints every step, `stage .relical.new`/`.restic.new`, then the renames; the installed binaries match `SHA256SUMS` (run.sh). `plesk bin extension -i` itself prints only "The extension was successfully installed"; the step list shows in panel.log only on failure. A re-run as `post-install.php upgrade 0.2.0` finishes ("Relical: done").
- [x] Invalid saved settings stop post-install before anything changes.
      **Result (2026-10-29):** Confirmed: `sftp_port` set to 0 makes post-install stop with "Storage Box port must be between 1 and 65535" before any step; config.json is unchanged (run.sh step 8). The message does not use the "Nothing was changed" wording, because the settings are checked before the plan runs.
- [x] A failed install names the completed steps, the steps not done and
      `plesk bin extension --exec relical post-install.php`, and running
      that command finishes the install.
      **Result (2026-10-29):** Confirmed on the first install (missing `ssh-keygen`): "installation failed: none of /usr/bin/ssh-keygen, /bin/ssh-keygen exists" after the completed steps; running post-install again finished the install. The `plesk/plesk` image ships without the OpenSSH client; the README now lists it as a requirement.
- [x] Removal with an extra file in `/usr/local/lib/relical` keeps the
      directory, names the file and still exits 0 (Plesk removes the
      extension).
      **Result (2026-10-29):** Confirmed: with `local-note.txt` in `/usr/local/lib/relical`, `plesk bin extension -u relical` exits 0, removes the binaries and units, keeps the directory with the file, and keeps `/etc/relical` and `/var/lib/relical`. Also seen: when pre-uninstall fails (the old build, as psaadm), Plesk removes the extension anyway and leaves the timers and binaries behind.

- [x] 0.3.0: the install creates the archive's directories root-only and
      writes nothing into `/etc/relical/keys` but the empty `archive`
      directory; a fresh install without settings writes neither the
      settings mirror nor `config.json.pre-0.3.0` (run.sh step 3).
      **Result (2026-11-06):** Confirmed (run.sh PASS with relical-0.3.0.zip).
- [x] 0.3.0: a refused saved setting says "the saved settings cannot be
      used: ...; nothing was changed"; the re-run as upgrade writes
      `/etc/relical/panel-settings.json` (0600 root) with the saved
      settings and keeps no `config.json.pre-0.3.0` of a 0.3.0
      configuration (run.sh step 10).
      **Result (2026-11-06):** Confirmed (run.sh PASS with relical-0.3.0.zip).
- [x] 0.3.0: removal keeps the settings mirror and Plesk drops its
      settings (an install with the mirror moved aside reads them empty);
      installing the package again with the mirror in place gives Plesk
      the saved values back, the configuration rendered from them is byte
      for byte the one before the removal, and the timers are enabled
      (run.sh step 10). `plesk bin extension -i` prints none of the
      installer's steps, so the values are read back through the SDK.
      **Result (2026-11-06):** Confirmed: after the removal an install
      without the mirror reads `sftp_user` and `sftp_port` empty; with the
      mirror they read `u000000-sub1` and `2222`, and `config.json` has the
      same sha256 as before the removal.

## Administrator screens

- [x] The web process (Plesk's panel user) runs root scripts through the
      utility `Paths::extensionCommand()` resolves (PRODUCT_ROOT_D's
      `bin/extension`, as Cloudflare DNS Sync's UI does on 18.0.81, else
      `/usr/sbin/plesk bin extension`) with `proc_open` in argv form, and
      the script runs as root. Note which form was used.
      **Result (2026-10-29):** Refuted, fixed (see Plesk SDK bootstrap): `<PRODUCT_ROOT_D>/bin/extension --exec` runs as the panel user. The screens now run `/opt/psa/admin/bin/modules/relical/relical-root <script> [args]` with `proc_open` in argv form (Paths::rootCommand, PRODUCT_ROOT_D `/opt/psa`); the scripts run as root (the settings page shows the root-only public key, overview, host key, probe and restores work).
- [x] `pm_Form_Simple` forms: the settings form shows the errors added with
      `addError()` after `isValid()`; a valid POST returns
      `{"redirect": ...}` and the status messages appear after it; a POST
      without Plesk's forgery token is refused; `hidden` and `radio`
      elements render and submit.
      **Result (2026-10-29):** Confirmed over HTTP with an admin session: an invalid port comes back as `{"formMessages":{"sftp_port":[...]}}`; a valid POST returns `{"redirect":"/modules/relical/"}` and the next page shows the status messages; a POST without `forgery_protection_token` is refused ("Session token has expired", HTTP 500); `hidden` and the `scope` radio render and submit. A save also exposed a defect: install-timers.php passed a `php://memory` stream to `proc_open`, so systemctl never ran and the old backup time stayed in force. Fixed (Process::run pipes such streams) and pinned.
- [x] An invalid GET `backup` or `adopt` redirects back with its message
      (`_redirect`); GET `probe` only shows the "Test connection" form.
      **Result (2026-10-29):** Refuted, fixed: `_redirect()` prepended the base URL, so the refusal went to `/modules/relical/index.php/modules/relical/`. Now `prependBase => false` (pinned by ControllerRedirectTest); an invalid GET `backup` redirects to `/modules/relical/` with its message. GET `probe` was not opened separately.
- [~] "Adopt repository" appears on a status row whose last error names
      `relical adopt`, and the POST records the owner so the next backup
      of that subscription runs.
      **Result (2026-10-29):** Not tested here: making the core refuse with "relical adopt" needs a repository without an owner file; the core's own tests cover adopt.
- [x] "Back up now" and "Run everything now" start a run that outlives the
      request (`... < /dev/null > /dev/null 2>&1 &`) and show up in the
      status table; a second click while it runs gets the "already in
      progress" message (`running.php` reads the core's flock from
      `/proc/locks`).
      **Result (2026-10-29):** Confirmed for "Run everything now": the POST starts `cli.php backup --all` as root detached from the request (seen in the process list after the response), and a second POST while it runs shows "A backup run is already in progress". "Back up now" for one subscription uses the same path and was not clicked separately.
- [x] GET `connection` runs nothing (no `ssh-keyscan` in the process
      list); its "Check connection" POST scans and comes back with the
      fingerprint in the URL; a fingerprint typed into the URL is shown but
      pins nothing unless the host really offers that key.
      **Result (2026-10-29):** Confirmed: GET `connection` shows only the form (no ssh-keyscan seen in the process list); its POST answers `{"redirect": ".../connection?fingerprint=SHA256:...&pinned=1"}`. The typed-fingerprint case was not tried over HTTP; HostKeyTest pins it.
- [x] "Check connection" against the SFTP container on a port other than
      22: `ssh-keyscan -p <port> -t ed25519 -T 10 <host>` prints
      `[host]:port ssh-ed25519 ...`, the fingerprint matches
      `ssh-keygen -l`, "Trust this host key" writes
      `/etc/relical/ssh/known_hosts` 0600, and a changed host key between
      scan and trust is refused.
      **Result (2026-10-29):** Confirmed against atmoz/sftp on port 2222 (`hostkey.php scan` and `trust`): the fingerprint equals `ssh-keygen -l` of the server's key, the pin is `[sftp.example.test]:2222 ssh-ed25519 ...` in `known_hosts` 0600 root, and a different fingerprint is refused with nothing written.
- [x] "Test connection" (a POST; `sftp -b -` running `pwd`, then
      `-ls "<path>"`) succeeds against the SFTP container once the public
      key is authorised, and fails with sftp's reason when it is not. A
      missing path still counts as connected and adds "does not exist yet"
      (sftp prints `Can't ls: "<path>" not found`). On a real Storage Box,
      confirm `pwd` and `ls` are accepted in sftp batch mode. (Task 8
      review finding 6: the plan's restic probe of `relical/_probe` became
      this sftp probe, which writes nothing.)
      **Result (2026-10-29):** Confirmed: before the key is authorised the probe reports sftp's reason ("Permission denied (publickey,password,keyboard-interactive)"); after, "Connected to u000000-sub1@sftp.example.test:relical (port 2222)". A missing path still counts as connected: "The path relical/missing does not exist yet; the first backup creates it." A real Storage Box's batch-mode `pwd`/`ls` was not tested here (no Storage Box).
- [x] Saving a new backup time rewrites `relical-backup.timer` and
      `systemctl list-timers` shows the new time.
      **Result (2026-10-29):** Confirmed after the memory-stream fix: saving 02:15 rewrites both timers and `systemctl show relical-backup.timer` gives `OnCalendar=*-*-* 02:15:00`; the check timer moves to Sunday 14:15.
- [x] The status table before any configuration shows the core's error, and
      the report block says the report is not available until the core has
      the `report` command (core Task 5).
      **Result (2026-10-29):** Confirmed: "No status yet: open /etc/relical/config.json: no such file or directory"; the report block says the report could not be made, with the same reason (the core has `report` now).
- [x] The log screen before the first run says there is no log yet.
      **Result (2026-10-29):** Confirmed: "There is no log yet: /var/lib/relical/relical.log is written by the first backup run."
- [~] Timing on a server with a few hundred subscriptions: how long
      `relical status` and `relical report` take inside `overview.php`
      (report runs `inventory_command`). The limits are 6 s and 12 s, the
      page waits 21 s; if report needs longer, the core should use the
      inventory of the last run instead (Task 9 review finding 6).
      **Result (2026-10-29):** Not testable here: the image's licence allows one domain and one customer (`lim_dom 1`, `lim_cl 1`). With one subscription `overview.php` answers well within its limits.

## Customer restore screens

- [~] Button visibility by coverage: with scope "plan items", the "Backups"
      button shows on a subscription whose plan (or add-on plan) carries
      `relical-mail` or `relical-web`, and not on one without; with scope
      "every subscription" it shows everywhere. Also on a subdomain's card
      (`site_id`), never on an alias. Confirm the parameter names Plesk
      passes with `contextParams` (`dom_id`, `site_id`, `alias_id`) and that
      `pm_Domain::getProperty('webspace_id')` gives the subscription of a
      subdomain (0 or its own id for a main domain).
      **Result (2026-10-29):** Partly. The plan items are `urn:ext:relical:plan-item-sdk:relical-mail` and `...:relical-web` in Plesk (registered on the first plan operation that names them, for example `plesk bin service_plan --add-custom-plan-item`), and `pm_Domain::getPlanItems()` returns the short keys `relical-mail` and `relical-web`, so keys with `-` work. Coverage by plan item works end to end (mail only gives a mail-only inventory and refuses the database screen; no item gives the not-included page). `contextParams` names: `dom_id` and `site_id` open the restore screens, `alias_id` is refused. `webspace_id` is 0 for the main domain and the subscription's id for a subdomain. The button itself could not be seen: every Plesk UI page redirects to the EULA, which this test does not accept; the extension's own pages are not gated.
- [x] A customer who opens `/modules/relical/index.php/restore/index?dom_id=<id>`
      for another customer's subscription (or `site_id` of another's site)
      gets "Permission denied" and no root script runs (check the process
      list or `plesk bin extension --exec` logging). An uncovered
      subscription of the customer's own shows the "not included in the
      plan" page. `_server` is never offered.
      **Result (2026-10-29):** Confirmed with customer cust1: while the subscription was the administrator's, the restore index (`dom_id`) and the subdomain (`site_id`) answered with a redirect whose page says "Permission denied", and no extension script ran. After `--change-owner` the customer's own page opens. The uncovered page says the plan does not include Relical. `_server` is never listed and `restore-run.php` refuses it.
- [x] Permission `relical_restore` (`plib/hooks/Permissions.php`): it
      shows on the Permissions tab of service plans and subscriptions, on
      by default; switched off, the Backups button disappears and the
      restore URL answers "Permission denied". Confirm that
      `pm_Client::hasPermission('relical_restore', $domain)` is the right
      name for an extension's permission (not a prefixed form).
      **Result (2026-10-29):** Confirmed: the permission is stored as `ext_permission_relical_relical_restore` (`plesk bin subscription_settings --update <sub> -ext_permission_relical_relical_restore false`); `pm_Client::hasPermission('relical_restore', $domain)` is the right name (true by default, false after switching it off); switched off, the customer's restore URL answers "Permission denied" while the administrator's still opens. The Permissions tab itself was not seen (EULA, as above).
- [x] Additional users: what `pm_Session::getClient()` returns for an
      additional user with a role (the user or the customer account);
      that a user limited to subscription A cannot open subscription B's
      restore page; and whether a role can withhold `relical_restore`.
      Record the behaviour here (Task 9 review finding 7).
      **Result (2026-10-29):** Recorded: for an additional user (role with mail management only, limited to example.test), `pm_Session::getClient()` returns the owning customer account (same id and login) with `isClient()` false, and `hasAccessToDomain()` and `hasPermission('relical_restore')` both false, so the restore screens refuse additional users. `plesk bin role` has no option for extension permissions; whether a role can grant it in the UI was not checked (EULA).
- [x] A customer cannot open the administrator screens
      (`IndexController::init` refuses non-admins).
      **Result (2026-10-29):** Confirmed: the customer's `index/index` redirects with "Permission denied", before and after owning the subscription.
- [x] Restore points: the index lists mail, files and database restore
      points with local dates; a subscription with no backup yet says so in
      plain words (no Storage Box host or repository in the message).
      **Result (2026-10-29):** Confirmed for the listing with dates ("1 restore point, the latest from 2026-10-29 06:42", files and database rows with date and reference). The no-backup-yet wording was not seen (the subscription was backed up before the screens were opened).
- [x] Mail end to end: the mailbox dropdown lists exactly the
      subscription's mailboxes (`cli.php mailboxes`); a restore of a whole
      mailbox and one of `INBOX` only each create a new folder
      `Restored <date> <id>` with the messages, and the status page says so;
      a second restore of the same point reports that the folder exists.
      **Result (2026-10-29):** Confirmed through restore-run.php as the screens start it, after a core fix: Dovecot 2.4.5 refused the `maildir:<copy>:INDEX=MEMORY` source, and Plesk's namespace (prefix `INBOX.`) refused a top-level `Restored ...` folder. Now a whole mailbox goes into `INBOX.Restored <date> <id>` (shown as "Restored <date> <id>" on the status page), INBOX only into `INBOX.Restored <date> <id>.INBOX`, and the same point again reports that the folder exists. The customer's mailbox dropdown lists exactly `alice@example.test`, and the restore point dropdown the three mail points.
- [x] Files end to end: browsing descends one level per click with a
      breadcrumb; "This folder" restores only that path, "Everything" the
      whole home directory, into `restored-<date>-<id>/` (0700, owned by the
      subscription's system user, not served by the website); File Manager
      shows it; a second restore of the same point is refused with the
      "already exists" message.
      **Result (2026-10-29):** Confirmed for the copies: `httpdocs` and the whole home directory restore into `restored-<date>-<id>/` (0700, the subscription's user), the same point again is refused with "already exists", and on a chroot webspace `dev/null`, `dev/random` and `dev/urandom` are left out and listed as `dropped` (the core used to refuse them). The files page lists the home directory without `logs/`, `tmp/` or `restored-*`. Breadcrumb clicks and File Manager were not checked.
- [x] Database end to end: the dropdown lists one entry per database
      restore point (from the `db:<name>` tags, including a database dropped
      since), and the restore writes `restored-<date>-<id>/<db>.sql` (0600)
      that phpMyAdmin imports into a new database.
      **Result (2026-10-29):** Confirmed for the file: `restored-<date>-<id>/example_wp.sql` (0600, the subscription's user) loads into a scratch database with the mysql client. The customer's dropdown lists one `example_wp, <date> (<id>)` entry per database restore point. phpMyAdmin was not used.
- [x] Every restore form is a `pm_Form_Simple` POST; it returns
      `{"redirect": <status URL>}`, the restore outlives the request
      (`restore-run.php` detached), and a forged POST with a mailbox,
      restore point or database not in the lists is refused without
      starting anything.
      **Result (2026-10-29):** Confirmed for the files form: the POST returns `{"redirect": "/modules/relical/index.php/restore/status?..."}` and restore-run.php runs as root after the request ended. A customer POST with a mailbox or restore point not in the lists comes back as a field error (`notInArray`) and starts nothing (no record written).
- [x] Status page: the `<meta http-equiv="refresh">` in the page body
      reloads it in Plesk's layout (Chrome and Firefox) until the record
      says done or failed; "Reload now" works without it. A record of
      another subscription (its id typed into the URL) reads as "not found".
      **Result (2026-10-29):** Confirmed in Chromium (Playwright): the `<meta http-equiv="refresh" content="5;url=...">` sits in the body inside Plesk's layout and the page reloads while the restore runs (SFTP paused to keep it running); a finished record has no refresh. Firefox was not tried.
- [x] Server-wide limit: with two restores of other subscriptions running,
      a third is refused with "The server is busy with other restores"
      (the `slot-1.lock`/`slot-2.lock` flocks in `restores/`); a customer
      with five `restored-*` copies in the home directory cannot start a
      files or database restore, an administrator can. Disk space itself
      is the core's check (free space on the staging and home file
      systems, and staging on the webspace's file system), being done on
      `main`: confirm a restore larger than the free space is refused
      before anything is written (Task 9 review finding 1).
      **Result (2026-10-29):** Confirmed: with `slot-1.lock` and `slot-2.lock` held, restore-run.php answers "The server is busy with other restores. Try again later."; with five `restored-*` folders a customer's files POST is refused ("There are already 5 restored copies ...") while the administrator's starts. The disk-space check is the core's (refused before staging in its tests); not exercised here.
- [~] Storage Box connections: reloading the index page in a loop opens
      at most one SFTP session per subscription at a time (others get
      "being read for another page") and none at all for five minutes
      after a successful read (`<subscription>.snapshots.cache`); a
      restore clears the cache; `cache-clear.php` clears it at once
      (Task 9 review finding 2).
      **Result (2026-10-29):** Partly: after an index load the root-only `example.test.snapshots.cache` and `example.test.read.lock` exist in `restores/`, and a new snapshot appears only after `cache-clear.php` (`{"removed":1}`). Session counting on the SFTP side was not done.
- [x] Rate limit: starting a second restore of the same subscription while
      one runs shows "Another restore of this subscription is still
      running"; two near-simultaneous POSTs leave one running and one
      failed record (the flock in `restore-run.php`).
      **Result (2026-10-29):** Confirmed: a second restore-run.php for the same subscription while one runs records "Another restore of this subscription is still running. Start this one when it has finished."
- [x] `pm_Context::getVarDir()` in `restore-run.php`, `restore-result.php`
      and `restore-running.php` (run through `--exec`) is the extension's
      var dir; `restores/` is created 0700 root and records are 0600.
      **Result (2026-10-29):** Confirmed: `getVarDir()` is `/opt/psa/var/modules/relical/` (owned by psaadm), `restores/` is 0700 root and records are 0600 root.
- [x] A restore killed mid-way (kill `restore-run.php`) shows "stopped
      before it finished" on the status page.
      **Result (2026-10-29):** Confirmed: killing restore-run.php and the core mid-way gives "The restore stopped before it finished."
- [x] `$this->render('restore/_style.phtml')` finds the partial from every
      restore view.
      **Result (2026-10-29):** Confirmed for the index, files, status and not-covered pages (styles rendered, no error in panel.log).

## Pre-pilot fixes (branch `ext-fixes`, 29 October 2026): to re-verify

Changes from the whole-branch review that PHPUnit pins but the Docker run
has not yet seen. Each line is open until the next `run.sh` run.

- [ ] Daily restore limit: a customer's fourth files or database restore of
      one subscription within 24 hours is refused with "This subscription
      has had 3 website or database restores in the last 24 hours", both on
      the form (`restore-running.php` returns `recent_restores`) and in
      `restore-run.php` as root; mail restores and an administrator's
      (`restore-run.php <id> --admin restore ...`) are not counted or held,
      and neither is a restore the core refused before restoring anything
      ("already exists", "is not in snapshot", "not enough free space", a
      locked repository). `run.sh` step 6: the refused second files restore
      leaves the count at 2, the whole-webspace restore is the third, a
      fourth (database) is refused, and an administrator's then runs.
- [~] Plesk disk quota: a restore is not checked against the
      subscription's Plesk disk quota (whole-branch review finding 4). Not
      done for the pilot; the daily limit and the five-copy cap bound how
      much a customer can add. Revisit with `pm_Domain` limits.
- [ ] Failure notice: both services carry `OnFailure=relical-notify@%n.service`,
      which systemd expands to `relical-notify@relical-backup.service.service`
      (`systemctl show -p OnFailure relical-backup.service`). A run made to
      fail by a drop-in (`ExecStart=/bin/false`, removed afterwards) starts
      that instance, which appends
      "relical-notify: relical-backup.service failed" to the run log, writes
      `/var/lib/relical/last-failure.json` (0600 root) and the settings page
      shows "Last failed run" and "Last successful backup" (`run.sh` step 5).
      Mail to the administrator: confirm API-RPC `<server><get><admin/>`
      answers `admin/admin_email` on 18.0.81 (else the `pm_Client`
      fallback), and whether the image's MTA delivers (`"mailed"` in the
      journal); `run.sh` reports it but does not require it.
- [ ] Bounded runs: `TimeoutStartSec=20h` (not `RuntimeMaxSec=`, which
      systemd ignores for oneshot units) and `TimeoutStopSec=15min`;
      `systemctl stop relical-backup` during a run returns within the
      timeout and starts no forget (core finding 5). relical exits 4
      ("interrupted") on SIGINT or SIGTERM and both units list
      `SuccessExitStatus=4`, so the stop ends with `Result=success` and
      starts no `relical-notify@` instance; a run that hits
      `TimeoutStartSec=` (a 5 s drop-in on a run kept busy by pausing the
      SFTP container) still ends with `Result=timeout` and starts the
      notice (`run.sh` step 8).
- [ ] `relical-root` starts PHP with `env -i PATH=... LANG=C.UTF-8`: every
      root script, the install hooks and the core's `inventory.php` still
      work with the empty environment (does Plesk's SDK need HOME or
      anything else?), and the panel user's `PHP_INI_SCAN_DIR`/`PHPRC` no
      longer reach PHP (`run.sh` step 3, with a positive control).
      Plesk's PHP 8.4 reads a scanned ini but does not enforce
      `disable_functions` from it, so step 3 checks `ini_get('error_log')`
      and an error logged to a marker file, through a probe that stands in
      for `running.php` while the check runs.
- [ ] Reinstall: after `plesk bin extension -u relical` and a fresh install
      (settings empty, old `config.json` kept), the settings page says
      backups still go to the old destination (from `overview.php`'s
      `config_destination`) until the settings are saved.
- [ ] "Run everything now" goes through `run-all.php`, which runs
      `systemctl start --no-block relical-backup.service` (the journal shows
      the unit), so the run has the timer's priority, retention, cgroup and
      `OnFailure=`; without systemd it falls back to a detached
      `backup --all` (not testable in this image, which runs systemd).
- [ ] Lock and cache names in `restores/`: `run-<subscription>.lock`,
      `read-<subscription>.lock`, `read-slot-<n>.lock` (at most four
      customer reads on the server) and
      `cache-<subscription>_<kind>[_<hash>].cache` (snapshots, mailboxes
      and each ls folder, five minutes). `post-install.php upgrade 0.2.0`
      still runs; `inventory.php` and `pre-uninstall.php` refuse arguments
      (confirm Plesk passes none to pre-uninstall: `plesk bin extension -u`
      in step 9, step 10 since 0.2.1).

## 0.2.1 (6 November 2026)

Two faults found on a production Plesk server, each fixed on its own
branch (`fix/no-hosting-inventory`, `fix/utf8-restore`) and released
together from `release/0.2.1`, where the second fix's commits sit on top
of the first fix's final head.

### A subscription without web hosting

On a production Plesk server the first
`relical inventory` of 0.2.0 failed with "Site without PhysicalHosting
cannot be Webspace": `pm_Domain::getHomePath()` throws that for every
webspace whose hosting type is "none" or forwarding (common on a server
with mail-only customers), and `PleskSource::webspaces()` called it
unguarded. Every subscription in this test had web hosting, so it was never
seen here.

- [x] A subscription without web hosting, end to end on real Plesk
      (`run.sh` step 9). The trial licence allows one domain, so the test
      subscription has its web hosting switched off late in the run, after
      every step that needs it: Plesk refuses
      `plesk bin subscription --update example.test -hosting false` while the
      subscription has sites ("Subscription contains sites, therefore, you
      cannot change hosting type or delete it"), so the subdomain is removed
      first. Then: hosting type `none`, no webspace directory or system user,
      `getHomePath()` still throws (so the step proves the fix), mail kept;
      the inventory (`relical-root inventory.php`) lists `example.test`
      with `"features":["mail","db"]`, no home, system user or files, its
      mail domain and the database `example_wp` (Plesk keeps it when
      hosting is switched off), and no note or failure, for scope all and
      for scope plan-items with `relical-mail` and `relical-web`, and the
      core accepts it; a backup of the subscription makes a new mail
      snapshot and a new database snapshot and no files result; the core
      still lists the earlier files snapshot from its own path; an INBOX
      restore from the new mail snapshot works; an administrator's files
      restore and database restore are refused ("nowhere to restore to");
      for the administrator and the owning
      customer the restore index offers mail and says there is no web
      hosting, the files and database screens show the plain "has no web
      hosting" page, and the mail screen and the settings page open; no PHP
      error from the extension in panel.log.
      **Result (2026-11-06):** Confirmed on Plesk Obsidian 18.0.81.4: the image throws the same `PleskFatalException` "Site without PhysicalHosting cannot be Webspace" from `getHomePath()` and `getSysUserLogin()` once hosting is off, while `getId()`, `getName()`, `hasHosting()`, `getProperty('webspace_id')` (0) and `pm_Domain::getByDomainId()` answer. Switching hosting off removes `/var/www/vhosts/example.test` and the system user and keeps the mailbox, its messages and the database `example_wp`. Every check of step 9 passed. Found on the way: once hosting is off, `plesk bin subscription --sync-subscription` fails ("It is impossible to change hosting type when editing a plan", Physical hosting requested, None allowed), so the plan items for the plan-items check are added and synced before hosting is switched off; the subscription keeps them.

#### Run of this fix alone

`run.sh` passed end to end on branch `fix/no-hosting-inventory` at
`963de55` ("run.sh step 9: plan items go on before web hosting is
switched off"; an earlier commit of the branch, which was rewritten after
review, so it is on no branch now), against `plesk/plesk:latest` (Plesk Obsidian 18.0.81.4).
Commands, in order:

    make plesk-ext
    panels/plesk/tests/docker/run.sh

It exited 0 and printed `PASS` (63 lines of output) after steps 1 to 8 as
before, the new step 9 (a subscription without web hosting) and step 10
(install edge cases, step 9 until 0.2.1). The first attempt stopped in
step 9 at the plan sync described above; nothing before step 9 failed.

The same commit passed the other suites:

- `gofmt`: 0 files to format
- `make test` (`go vet` and `go test`): 218 top-level tests pass, 0 fail
- `make integration`: 232 top-level tests pass, 0 fail, 0 skipped
- `make e2e` (`--network host`): E2E PASS
- `composer test` (PHPUnit): OK, 738 tests, 1699 assertions
- `php -l`: 98 of 98 files OK
- `bash -n`: 5 of 5 scripts OK

### Mail folders and paths that are not ASCII

Found on a production Plesk server (Dovecot 2.4, `mailbox_list_utf8 =
yes`): a whole-mailbox restore left out every folder whose name is not
plain ASCII and reported the smaller count as success, and a single-folder
restore of such a folder never started, because Plesk's `mod_wrapper`
refuses any argument that is not printable ASCII. This test had only an
INBOX with one message, so it was never seen here.

- [x] Folders made by Dovecot itself (`doveadm mailbox create` and `save`)
      in alice's mailbox before the backup (`run.sh` step 2):
      `INBOX.Träger` 4, nested `INBOX.Projekte.Übersicht` 5, `INBOX.R&D` 2,
      `INBOX.Plain Folder` 3 and a literal `INBOX.Tr&AOQ-ger` 6; Dovecot
      answers `yes` to `doveadm config -h mailbox_list_utf8` and stores the
      directories in UTF-8.
      **Result (2026-11-06):** Confirmed: the five folders were made through Dovecot 2.4.5, `doveadm config -h mailbox_list_utf8` answered `yes`, and `.Träger` and `.Tr&AOQ-ger` exist as UTF-8 and literal directory names.
- [x] The whole-mailbox restore through `restore-run.php` as the panel
      user (step 6) reports 21 messages and gives exactly those folders,
      under their own names (`Tr&AOQ-ger` literal) and with those counts,
      plus `INBOX` 1.
      **Result (2026-11-06):** Confirmed: `"messages":21`, and the folders below the target were exactly `INBOX` 1, `Plain Folder` 3, `Projekte.Übersicht` 5, `R&D` 2, `Tr&AOQ-ger` 6 and `Träger` 4 (0.2.0, in the reproduction of the fault, brought back 11 of 20).
- [x] `INBOX.Träger` alone through `relical-root` as the panel user: raw,
      `mod_wrapper` refuses it ("contains unprintable characters"); encoded
      (`-b64:`, as the screens send it), `restore-run.php --check` accepts
      it, the restore brings back exactly `Träger` with 4 messages, and the
      record holds the decoded name.
      **Result (2026-11-06):** Confirmed: raw, relical-root answered "contains unprintable characters"; encoded, `--check` answered `{"ok":true}`, the restore gave exactly `Träger` with 4 messages, and the record's request has `"folder":"INBOX.Tr\u00e4ger"`.
- [x] `INBOX.Projekte.Übersicht` through the mail form (admin session): the
      POST redirects to the status page, the record ends `done` with 5
      messages, exactly that folder arrives, and the status page says
      "(5 messages)".
      **Result (2026-11-06):** Confirmed: the POST answered with the status URL, the record ended `done` with 5 messages, exactly `Projekte.Übersicht` 5 arrived, and the status page said "The restore has finished" and "(5 messages)".
- [x] A website file with a non-ASCII name, `httpdocs/Bücher/Übersicht.txt`:
      `restore-read.php ls` of `httpdocs/Bücher` (encoded) lists it, and an
      administrator's files restore of that path (encoded) brings it back.
      **Result (2026-11-06):** Confirmed: the listing of `httpdocs/Bücher` named `Übersicht.txt`, and after the folder was deleted the administrator's restore of that path brought the file back with its content.
- [x] The same file through the files screens (admin session, step 6):
      the files screen of `httpdocs/Bücher` lists `Übersicht.txt`, and its
      form restores the folder, with the path encoded by the screens.
      **Result (2026-11-06):** Confirmed: the browse page listed `Übersicht.txt`, the POST answered with the status URL, the record ended `done` with the decoded path `httpdocs/Bücher`, and the restored file had its content.
- [x] A start the root helper refuses (step 7): with `restore-run.php`
      moved aside `relical-root` refuses, and the customer's mail form for
      `INBOX.Träger` goes back to the index, not to a status page; the index
      shows the plain `REFUSED_START` sentence and not the helper's words,
      and no restore record is written.
      **Result (2026-11-06):** Confirmed: the POST answered with the index URL, the index said "The restore could not be started: the server refused the request. Nothing was restored.", and the restore store held as many records as before.

#### Runs of this fix alone

`run.sh` passed end to end with these checks (all ten steps, `PASS`) on
branch `fix/utf8-restore`, before it was put on the first fix's final
head: first on the package built from `edc32cb` and again, with the two
checks above, on the package built from `820ea74`. That branch had been
cut from `963de55`, so neither run had the first fix's review changes.

### Fixes from the final review

- [x] With scope plan-items, a hosted webspace whose plan does not cover
      website files (no Relical item, or `relical-mail` only) is no failure
      when Plesk cannot report its system user or home: `PleskSource`
      keeps the reason as `web_error`, and `Inventory::build()` makes it a
      failure only when the subscription's coverage includes `files`.
      Plesk cannot be made to throw from `getHomePath()` for a hosted
      webspace here, so this is tested in PHPUnit only
      (`PleskSourceTest::testWebsiteFilesNotInThePlanAreNoFailureWhenPleskCannotReportThem`).
      **Result (2026-11-06):** Confirmed: the test failed before the change (an invalid `skipped` entry for `example.test` and for a webspace without Relical items) and passes after it; with scope all the failure is unchanged.
- [x] The core's failed result for an invalid skipped entry ends with
      "; the rest of the subscription is in this run" when the subscription
      is still in the inventory, and with "; left out of this run" when it
      is not (`TestInvalidResultsSayWhetherTheSubscriptionIsInTheRun`).
      **Result (2026-11-06):** Confirmed: the test failed before the change and passes after it.

### Docker Plesk run of both fixes (final)

Earlier runs on `release/0.2.1`: the first combined run stopped in step 9
(see below); with that fixed, `run.sh` passed at the commit that is now
`c904867` and again on the package built from `f15cbe0`. Those runs were
made before the branch's history was reworded to leave out the production
server's versions, which changed every commit id after `main` but no code.

The final run was on the package built from `d2e7047` ("CHANGELOG and
README: website files outside the plan, and the failure for part of a
subscription"), the code head with both review fixes above, against
`plesk/plesk:latest` (Plesk Obsidian 18.0.81.4, Dovecot 2.4.5). Commands,
in order:

    make plesk-ext
    panels/plesk/tests/docker/run.sh

It exited 0 and printed `PASS` (67 lines of output) after all ten steps:
every check of both fixes above passed, step 9 included (mail and
`example_wp` backed up without web hosting, the earlier files snapshot
listed from its own path, files and database restores refused with
"nowhere to restore to").

- [x] Found on the way: the first attempt stopped in step 9 with
      "the earlier files snapshot cannot be listed without web hosting:
      snapshot ... not found". Step 9 listed `FILES2`, step 6's second
      files snapshot; with both fixes step 6 takes one more files snapshot
      after it (for `httpdocs/Bücher`) and step 7's "Run everything now"
      another, and retention, which keeps one snapshot a day per tag set,
      had forgotten `FILES2`. The fault was in the test, not in the
      extension or the core: step 9 now asks the core
      (`relical snapshots --subscription example.test --unit files`) for
      the newest files snapshot and lists, and opens the screens with,
      that one.
      **Result (2026-11-06):** Confirmed: with that change step 9 listed the newest files snapshot from `/var/www/vhosts/example.test` with `httpdocs`, and the whole run passed. Nothing before step 9 failed in either attempt.

The same head passed the other suites:

- `gofmt -l core`: 0 files to format
- `make test` (`go vet` and `go test`): 241 top-level tests pass, 0 fail
- `make integration` (and `go vet -tags integration`): 255 top-level tests pass, 0 fail, 0 skipped
- `make e2e` (`--network host`): E2E PASS
- PHPUnit (`vendor/bin/phpunit`): OK (785 tests, 2017 assertions)
- `php -l`: 100 of 100 files OK
- `bash -n`: 5 of 5 scripts OK; `sh -n sbin/relical-root`: OK

## 0.3.0: the email archiving settings (task E2, 6 November 2026)

Step 4 of `run.sh` also checks the email archiving section of the
settings page (design 4.6, level 1).

- [x] The page has a second `pm_Form_Simple` for email archiving, told
      apart by the hidden field `relical_form=archive`; its check boxes
      submit as `client_may[]` and `client_intervals[]`.
      **Result (2026-11-06):** Confirmed on the package built from `2f3c7a6`.
- [x] Copy and delete as the default without an escrow recipient comes
      back as a field error on `archive_mode`.
      **Result (2026-11-06):** Refuted first, fixed: Plesk answers a
      form's AJAX POST with the field errors of the view's `form`, which
      was the main settings form, so the answer was
      `{"formMessages":null,"status":"success"}`. The view's `form` is
      now the form that was sent (the page shows both by their own
      names); the refusal then came back on `archive_mode`.
- [x] A valid save redirects, writes `/etc/relical/panel-settings.json`
      0600 root with every stored setting (the main form's and the email
      archiving ones), puts the hold period into `config.json`, and the
      page then says what a subscription without settings of its own gets
      ("archives mail every 12 hours").
      The mirror is task E13's `PanelSettingsMirror` (the one the
      installer restores after a reinstall), now over every setting.
      **Result (2026-11-06):** Confirmed on `2f3c7a6` (phase3 merged in);
      `run.sh` exited 0 with `PASS` after all its steps (38 ok lines).

## 0.3.0: the key escrow on the settings page (task E12, 6 November 2026)

Step 7 of `run.sh` also checks the key escrow part of the email
archiving section, after "Run everything now".

- [x] Without an escrow recipient the page says "Key escrow is not
      configured" and offers no "Upload now".
      **Result (2026-11-06):** Confirmed on the package built from `8a88e56`.
- [x] The contract's test identity (`AGE-SECRET-KEY-1...`) pasted into the
      recipients comes back as a field error on `escrow_recipients`
      ("This is a secret key ..."); the answer does not repeat it, and it
      is in neither `panel-settings.json` nor `config.json`.
      **Result (2026-11-06):** Confirmed on `8a88e56`.
- [x] With the public key saved, the page counts one recipient, shows no
      verified upload yet and offers "Upload now"; its POST runs
      `escrow-run.php`, which starts `relical-escrow.service` (the journal
      shows the unit); the core records `_server`/`escrow`, and the page
      then shows the last verified upload with its bundle name
      (`escrow.json`) and the last run. The recipients are emptied again.
      **Result (2026-11-06):** Confirmed on `8a88e56`; `run.sh` exited 0
      with `PASS` (39 ok lines).

## 0.3.0: email archiving end to end on Dovecot 2.3, part A (task C18, 7 November 2026)

`make e2e-archive` (`core/tests/e2e/archive-dovecot.sh` and
`archive-inside.sh`; what each step checks is in
`core/tests/e2e/README.md`) runs the archive's copy, restores, rebuild,
escrow and retention safety against a real Dovecot 2.3 in Debian 12,
before any removal code (plan 9.3, part A). It is not a step of `run.sh`:
the Docker Plesk steps for archiving (Dovecot 2.4.5) are task I4.

- [x] Copy mode archives every message once per content; every content
      dumped straight from restic hashes to its name, and the names are
      exactly the live messages; the live files and `search ALL` are
      unchanged; a second run uploads nothing.
      **Result (2026-11-07):** Confirmed after two fixes (below).
- [x] A flag change and a move give one events snapshot and no upload; a
      lost `dovecot-uidlist` re-records the folder under its new GUID
      with no upload.
      **Result (2026-11-07):** Refuted first: Dovecot 2.3 kept the moved
      message's GUID under a new file name (contract D11), and the copy,
      which found files by GUID, left the message out of every run as
      "changed during the run". Every message a restore imported was left
      out the same way. Fixed (contract A11): the listing fetches
      `storageid` and finds the file by it. Then confirmed.
- [x] Restores (everything, by folder GUID, as after a run, a date range,
      into another mailbox after its owner's Maildir was deleted) arrive
      with the exact folders and counts; a repeat is refused; the 0.2.x
      mail restore of `Träger` and `R&D` passes no `-p` on 2.3.
      **Result (2026-11-07):** Confirmed.
- [x] `rm -rf /var/lib/relical` then `archive-rebuild` gives the lost
      index's counts, mailboxes and points; three rounds of
      `backup --all` and `forget --all` leave the archive repository's
      snapshots and packs alone.
      **Result (2026-11-07):** Confirmed. The rebuilt index has no
      subscription name until the next `archive --due` records it, and a
      run's time in `archive-points` is its snapshot's time, seconds
      before the commit time the lost index had.
- [x] With a hostile `/root/.ssh/config`, every ssh argument list (backup
      repository, archive repository, escrow batch through the real
      `sftp`) starts with `-F /dev/null`, and `ssh -G` shows only the
      destination's key and no proxy.
      **Result (2026-11-07):** Refuted first: the backup repository's
      restic got the hand-written `sftp_args` without `-F /dev/null`
      (contract 4.1 requires it there too). Fixed in `restic.Runner`.
      Then confirmed.
- [x] A change of `server_id` raises no alarm and copying goes on; the
      escrow bundle decrypts to exactly the keys directory.
      **Result (2026-11-07):** Confirmed; `make e2e-archive` printed
      `E2E ARCHIVE A PASS`, and `make e2e` (with the forms script's new
      section 9) `DOVECOT FORMS PASS on 2.3.19.1 (42 checks)` and
      `E2E PASS`.

## 0.3.0: email archiving end to end on Dovecot 2.3, part B (task C23, 8 November 2026)

`make e2e-archive` continues after part A with removal (plan 9.3, part
B): the same container and mail, the domain switched to copy and delete
with 365 days and keep flagged, the grace shortened to 1 hour and the
present moved past it with `RELICAL_TEST_ENV=1 RELICAL_TEST_NOW`. What
each step checks is in `core/tests/e2e/README.md`. Every step compares
the messages that went, by mailbox, folder and GUID as Dovecot lists
them, with the messages the rules say must go.

- [x] The first copy-and-delete run only starts the grace; the cap holds
      (3 per mailbox, oldest first); `maildirsize` and `doveadm quota`
      fall by exactly the removed sizes.
      **Result (2026-11-08):** Confirmed.
- [x] Removal under an open IMAP session, deliveries and flag changes,
      with a message flagged and an unarchived old message delivered
      into the held folder while the first expunge is held: exactly the
      old unflagged mail outside restore folders goes, but the flagged
      one; the new message stays and the mailbox is not stopped; the
      IMAP session sees each expunge; no error.
      **Result (2026-11-08):** Confirmed.
- [x] SIGTERM while restic uploads (after it wrote a pack, before a
      snapshot), SIGKILL during the confirmation, and
      SIGKILL right before and right after an expunge: the next run
      completes, nothing is removed twice or recorded twice, and every
      removed message's content is in the repository.
      **Result (2026-11-08):** Confirmed. A run killed right after its
      expunge leaves the removal in the journal; the next run's listing
      records it as a `gone` line with the reason `removed`, not as a
      `removal` line.
- [x] Clean-up: the dry run's counts equal the run's; mail that arrived
      after the dry run stays.
      **Result (2026-11-08):** Confirmed.
- [x] The destination rolled back: the rollback alarm names exactly the
      removed messages whose copies went; nothing is removed until it is
      acknowledged; a restore of everything brings back every other
      removed message.
      **Result (2026-11-08):** Confirmed; `make e2e-archive` printed
      `E2E ARCHIVE A PASS` and `E2E ARCHIVE B PASS`.

## 0.3.0: email archiving in the Docker Plesk test (task I4, 8 November 2026)

`run.sh` now also runs plan 9.4 on Plesk's Dovecot 2.4.5, through the
real extension. The new steps come after the eight steps that need web
hosting and a fresh 0.3.0 install, and before the step that switches
web hosting off for good, so the steps are now:

1. containers
2. Plesk and test data (alice also gets `INBOX.日本語`, 3 messages)
3. install
4. settings, host key, probe
5. backup
6. restores
7. HTTP: admin and customer screens
8. a stopped run and a timed-out run
9. upgrade from 0.2.2
10. email archiving: the plan item, Archive now, copies and restores
11. removal on Dovecot 2.4
12. customer screens of the email archive
13. suspension
14. a second mail domain, the control interface, end and hold
15. SSH sessions, inventory time, the Dovecot 2.4 forms, an unlimited mailbox
16. a subscription without web hosting (now also archive-only)
17. install edge cases (now also where the plan item stays)
18. rollback to 0.2.2

The default container names and ports are shared by every checkout,
so the run takes the lock; no port is published any more (the panel is
reached at the container's address), and `NAME=<prefix>` gives a run
names of its own. Release 0.2.2's package, for steps 9 and 18, is
built from its own branch outside the worktree:

    R=$PWD    # the repository's main checkout, which holds .tools
    git clone -q --shared --branch release/0.2.2 "$R" /tmp/relical-022
    (cd /tmp/relical-022 && RELICAL_TOOLS_DIR="$R/.tools" make plesk-ext)
    cp /tmp/relical-022/dist/relical-0.2.2.zip dist/
    make plesk-ext
    flock /tmp/relical-docker-plesk.lock panels/plesk/tests/docker/run.sh

Every Relical screen and form the run opens counts the lines it adds to
`panel.log`; an `ERR` line fails the run unless it is an error message
the page itself shows or the "Permission denied" of a request refused
on purpose (Plesk logs both as `ERR`). Every inventory run must add no
line at all (finding P1 of the pilot). WP Toolkit, whose plan-items
hook writes the P1 lines from the command line, is in the image; SSL
It! is not, and installing it would download it, so it was not added.

- [x] Upgrade (step 9): with the extension removed (state kept), 0.2.2
      installed and set up through its own form, `relical-mail` on the
      plan ("Mail backup (Relical)") and a backup made, installing 0.3.0
      over it replaces both binaries, writes `config.json.pre-0.3.0`
      (0600, the 0.2.2 configuration byte for byte), leaves every key
      alone, enables the four timers, creates the archive's directories
      and the settings mirror, relabels the plan item ("Email archiving
      and backup (Relical)") with the same UUID on the same plan; the
      first control call answers 0.3.0 and Plesk offers the new
      permissions (open fact O4); a backup runs.
      **Result (2026-11-08):** Confirmed.
- [x] Archiving (step 10): `relical-mail` on the plan in scope
      plan-items archives the main domain (`enabled_by` plan) with no
      line in `panel.log`; "Archive now" on the administrator's
      subscription page archives every message once per content, every
      content dumped straight from restic (a copy of the repository
      taken from the SFTP container) hashes to its name and the names
      are exactly the live message files; the live mail is unchanged; a
      second run uploads nothing. Restores by folder GUID through
      `relical-root` (`INBOX.Träger` as a customer, `INBOX.日本語` as an
      administrator) and through the web form (`INBOX.R&D`) arrive with
      their exact names and counts, the folders stored with UTF-8 names
      on disk; a restore id cannot be used twice; a restore of
      everything brings each content back once, byte for byte.
      **Result (2026-11-08):** Confirmed: 63 messages as 30 contents.
- [x] Removal (step 11): with an escrow recipient (the contract's test
      identity) and the administrator's override (copy and delete, 365
      days), "Upload now" escrows the keys to the SFTP container and
      `escrow-decrypt` gives exactly `/etc/relical/keys`, the archive key
      included; "Archive now" starts the grace period; the core's own run
      with the present moved 25 hours on (`RELICAL_TEST_ENV=1
      RELICAL_TEST_NOW`) removes exactly the three old unflagged
      messages outside restore folders, with one guarded expunge per
      folder in the form I2 pinned (a wrapper logged every doveadm call
      of that run), each after a fetch of the storage ids; the quota's
      message count drops by 3 and its storage by the removed size; the
      removed messages come back from the archive.
      **Result (2026-11-08):** Confirmed: two expunges naming 3 messages; quota 206 to 147 KiB and 102 to 99 messages.
- [x] Customer screens (step 12): the archive page lists the mailbox and
      names no Storage Box or path; the settings page offers only the
      allowed intervals, saves 24 hours into the inventory and answers
      a forged 6 hours with a field error; as root,
      `subscription-settings.php` refuses 6 hours, a change of mode and
      another login, and writes nothing; restores by folder GUID through
      `relical-root` and through the customer's form (no quota override
      offered), with the status page; a fourth archive restore in 24
      hours is refused; frozen by the administrator, the settings page
      says the archive is not available and offers no form, and a
      restore is refused even for an administrator.
      **Result (2026-11-08):** Confirmed.
- [x] Suspension (step 13): `subscription --suspend` (the main domain
      alone, F17) freezes the archive (`frozen_by` panel), the
      subscription page offers no "Archive now", the run it would start
      does nothing and restores are refused; `site --on` resumes.
      `--webspace-off` also switches the mail service off; the archive
      is frozen by the panel all the same (the domain stays in
      `mail_domains`, with no skipped entry), the run it would start does
      nothing, two hourly runs an hour apart (time injected) copy nothing
      and leave the archive frozen and not held, restores are refused;
      after `--webspace-on` the next hourly run lifts the freeze the core
      recorded ("Archive now" evaluates no lifecycle, plan 5.8), and
      "Archive now" runs.
      **Result (2026-11-08):** Refuted first: `--webspace-off` switches the mail service off (R10 of `docs/contract/0.3.0-pinned-plesk.md`, section "Through the real extension (task I4)"), and the inventory named the domain in a skipped entry ("no mail service") instead of freezing its archive: nothing was copied or held, but no freeze showed. Fixed in `Inventory` (contract amendment A13). Then confirmed.
- [x] Second mail domain and the control interface (step 14): the
      subdomain `sub.example.test` with its own mail service is the
      second mail domain (the licence allows one domain). The
      administrator's On archives it into its own archive; Automatic
      switches it off. With a secret key bound to 127.0.0.1: `info`
      (its request and response byte for byte as the fixtures
      `relical-info-{request,response}.xml`), `subscription-get`,
      `archive-enable` (the same archive, `changed` true) and again
      (`changed` false), in Plesk's Action Log once; a customer's login
      gets 1006 (fixture `relical-info-customer-response.xml`) and
      changes nothing. The rename to `shop.example.test` keeps the
      domain's GUID and id and its archive. `archive-freeze` and
      `archive-unfreeze`, `usage`. In scope all the mail unit leaves both
      archived domains to their archives; `archive-end`, then two hourly
      runs an hour apart, hold the archive (`archive-get` answers
      `held_archive`), a purge before the hold period is refused and
      the repository stays, and the mail unit backs the domain up again.
      **Result (2026-11-08):** Confirmed. The fixtures were written from this run; the PHPUnit test `PleskXmlFixturesTest` checks that the answer in them is the hook's own `info` answer.
- [x] What only the whole product shows (step 15): SSH sessions the
      SFTP container accepted for one "Archive now" with one new message
      and for one folder restore; three inventory runs' times (no line
      in `panel.log`); `core/tests/e2e/dovecot-forms.sh` with its
      section 9 on a throwaway mailbox (open fact O9); an unlimited
      Plesk mailbox reads `-` as its limit and an archive restore into it
      runs (open fact O6).
      **Result (2026-11-08):** Confirmed: 6 sessions for the run, 4 for the restore; inventories of 294, 264 and 252 ms with one subscription; `DOVECOT FORMS PASS on 2.4.5 (42 checks)`, the copy's `storageid` equal to the original's file name.
- [x] Archive-only (end of step 16): without web hosting and with only
      `relical-mail` on the subscription itself, scope plan-items gives
      no backup feature and archives the main domain; "Archive now"
      runs. Before web hosting goes off, a hosted subscription without
      a subdomain is listed with its files. With web hosting and without,
      the site read by `parent-id` of that webspace, sent through
      `agent.php`, answers byte for byte as the fixture
      `inventory-site-get-parent-none-response.xml`, and the webspace's
      statistics answer as `inventory-webspace-get-stat-response.xml`
      (no subdomain, one domain).
      **Result (2026-11-08):** Refuted first: the inventory left out
      every subscription without an additional domain, "Plesk could not
      report its additional domains". Plesk answers the site read by
      `parent-id` of such a webspace with no result at all, not with
      `1013` as the bulk inventory (task E4) assumed and no earlier run
      showed (every earlier inventory had the subdomain). Fixed in
      `PleskSource` (commit "List a subscription that has no additional
      domains"; fact F58, contract amendment A12). Then confirmed. The
      review of the task found that silence then meant "no additional
      domains" whatever Plesk dropped; `PleskSource` now believes it only
      when the statistics agree (F59, A12), and the two reads are
      checked against their fixtures here. Confirmed.
- [x] Where the plan item stays (step 17, open fact O7): the removal
      takes `relical-mail` off the service plan and off the locked
      subscription that carries it itself; installing again puts it back
      on neither. `plesk bin service_plan_addon` has no option for a
      custom plan item.
      **Result (2026-11-08):** Confirmed (pinned in the step).
- [x] Rollback (step 18), as `README.md` says: the plan item recorded,
      the archive and escrow timers disabled, 0.2.2 installed over
      0.3.0, `config.json.pre-0.3.0` put back and the settings saved
      once, the four archive units removed: the label is "Mail backup
      (Relical)" on its plan, a 0.2.2 backup with mail runs, and
      `_archive/` on the SFTP container and the archive's state on the
      server are unchanged.
      **Result (2026-11-08):** Confirmed: Plesk installed 0.2.2 over 0.3.0 without removing it first.
- [~] Proved on the pilot, not in Docker (the trial licence allows one
      domain and one customer, ruling 7 of the base delta): a second
      domain `shop.example.test` (a subdomain stands in for it here), a
      move to a second subscription of the same customer (archiving
      stays on the same archive, `archive-get` with the old subscription
      id answers `moved_from`, a purge of it is refused), the owner
      fields of a reseller's subscription and an add-on domain suspended
      on its own (open fact O3). PHPUnit (`ApiOpsTest`, `PleskSourceTest`
      with the recorded XML) and the core's lifecycle tests cover the
      move.
- [~] Not settled here: an add-on plan carrying `relical-mail` (open
      fact O8). The panel's own form needs the EULA accepted, which this
      test does not do.
- [~] Dropped: the plan's step "the 0.2.0 mail restore of
      `INBOX.Träger` through the web form now succeeds"; step 6 covers
      it since 0.2.1 (base delta, E3).

### Docker Plesk run of task I4 (final)

On the package built from commit "Freeze a suspended subscription's
archive and check silent site reads" (the fixes of the task's review:
amendments A12 and A13), against `plesk/plesk:latest`
(Plesk Obsidian 18.0.81.4, Dovecot 2.4.5), with release 0.2.2's package
built from `release/0.2.2`:

    make plesk-ext
    flock /tmp/relical-docker-plesk.lock panels/plesk/tests/docker/run.sh

It exited 0 and printed `PASS` after all eighteen steps (68 `ok`
lines). The run opened 106 Relical screens and forms; they added 61
lines to `panel.log`, every one an error message its page showed or the
refusal of a request refused on purpose; no inventory added a line.

## 0.3.0: final run of every suite (task I5, 8 November 2026)

Every suite of the repository ran on branch `p3/I5`, which is `phase3`
after task I4 plus the commit "Name the extension Relical for Plesk
instead of Relical Backup" (the extension's displayed name, page titles,
notices and unit headers) and the documentation of 0.3.0 (README,
CHANGELOG, the extension's README, `docs/admin-guide.md`,
`docs/client-guide.md`, this section). The documentation commit changes
no file that goes into the package or the core, so the package the
Docker run tested is the release candidate's. Commands, from the
repository root, in this order:

    make test
    RELICAL_RESTIC=$PWD/.tools/restic RELICAL_REST_SERVER=$PWD/.tools/rest-server make integration
    RELICAL_RESTIC=$PWD/.tools/restic RELICAL_DOCKER_ARGS='--network host' make e2e
    RELICAL_RESTIC=$PWD/.tools/restic RELICAL_DOCKER_ARGS='--network host' make e2e-archive
    (cd panels/plesk && vendor/bin/phpunit)
    gofmt -l core
    make plesk-ext
    flock /tmp/relical-docker-plesk.lock panels/plesk/tests/docker/run.sh

Results:

- [x] `make test` (go vet and the unit tests, the contract fixtures and
      the CLI goldens included): 21 packages ok, none failed.
- [x] `make integration` (real restic 0.19.1 and rest-server 0.14.0):
      21 packages ok, none failed.
- [x] `make e2e` (Dovecot 2.3.19.1 and MariaDB in Debian 12): `E2E PASS`,
      and `DOVECOT FORMS PASS on 2.3.19.1 (42 checks)`.
- [x] `make e2e-archive` (Dovecot 2.3.19.1 in Debian 12):
      `E2E ARCHIVE A PASS` (copy, confirmation, restores, rebuild, escrow,
      retention safety) and `E2E ARCHIVE B PASS` (removal, clean-up,
      races, interruptions, a rolled-back destination).
- [x] PHPUnit (`panels/plesk`): OK, 2266 tests, 10780 assertions.
- [x] `gofmt -l core`: no output.
- [x] `run.sh` on the package built from the commit "Name the extension
      Relical for Plesk instead of Relical Backup", against
      `plesk/plesk:latest` (Plesk Obsidian 18.0.81.4, Dovecot 2.4.5), with
      release 0.2.2's package from `release/0.2.2` for the upgrade and
      rollback steps: exit 0 and `PASS` after all eighteen steps, 68 `ok`
      lines. The run opened 106 Relical screens and forms, which added 61
      lines to `panel.log`, every one an error message its page showed or
      an expected refusal; no inventory added a line.
- [~] Proved on the pilot, not in Docker, as in task I4's section: a
      second domain, a move between subscriptions, a reseller's
      subscription and an add-on domain suspended on its own. Open for
      the production measurements (task I3) and the pilot (task I6): open
      facts O2, O3, O8 and O10 of `docs/contract/0.3.0.md`, and O5 on the
      production server.

## 0.3.0: plans owned by resellers (task E4b, 9 November 2026)

A subscription of a reseller's customer follows a service plan, and
perhaps add-on plans, that the reseller owns. The administrator's plan
reads by GUID answer `1013` for such a plan; the same read with
`<owner-id>` naming the reseller answers it (fact F60 of
`docs/contract/0.3.0-pinned-plesk.md`, observed by task I3 on a
production server; amendment A14 of `docs/contract/0.3.0.md`).
`PleskSource` now lists the resellers and reads the still unread plans
again for each of them, and only when a plan is still unread.

`run.sh` is unchanged and its servers make no reseller request, since
every plan they use is the administrator's. The image can still hold a
reseller: its trial licence allows one client account, and with no
customer that account can be a reseller. `reseller-plans.sh` uses that
configuration (container `relical-p3-e4b-plesk`, network
`relical-p3-e4b-net`, no published port):

    make plesk-ext
    panels/plesk/tests/docker/reseller-plans.sh

It records the reseller list of a server without resellers, then makes
the reseller `res1` with the service plan "Reseller Plan" (relical-mail
and relical-web) and the add-on plan "Reseller Addon" (no item: an
add-on plan cannot be given a hook plan item, see `inventory-reads.sh`)
and the subscription `r.example.test` it owns on both; checks that the
administrator's two plan reads answer `1013` for both GUIDs, that the
reads with `<owner-id>` answer `ok` (owner named by `owner-id`), and that
the reseller list names `res1`; and installs the package and runs the
plan-items inventory, which must list `r.example.test` with relical-web's
features, its main domain archived by the plan, and no skipped line.
With `OUT=<dir>` it writes the exchanged XML (the test password's hash
replaced); the `reseller-*` fixtures under
`tests/fixtures/contract/api/plesk-xml/` were made this way. It passed
on 9 November 2026 (12 checks).

What else covers it:

- `PleskSourceTest` with the stand-in `PleskStandIn`, whose reseller
  answers have the recorded shape: a reseller's plan and add-on plan are
  read with its `<owner-id>`; two resellers' plans of the same name each
  go to their own subscriptions; only reseller ids are named as owners;
  a server whose plans are all read makes no reseller request and no
  further plan read; a plan no reseller knows keeps its note, also on a
  server without resellers answering as recorded; a GUID one reseller's
  read leaves out is "missing from the answer", not unknown; a failed
  reseller list (request failure, error result, result without an id)
  and a failed plan read for one reseller leave out only the
  subscriptions on the plans they left unread, with the failure as the
  reason. One test answers the plan and reseller reads with the recorded
  responses themselves.
- `PleskXmlFixturesTest` checks the recorded answers for F60.
- The three request forms validate against the image's
  `agent_input.xsd` (checked once by hand with PHP's
  `DOMDocument::schemaValidate()`; the same read with `<owner-id>`
  before `<filter>` does not).
- What the image cannot hold, a reseller's customer's subscription,
  is left to the first production inventory after release (pilot, task
  I6): the subscriptions on reseller plans in the inventory with their
  plan items, and no "neither plan list knows it" note for them.

I3 also closed O10 (the `stat` `domains` count includes add-on domains),
which needed no code change.

## 0.4.0: run.sh checks the package's own version (task S1-L1, 11 November 2026)

Version 2 is built on its own trunk at 0.4.0, and every slice package is
run through `run.sh` with `ZIP` set to it. Step 9 used to check that the
upgrade from 0.2.2 left version 0.3.0 behind: the control interface's
`extension_version` had to start with `0.3.0-` and `relical version` had
to print `"version": "0.3.0"`. Against a 0.4.0 package both checks would
fail although the upgrade worked.

`run.sh` now reads `<version>` and `<release>` from the package's own
`meta.xml` (`unzip -p "$ZIP" meta.xml`) before step 1 and stops if they
are missing; it needs `unzip` on the workstation. Step 9 then requires
`extension_version` to equal `<version>-<release>` and the core to print
`"version": "<version>"`. The 0.3.0 package passes as before (0.3.0-1,
0.3.0); a slice package passes with its own stamps (0.4.0-1, 0.4.0).
The checks of 0.2.2 itself (after installing it, and after the rollback)
still name 0.2.2. `InstallerTest::testEveryVersionStringIs040` fails if
either step 9 check names a version again.

- [x] The preflight read of `meta.xml`, run by itself against the 0.3.0
      and the S1-L1 0.4.0 package, gave 0.3.0-1 and 0.4.0-1, and each
      package's core printed the version the check expects.
- [x] A full `run.sh` against a slice package (the first slice task that
      runs the lab): passed in task S1-E4 once step 14 compared the info
      envelope with the package's own stamp (section "v2 slice 1:
      Overview first" below).

## v2 slice 1: the lab harness and four lab facts (task S1-L2, 11 November 2026)

`run.sh` stays the 0.3.0 regression and is unchanged. The v2 slices are
proved by `v2-lab.sh`, whose boot and helpers are taken from `run.sh`
(lines 84-232 and 356-375, with `postForm`) into `lab-lib.sh`; `run.sh`
keeps its own copies. `v2-lab-down.sh` removes one v2 lab.

    ZIP=<slice package> BASE_ZIP=<0.3.0 package> SLICE=<n> \
        panels/plesk/tests/docker/v2-lab.sh
    SLICE=<n> HOLD=1 NAME=relical-v2-demo-<n> ZIP=<slice package> \
        panels/plesk/tests/docker/v2-lab.sh
    NAME=<lab> panels/plesk/tests/docker/v2-lab-down.sh

- Names. A lab is `NAME` (default `relical-v2-<SLICE>`, always
  `relical-v2-[a-z0-9-]+` and never ending in `-reg`, which would name
  another lab's regression set): the regression part runs as
  `<NAME>-reg-plesk`, `-reg-sftp` and `-reg-net`, the fresh part as
  `<NAME>-plesk`, `-sftp` and `-net`, one set at a time, each labelled
  `relical.lab=<NAME>`. `run.sh`'s `relical-plesk`, `relical-sftp` and
  `relical-test` are never named.
- One run per name. A part whose container or network names already
  exist stops before it makes or removes anything and names
  `v2-lab-down.sh`: a held lab (the owner's included) or a run still
  going under the same `NAME` is never removed by a new run. A run
  removes only the containers and network it made itself (by id), when
  it ends or fails, and never once it has handed a held lab over. So two
  runs need different names (the default `relical-v2-<SLICE>` is shared
  by every run of a slice), not a lock; labs of different names run side
  by side, though each Plesk container is heavy.
- The SFTP container's port script (port 2222) is copied into the
  container before it starts, not mounted from the run's temporary
  folder, so a held lab still starts on 2222 after `docker restart` or a
  reboot of the workstation.
- `lab-lib-test.sh` checks this with alpine and atmoz/sftp only (no
  Plesk): a boot over another lab's container, over a container of the
  same lab and over a network alone is refused and leaves each one (by
  id); `lab_remove` leaves containers it did not make; `-reg` names are
  refused; `snap_id` refuses a missing unit or an empty id; the SFTP
  container restarts on 2222 after the run's folder is deleted.
- Regression part: boot, the test data (example.test with a file, the
  database example_wp, alice@example.test with one message, cust1),
  install `BASE_ZIP`, save the destination through the 0.3.0 settings
  form, pin the host key, back up everything; then install `ZIP` over it.
  Checked after the upgrade: Plesk's own record of the extension
  (`Modules`: same id, the package's version and release), the
  configuration, settings mirror, host key and keys byte-identical, the
  four timers enabled and the backup timer's calendar unchanged, every
  0.3.0 snapshot still listed (the files, db and mail ids taken from the
  0.3.0 backup must each be eight hex digits, or the run stops, since an
  empty id would match any listed snapshot), the first page 200 with no new `ERR` line,
  `backup --all` runs, a file restores from the 0.3.0 copy. Then the same
  package with `<release>` raised by one is installed over it and the
  same checks run again. `regression_<n>` runs for every slice n that has
  one.
- Fresh part: boot, the same data, install `ZIP`, the login check below,
  then `slice_<n>` for slices 1 to `SLICE` (the script stops if one is
  missing; `SLICE=0` runs none). `FACTS=1` adds the licence and tabs
  facts.
- `HOLD=1` (needs `NAME`; runs the fresh part only unless `PARTS` says
  otherwise) keeps the fresh containers and prints the administrator's
  link with "The browser will warn about the self-signed certificate."
- Each step prints its time and the run ends with every step's time.
- The packages are copied into the run's temporary folder first, and
  `ZIP` is not exported to child processes: `zip` reads its options from
  an environment variable of that name, and an early draft of this script
  wrote into the slice package through it.
- `v2-lab-down.sh NAME=<lab>` removes the containers (with `-v`) and
  networks that carry the label `relical.lab=<lab>` and are named
  `<lab>-*`, and nothing else; the backups are inside the SFTP container
  (the lab mounts no volume). A name starting `relical-v2-demo` (the
  owner's lab) also needs `OWNER_DONE=1`, given only after he has said he
  is done. Checked with decoys: `relical-v2-s1-l2-dnx-plesk` (another
  lab's label), `relical-v2-s1-l2-dn-nolabel` (the name without the
  label) and `relical-v2-s1-l2-other` (the label without the name) were
  left; `NAME=relical-plesk` and an empty name are refused.

Run: `SLICE=0 FACTS=1 HOLD=1 PARTS="regression fresh"
NAME=relical-v2-s1-l2` with `BASE_ZIP` the 0.3.0 production package
(SHA256 90d9c1eb...1a34) and `ZIP` the S1-L1 package (0.4.0 release 1,
SHA256 b74a8bba...36e8), on `plesk/plesk@sha256:9af0b58c074560557120858846302094dc9bc416851e01544f3f2d995b61bbbd`
(Plesk Obsidian 18.0.81.4): PASS in 995 s (regression boot 210 s, 0.3.0
backup 95 s, each upgrade with its checks about 103 s, fresh boot 370 s).
Both packages' SHA256 were the same after the run.

### Lab fact 1: in-place upgrade from one release to the next

Plesk upgrades 0.4.0 release 1 to 0.4.0 release 2 in place with
`plesk bin extension -i`: the extension keeps its row in `Modules` (the
same id), the row then reads version 0.4.0 release 2, the configuration,
keys and timers are untouched, the 0.3.0 copies stay listed and a backup
runs. So each slice's lab package can be installed over the last one;
the regression part proves it on every run. `plesk bin extension --list`
shows only `relical - Relical for Plesk`, without a version, so the
script reads `Modules` (`release` is a reserved word in SQL and is
quoted).

The control interface's `info` names `ApiOps::EXTENSION_VERSION` from the
code, not `meta.xml`, so a package with a raised `<release>` and the same
code still answers the old release; `run.sh` step 9 compares that answer
with the package's `meta.xml`, so a slice package must raise both
together. On a fresh install before a destination is saved, `info`
answers `internal`, "the server name could not be read" (0.3.0 behaves
the same), so the fresh part reads the stamps from `Modules`.

### Lab fact 2: what a fresh administrator sees after the login link

`plesk login admin` prints a link at the container's address. Followed
with a cookie jar, it redirects `/` to `/admin/` to `/admin/home/` to
`/cp/home` (200). With `&success_redirect_url=/modules/relical/index.php`
it lands on the extension's first page (200, "Relical for Plesk"), and
the session holds for later pages. The secret works once: a second use
stays on the login page. Plesk is initially configured
(`init_conf --check-configured`) and does not ask for the
administrator's contact details (`admin_info_not_required` is true), so
no setup page comes first. What it does show is its End-User License
Agreement: every page, the extension's included, carries it as a modal
(`"showModal":{"name":"app\/eula"`) until a person accepts it. The script
reads the pages with the modal in them and accepts nothing; HTTP checks
do not need it. `plesk bin init_conf --update -license_agreed true`
exists, but accepting the agreement is for the person who uses the lab,
so the hand-over link says the agreement comes first. Whether anything
else appears once it is accepted needs a browser (the coordinating
session's Chromium); curl cannot run the page's JavaScript.

### Lab fact 3: what the trial licence allows

The image's trial key limits domains to 1 and customers to 1, with
domain aliases unlimited. Checked with `plesk bin`: a second subscription
and an additional domain in example.test are both refused ("There are no
available resources of this type (domains) left"); a subdomain of
example.test is allowed; a second customer is refused (clients). So the
lab has one subscription with its subdomains and aliases, and one
customer; several subscriptions (Covers, Except, jobs over many
subscriptions) are proved with `PleskStandIn` and the core's tests, and
each slice's section says what the lab could not show.

### Lab fact 4: how Plesk draws tabs on an extension page

A throwaway extension (`relicaltabs`, written and removed by
`FACTS=1`) sets `$this->view->tabs` in `init()` to Overview, Jobs and
Destinations (each a title and an action) and calls
`$this->renderTabs($this->tabs)` in the view. Plesk then writes an empty
`<div id="pm-bar-..." class="tabs"></div>` and a script that fills it
with `new Jsw.bar.Tabs({cls: 'tabs', items: [...]})`; each item carries
its `href` (`/modules/<id>/index.php/index/<action>`), its title, and
`"containerCls":"active"` for the tab of the current action (`""` for the
others). The tab labels are therefore not HTML text: a view test or a
curl check finds them in that JSON, not between tags. A page that sets
the tabs but does not call `renderTabs` draws no tabs (no `div.tabs`, no
`Jsw.bar.Tabs`); the list appears only in the page's data
(`"tabs":[...]`). The script pins all of this.

- [x] `v2-lab.sh SLICE=0` with the regression and fresh parts, `FACTS=1`
      and `HOLD=1`: PASS; the held link opened the extension's first page
      with curl; `v2-lab-down.sh` removed the lab.
- [ ] The held link opened in the shared Chromium (the coordinating
      session).

## v2 slice 1: Overview first, the 0.3.0 page at `index/settings` (task S1-E4, 12 November 2026)

From 0.4.0 the extension opens on the Overview tab (`index/index`). With
no job it reads "Relical is installed. Add a destination, then a job."
(since the slice 2 fix pass, S2-F4: "Add a destination, then a job."
alone) with the steps Add a destination and Add a job as links; with a job it
shows the Jobs tile and the Subscriptions table, from the job records
and the `jobs` of the core's report. The 0.3.0 settings page moved,
unchanged, to its own action `index/settings`, which Overview links in
both states. Its two forms post there and a valid save answers
`{"redirect":"/modules/relical/index.php/index/settings"}` instead of
`/modules/relical/`; every other 0.3.0 screen (connection, probe, Back up
now, key escrow, adopt, the subscription and archives pages, the log)
leads back there too.

This changes 0.3.0 behaviour on purpose, so `run.sh` changes with it:

- `SETTINGS` (`/modules/relical/index.php/index/settings`) replaces
  `/modules/relical/index.php` and `/modules/relical/index.php/index/index`
  in every GET and POST of the settings page made against `ZIP`, and
  `SAVED` (the redirect to it) replaces the redirect to `/modules/relical/`.
  The checks of 0.2.2 itself (step 9 before the upgrade, step 18 after the
  rollback) keep the old addresses, since 0.2.2 has no `index/settings`.
- Step 4 first opens `/modules/relical/index.php` and checks that
  Overview says "Relical is installed. Add a destination, then a job."
  and links `index/settings`. Since S2-L2 it checks for "Add a
  destination, then a job." without "Relical is installed" (S2-F4).
- Step 7's customer-denial checks cover `index/index` and `index/settings`,
  for a customer of another account and for the owning customer.
- Step 14 compares the control interface's info envelope with its
  fixture after putting the package's own `extension_version`
  (`<version>-<release>` from its `meta.xml`) in place of the fixture's
  `0.3.0-1`; the fixture itself is unchanged. Compared as it was, the
  first full run against a 0.4.0 package stopped there although the
  rest of the envelope matched.

`run.sh` therefore no longer passes against the 0.3.0 package; it is run
against slice packages. The Overview with a job (Jobs tile, Subscriptions
table) is checked by view tests (`OverviewPageTest`) here and in the lab
by `v2-lab.sh SLICE=1` (task S1-L3).

The first lab run also showed that the Overview and Jobs controllers held
the report timeout in a class constant read from `Overview`: PHP
evaluates a class's constants when Plesk creates the controller, before
`init()` loads the autoloader, so every action of both answered 500
(`Class "Noiz\Relical\Overview" not found` in `panel.log`). The value is
now a method, and `ControllerConstantsTest` refuses a controller constant
that reads another class.

- [x] `run.sh` passed (exit 0, `== PASS`, all 18 steps) against the
      package built from `a56ea96` on branch `v2-task/S1-E4`, run as
      `NAME=relical-v2-s1-e4 ZIP=<that package> OLD_ZIP=<0.2.2 package>
      flock /tmp/relical-docker-plesk.lock panels/plesk/tests/docker/run.sh`
      (12 November 2026). Step 4 found Overview's "Nothing set up" and its
      link to `index/settings`; step 7 found both pages refused to a
      customer; step 9 found the control interface answering 0.4.0-1.
      109 Relical screens and forms opened, none with an unexplained
      `ERR` line in `panel.log`.

## v2 slice 1: the lab run (task S1-L3, 12 November 2026)

`v2-lab.sh SLICE=1` proves slice 1 ("One job, end to end") in the lab,
in the two parts of the harness above. Every screen is reached over
HTTP with curl, as a browser would post it (Plesk's form token, the
page script's JSON calls); the core is called directly only where the
slice has no screen (`backup --all`, `forget`).

    ZIP=<slice package> BASE_ZIP=<0.3.0 package> SLICE=1 \
        panels/plesk/tests/docker/v2-lab.sh
    SLICE=1 HOLD=1 NAME=relical-v2-demo-1 ZIP=<slice package> \
        panels/plesk/tests/docker/v2-lab.sh

Regression part (`regression_1`, after the upgrade from 0.3.0 and its
checks): a second SFTP container, another host (`sftp2.example.test`,
`<set>-sftp2`, its own host key), stands in for a v2 destination. It is
added on Add destination: Check host key (`destination-check`,
`op=scan`) must answer the container's own fingerprint, Test connection
of the values as typed (`op=test`) must pass, Save stores `d1` with its
own `known_hosts.d1` (0600 root), the Destinations tab lists it, and
Test connection of the saved record (`op=probe`) passes and is kept as
its last test. Then: `config.json` equals the 0.3.0 one with only the
entry `destinations.d1` added (compared with jq), `storagebox` stays the
default with the 0.3.0 `known_hosts`, there is no `jobs` key; the
settings mirror, the 0.3.0 host key file and the keys are byte-identical
and the backup timer's calendar is unchanged; `backup --all` backs up
mail, files, databases and the Plesk configuration, 0.3.0 lists the new
files copy, and nothing at all is written to the second host. The next
release installed over it (regression 6) keeps the configuration with
`d1` in it.

Fresh part (`slice_1`), on a server with no 0.3.0 settings:

1. Nothing set up: no `config.json`; Overview says "Relical is
   installed. Add a destination, then a job." with Add a destination and
   Add a job as links, and links `index/settings`.
2. The destination `Lab SFTP` (the SFTP container, port 2222, path
   `relical`) added as above: `d1`; `config.json` is written with `d1`
   as the only and default destination, no `jobs`, and no 0.3.0
   `known_hosts`.
3. The Jobs tab says "No jobs yet."; Add job shows the Backup type, Runs
   and Covers lines; the job `Website backup` (Website files with Leave
   out log files, Databases, `d1`, Keep Hourly 0, Daily 0, Weekly 0,
   Monthly 0, Last 1) is saved as `j1`; the inventory gives example.test
   `features: []` and `jobs: [{"id": "j1", "retention": null}]` and the
   server `features: []`; Add job then says "This version runs one
   job.".
4. Run now three times on the job's page: each run's results in
   `state-jobs.json` (files, `db:example_wp`, the forget under
   `repository`) are OK and newer than the press, and after each the job
   keeps exactly one copy of each unit, the one that run made. The
   copies carry `job:j1` and `relical-job` and the server id as host;
   the copies of no job are none; the repository's own `snapshots`
   folder at the SFTP container holds exactly the job's two. The Jobs
   list and the job page show OK, Overview reads "1 OK · 0 failed" with
   a Restore link for example.test.
5. `systemctl start relical-backup.service` (the night's `backup --all`,
   timer enabled on every install) runs relical itself: the unit has a
   new `InvocationID` and a new `ExecMainStartTimestampMonotonic`,
   `ConditionResult=yes`, `ExecMainStatus=0` and `Result=success`, and
   the run log holds the start line of `backup --all` by that
   `ExecMainPID` and, after it, its end line with code 0. `systemctl
   start` and `Result=success` alone would also pass when
   `ConditionPathExists=` skipped the run or relical exited 4
   (`SuccessExitStatus=`); both were shown on a kept lab (config.json
   moved aside; a drop-in whose ExecStart exits 4): the old check passed,
   this one failed. The snapshot files of every repository at the SFTP
   container are the same before and after: nothing written, nothing
   removed.
6. The 0.3.0 settings are then saved through `index/settings` to the
   same SFTP user and path, so the 0.3.0 copies and the job's share one
   repository (`storagebox` and `d1` name the same repository; `j1`
   stays). Three `backup --all --no-forget` and two `backup --job j1
   --no-forget` give three 0.3.0 and three job copies of each unit, the
   same day. `forget --all` keeps every job copy and removes the middle
   0.3.0 copy of each group (mail, files, `db:example_wp`); then `forget
   --job j1` keeps every 0.3.0 copy and leaves the job its newest copy of
   each.
7. The restore pages as administrator: `restore/index?job=j1` names the
   job and offers its files copy and no 0.3.0 copy, `job=` (the copies
   of no job) offers 0.3.0's and not the job's. The files page of the
   job's copy lists `httpdocs/relical-test.txt`, its form restores
   `httpdocs` into `restored-<date>-<id>`, and every file there has the
   SHA256 of the site's. The database form restores the job's
   `example_wp` copy; the dump `restored-<date>-<id>/example_wp.sql`
   (0600 exampleuser) is loaded into a scratch database whose
   `mysqldump` equals that of `example_wp`.

restic 0.19 keeps the oldest copy of a daily, weekly or monthly count it
cannot fill ("oldest daily snapshot"), so two copies made the same day
both survive the 0.3.0 retention (14, 8, 12). The first draft of check 6
expected two to become one and failed against restic, not Relical; with
three copies the middle one is the one the retention removes, which is
also the job copy `--keep-tag relical-job` must protect.

What the lab cannot show, and where it is proved instead: the host
filter of a job's forget (a second server id in one repository) and the
per-subscription retention for a job are in the core's integration test
of task S1-C3 (real restic); more than one subscription is refused by
the trial licence (lab fact 3) and is covered by `PleskStandIn` and the
core's tests.

The first lab run found a fault: Check host key answered "User is
required." whenever User was empty, which is how the page sends it (host
and port only), so no key could be checked before User and Path were
typed. The controller now builds both buttons' payloads with
`DestinationsView::checkPayload()`, which takes only the host and port
for Check host key (`DestinationsViewTest`).

`HOLD=1` leaves the fresh install with nothing set up, for the owner to
add the destination and the job himself (the slice's "What the owner can
click"); the only thing done for him is the server's key in the SFTP
user's `authorized_keys`, and the hand-over text gives the values to
type: Host `sftp.example.test`, Port 2222, User `u000000-sub1`, Path
`relical`, Preset None. (Since the slice 2 fix pass the form has no
Preset, and the hand-over text no longer names one.)

- [x] `v2-lab.sh SLICE=1 NAME=relical-v2-s1-l3`, both parts, on the
      package built by `build-panel.sh` from `7301771` (0.4.0 release 1,
      SHA256 b63c4af9...7553; the later commits of the task change only
      this folder, which the package does not ship), `BASE_ZIP` the 0.3.0
      production package (SHA256 90d9c1eb...1a34), on
      `plesk/plesk@sha256:9af0b58c074560557120858846302094dc9bc416851e01544f3f2d995b61bbbd`
      (Plesk Obsidian 18.0.81.4): PASS in 768 s (12 November 2026). 42
      Relical screens and forms opened, no line added to `panel.log`.
- [x] After the review, check 5 proves that relical ran (above):
      `v2-lab.sh SLICE=1 NAME=relical-v2-s1-l3 PARTS=fresh KEEP=1` on
      the same package: PASS in 367 s (12 November 2026), 31 screens and
      forms, no line added to `panel.log`. On the kept lab, with
      `config.json` moved aside and then with a drop-in whose ExecStart
      exits 4, the previous check passed and `backup_all_ran` failed
      ("started no new invocation"; "exited 4, not 0"); with both undone
      it passed. The lab was then removed.
- [x] `SLICE=1 HOLD=1 NAME=relical-v2-demo-1`: PASS; a fresh `plesk
      login` link with `success_redirect_url` opened Overview (200,
      "Relical is installed. Add a destination, then a job.") with curl.
      The lab is left running for the owner.
- [x] The held lab opened in the shared Chromium (the coordinating
      session): three faults, fixed in the fix pass (the next section).

## v2 slice 1: the fix pass (tasks S1-F1 and S1-F2, 12 November 2026)

After the slice 1 lab run passed, the coordinating session opened the
lab in a real browser (Chromium) and found three faults that every check
above had let through:

1. The job's page (`jobs/edit`) carried two Plesk forms: Run now, a
   `pm_Form_Simple` of its own posting to `jobs/run`, and the job's own
   form. Plesk gives every such form the same element ids (`btn-send`,
   `btn-cancel`, the forgery token), and each form's script dresses the
   first element with the id `btn-send`. Run now's button read "Save"
   (and still ran the job), and the job form's Save was an empty stub.
2. On Add job, Add destination and the destination page, the page
   script that puts the rows in CONTENT's order stood before the form
   and ran at once, before the form's markup existed: it found nothing
   and moved nothing. Covers, Backup type, Runs and Keep stood above
   Name; Leave out log files showed with Website files unticked; on the
   destination form Check host key and Test connection came before the
   Host, Port and User they read.
3. The Keep table was five separate rows instead of one row of five
   small number fields.

curl missed them because it reads a page as it arrives and runs none of
its scripts: the text the lab looked for was in the HTML, Run now's
button included (as a title in a script). S1-F1 fixed the pages (one
Plesk form per page, Run now a plain form of its own with its text in
its markup; the page scripts after the form; the Keep row) and the
restore page's Job choice (the nightly backup offered only where 0.3.0
settings exist).

S1-F2 makes the lab read every screen as a browser would build it, on
the HTML as fetched (`screen_check` in `lab-lib.sh`, called by `get`
for every Relical page that answers 200). Only the extension's own
content is read: what Plesk hands the page in `<template
id="gen-id-...">`, which its script moves into `#main`; Plesk's own
markup around it is not counted.

- (a) No element id occurs twice (script and style bodies left out).
  The one exception is the as-built 0.3.0 settings page, which has
  carried two Plesk forms (its settings and its archive form) since
  0.3.0 and is replaced in slice 7: `index/settings`, and `index/index`
  of the 0.3.0 package itself in the regression part, which is the same
  page (`SCREEN_030=1` on that one call). The exception prints its own
  ok line naming the page and the reason.
- (b) On `jobs/add`, `index/destination-add`, `index/destination` and
  `jobs/edit`, no script that looks up markup (`getElementById`,
  `querySelector`, `getElementsBy...`) stands before the end of the
  page's form unless it waits for `DOMContentLoaded`; Plesk's own
  scripts (`Jsw.*`) are not ours. The page's script box that S1-F1
  left (`#relical-job`, `#relical-job-saved`, `#relical-dest`) must
  stand after the form, so the check is never empty. Add job with the
  one job saved has no form and no script box, and passes as such.
- (c) `jobs/edit` has exactly one Plesk form (one element with the id
  `btn-send`) and a control with the visible text "Run now" in its own
  markup (a title set by a script does not count), not carrying
  `btn-send`, in a form whose method is post and whose action is
  `.../jobs/run`.

Each check prints one ok line (`ok   screen <page>: ...`) before the
step's own ok line, or fails the run at that ok with the page, the
address and the reason (`get` runs in a command substitution, so the
failure is kept in `$WORK/screen-err.txt` as `plog_screen` keeps ERR
lines). A run cannot pass with fewer checks than it names:
`screen_require` fails unless every named page was checked at least
once, and the lab calls it for the four form pages (`jobs/add`,
`jobs/edit`, `index/destination-add`, `index/destination`) at the end
of slice 1.4 and for the two destination pages at the end of the
regression part's slice 1. The summary counts the screens checked.
`lab-lib-test.sh` (part 6) proves each check on fixture pages shaped as
Plesk sends them: a doubled id fails and the same page without it
passes; two Plesk forms fail on `btn-send` except on the 0.3.0 settings
page; a page without the extension's content fails; on each form page
the script before the form (as at d06faab) fails and after it passes,
one that waits for `DOMContentLoaded` passes and a missing script box
fails; the job's page passes with Run now as a button or an input of
type submit, and fails with Run now as a second Plesk form (as at
d06faab), with no Plesk form at all, with its text written by a script,
posting elsewhere, in a form sent with GET, as an input that does not
submit, or with its script before the form; `screen_require` fails
while a named page was never checked and names it; `get` (curl and the
container stood in for) checks the page it fetched with a 200 and
records it, and does not check a page answered otherwise; `ok()` fails
after a check failed in a subshell. Sixteen mutations of the checks
each turn a case red, among them `get` no longer calling
`screen_check`, (c) accepting no Plesk form (`> 1` for `!= 1`), (c)
without the post method, (c) without the submit type on an input, and
`screen_require` that never fails.

- [x] `lab-lib-test.sh`: PASS, 16 checks (12 November 2026).
- [x] `v2-lab.sh SLICE=1 NAME=relical-v2-s1-f2`, both parts, on the
      package built by `build-panel.sh` from `d8751e6` (0.4.0 release
      1, SHA256 f1ad7898...4406), `BASE_ZIP` the 0.3.0 production
      package, on
      `plesk/plesk@sha256:9af0b58c074560557120858846302094dc9bc416851e01544f3f2d995b61bbbd`
      (Plesk Obsidian 18.0.81.4): PASS in 961 s (12 November 2026). 42
      Relical screens and forms opened, no line added to `panel.log`;
      26 screens checked on their HTML, every one passed, the job's page
      four times with one `btn-send` and Run now in its own markup;
      `screen_require` found all four form pages checked. Step times:
      regression 114, 2, 3, 82, 84, 80 (slice 1), 99 s; fresh 149, 2,
      3 s; slice 1.1 to 1.7: 0, 6, 5, 53, 2, 249, 26 s. `d8751e6` is
      this task merged with every slice 1 fix on the trunk (the
      extension's up to `dbc00bf`, the core's up to `159527d`); it stops
      before `2665512`, the first slice 2 commit, so the slice 1 package
      carries nothing of slice 2. The task's merges with the trunk after
      it add only slice 2's core work (a job's Runs and when it falls
      due, which the extension does not yet write) and this record. An
      earlier build from `5db399f` (before the core fixes reached the
      trunk) passed the same runs (886 s, `run.sh` 651 s) and was
      replaced.
- [x] Red on Plesk: `PARTS=fresh` on the first slice 1 package (from
      `7301771`) fails at step 1.2 on `index/destination-add` and
      `index/destination`: the script box `#relical-dest` and its
      script stand before the end of the form.
- [x] `run.sh` on the same package (`OLD_ZIP` the 0.2.2 package, under
      `flock /tmp/relical-docker-plesk.lock`): PASS in 727 s (12 November
      2026), 109 Relical screens and forms opened. It keeps its own
      helpers and does not run the screen checks.
- [x] The owner's lab `relical-v2-demo-1` made again from this package
      (`SLICE=1 HOLD=1`), the one from an earlier package removed with
      `OWNER_DONE=1 v2-lab-down.sh` (he had not opened it): PASS in
      91 s; a fresh install with nothing set up, the server's key in
      `u000000-sub1`'s `authorized_keys` at `sftp.example.test`. The
      printed `plesk login` link opened Overview with curl (200,
      "Relical is installed. Add a destination, then a job."); the
      installed `DestinationSave.php`, `Inventory.php` and core binary
      match `d8751e6`. The lab is left running for the owner.
- [x] The held lab opened in the shared Chromium (the coordinating
      session): two faults left on Add job, fixed in S1-F3 ("the second
      browser pass" below); the lab was made again from that package.

## v2 slice 1: the second browser pass (task S1-F3, 12 November 2026)

The coordinating session opened the package of the fix pass (built from
d8751e6) in Chromium again. The job's page, the order of the three
forms and the restore page were right. Two faults were left on Add job,
both with every check above green:

1. The five Keep counts still stood as five lines, each field far to
   the right of its name. The rule that should have put them in one row
   (`.relical-keep .form-row > *`) carries two classes; Plesk styles a
   form row's name and value through three
   (`.pul-layout__right-sidebar-closed .form-row .field-name` gives the
   name 200px and a float, `... .field-value` a 216px margin), so
   Plesk's rule won.
2. Leave out log files showed while Website files was unticked. The
   page script set the `hidden` attribute on its box as built, but
   Plesk gives every `div` of a tick group `display: block`
   (`.checkbox-group > div`), which beats the attribute.

Neither is visible in the HTML as fetched: the markup, the script and
the style sheet were all there, and which rule wins is decided by the
browser. S1-F3 names both boxes by id in the style sheet
(`#relical-keep-fields .form-row > *`, `#relical-job-logs[hidden]`), so
no class rule of Plesk's outranks them, and gives a row of plain text a
216px label, so its text starts where Plesk's fields start. A PHPUnit
test pins the rules (`BackupJobsViewTest`); it cannot prove the look.

What proved the look, on the package built from 27de0ae
(`relical-0.4.0-S1-F3-27de0ae.zip`, 0.4.0 release 1), in Chromium
through the shared Playwright MCP, measured with
`getBoundingClientRect()`:

- Add job: the five Keep fields share one line (the same top edge);
  Leave out log files has no size while Website files is unticked and
  stands under it, indented, once it is ticked; the G13 line goes when
  Hourly is above 0 and comes back at 0; Name, Covers, Destination and
  the Keep row start at the same left edge.
- Add destination and the destination page: every plain row starts at
  the left edge of the fields.
- The job's page: Run now, Save and Cancel each read their own text;
  pressing Run now in the browser started the job ("Website backup
  started. Follow it on the Log.", Status "Running").
- No element id twice and no script error on any of these pages.

Runs on that package: `v2-lab.sh SLICE=1`, both parts, PASS in 1085 s
(42 screens opened, 26 checked on their HTML, 0 panel.log lines);
`run.sh` under flock, PASS (109 screens opened); the owner's lab
`relical-v2-demo-1` made again from it with `SLICE=1 HOLD=1`, PASS.

The lesson for every later slice is in the build ledger
(`docs/build/v2/browser-check.md` of the project records): a rule that
must win inside Plesk's form names its box by id, and the browser pass
measures boxes instead of reading the page's text.

## v2 slice 2: the upgraded 0.3.0 server with a job (task S2-F3, 12 November 2026)

An independent review of slice 1 found that the regression part never
set up a job on the server upgraded from 0.3.0 and never opened the
0.3.0 settings page there: every place where a job changes what 0.3.0
does (the inventory's job lists, `Without030JobOnly`, `InvalidResults`,
`--keep-tag relical-job` on the 0.3.0 repository, the report) was proved
only on the fresh install. Only the backup timer's calendar was
compared, and `check --all` never ran after the upgrade. The regression
part (`v2-lab.sh`, PARTS=regression) now also proves, after each
upgrade (`upgrade_check`, from 0.3.0 and to the next release):

1. The 0.3.0 settings page `index/settings` answers 200 and shows the
   saved 0.3.0 settings in its form (whole server, `sftp.example.test`,
   port 2222, `u000000-sub1`, `relical`, 14/8/12, 02:15, no upload
   limit), and its status table lists example.test with mail, files and
   `example_wp` OK and, as its last success, the newest 0.3.0 backup
   made before the upgrade (`relical status`, shown as the page shows
   it: Y-m-d H:i in the panel's time zone), and the Plesk configuration
   OK; the page has its Last report. It is opened before the upgrade
   check's own backup, so the row can only come from the copy made
   before the upgrade.
2. The unit files of the four 0.3.0 timers and of the services they
   start (`relical-backup`, `-check`, `-archive`, `-escrow`) have the
   SHA256 they had after the 0.3.0 settings were saved, neither has a
   drop-in, and each timer's calendar (`TimersCalendar`) is the same
   (`units030`). The calendar is compared without `next_elapse`, the
   next time the timer fires (`timer_calendars`): the hourly archive
   timer fires during any run that crosses an hour, which moved it in a
   run of this task and failed the check with nothing changed.

And after slice 1's step on the upgraded server (`regression_1`: a v2
destination `d1` on a second SFTP host, which nothing is written to):

3. The night before a job (regression 5.1.2): `relical-backup.service`
   and `relical-check.service` started by hand (`service_ran`, the same
   proof as slice 1.5: a new invocation and main process, the condition
   held, exit 0, and the run log's start and end lines, code 0, of
   `backup --all` and `check --all` by that process). The new 0.3.0
   copies and the removed ones are read from the repository (`relical
   snapshots` of the copies of no job, and the snapshot files at the
   SFTP container), never from exit codes: the night adds exactly one
   copy of mail, files and `example_wp`; the copies after it are those
   from before and the night's, thinned by the 0.3.0 retention to the
   oldest and newest of each unit (`retained030`: restic 0.19 keeps the
   day's last copy and, for a count it cannot fill, the oldest; every
   copy of the run is made the same day, and the helper refuses copies of
   two days rather than guess); the repository holds nothing else; the
   check changes no snapshot. The 0.3.0 report (`relical report`) is
   kept: no failure, no jobs part.
4. A job beside 0.3.0 (regression 5.1.3): a destination `d2` on the 0.3.0
   host, user and path, so the job's copies and the 0.3.0 copies share
   example.test's repository, added over HTTP as in slice 1, and the job
   `Website backup` (Website files with Leave out log files, Databases,
   `d2`, Keep Hourly 0, Daily 14, Weekly 8, Monthly 12, Last 0) on Add
   job. `config.json` equals the one before with only `destinations.d2`
   and `jobs` added (`storagebox` stays the default; `d2` names its
   repository); the inventory keeps example.test's 0.3.0 features and
   lists `j1`; the 0.3.0 units are unchanged. Run now on the job's page:
   one job copy of each (`job:j1`, `relical-job`) in the 0.3.0
   repository, and every 0.3.0 copy left by the run and the job's forget.
   Then `backup --job j1 --no-forget` twice, as slice 1.6 does: three job
   copies of each unit, all made the same day, and the 0.3.0 copies
   unchanged. The step fails unless the 0.3.0 retention, applied to the
   job's copies alone (`retained030`), would keep only four of the six.
5. The night with the job (regression 5.1.4): the same as 3, and the
   job's six copies are all still there after the night's 0.3.0 forget.
   The 0.3.0 forget groups by tags, so the job's copies form their own
   groups beside the 0.3.0 ones; with two copies of a unit made on one
   day restic keeps both whatever the tags (the day's last, and the
   oldest for a count it cannot fill), so the third copy of step 4 is
   what makes this a proof: without `--keep-tag relical-job` the night
   removes the middle job copy of each unit (checked with restic 0.19.1
   on a scratch repository: `forget --dry-run --group-by tags
   --keep-daily 14 --keep-weekly 8 --keep-monthly 12` keeps 2 of 3 job
   copies, and all 3 with `--keep-tag relical-job`). The
   0.3.0 report's counts, rows (subscription, unit, result, error),
   warnings, critical lines, renamed and skipped lines and archives are
   those of the report before the job (`report030` leaves out only the
   jobs part, the times and the sizes), and its jobs part has `j1` OK.
   `index/settings` shows the saved settings and the night's backup as
   in 1.
6. A subscription outside the 0.3.0 scope (regression 5.1.5): the brief
   asked for a second subscription outside the 0.3.0 scope (scope set to
   plan items) with a broken home, to prove that the night still exits 0
   with no 0.3.0 failure for it while the job's Run now reports its
   files failure. The trial licence refuses a second subscription (lab
   fact 3); the step tries to make one and fails the run if the licence
   ever allows it, so the lab is extended then instead of passing without
   it. The refusal counts only when Plesk gives the licence's reason, `no
   available resources of this type (domains)` (`fact_try` with a
   reason, also in the fresh part's facts): a refusal for another reason,
   such as a wrong IP address, a missing plan or a changed option, fails
   the run with Plesk's output. Until then it is proved by the core's
   `TestJobOnlyInvalidLineIsNoPartOfThe030Runs`,
   `TestJobsOnlyLineIsNoPartOfThe030Runs` and
   `TestReportLeavesJobOnlySubscriptionsOutOfThe030Part`
   (`core/cmd/relical/jobonly_test.go`),
   `TestInvalidLineOfAJobOnlySubscriptionIsNoPartOfThe030Runs`
   (`core/internal/job/jobonly_test.go`),
   `TestWithout030JobOnlyDropsItsSkippedLines` and
   `TestWithout030JobOnlyDropsJobsOnlyLines`
   (`core/internal/inventory/jobs_test.go`), and the extension's
   `testAFilesFailureOnlyAJobWantsIsMarkedJobsOnly`
   (`InventoryArchiveTest`) and
   `testAFilesFailureOutsideTheScopeIsWrittenOnlyForAJobThatCoversItAndTicksFiles`
   (`InventoryJobsTest`), all of tasks S2-F1 and S2-F2.

The job and `d2` stay on the server for regression 6, so the next
release is installed over a server with a job, and its upgrade check
(the settings page, the units, the copies made before, a backup and a
restore) runs with the job there. `lab-lib-test.sh` (part 7) proves the
readers on fixtures: `retained030` (the oldest and newest of each unit,
tags in any order, refused across two days), `report030` (equal across a
jobs part, times and sizes; different for a change of any count, row,
warning, failure, critical or skipped line), `form_value` (any attribute
order; of radio buttons the checked one) and `status_row`; seven
mutations of these helpers each turn it red. Part 7 also proves
`timer_calendars` (a moved `next_elapse` is no change; a changed
calendar, unit file hash or drop-in is) and `fact_try` (moved to
`lab-lib.sh`) with `px` stood in for: the licence's
refusal passes, a refusal for another reason fails and shows Plesk's
output, and a command recorded as refused that Plesk allows fails.

- [x] `lab-lib-test.sh`: PASS, 19 checks (12 November 2026).
- [x] `SLICE=1 PARTS=regression NAME=relical-v2-s2-f3 v2-lab.sh` on a
      throwaway package built by `build-panel.sh` from `a756421` (0.4.0
      release 1, SHA256 235096bb...7221, deleted after the run; the
      package's files equal those of the trunk at `962525a`, as this
      task changes only this folder), `BASE_ZIP` the 0.3.0 production
      package, on
      `plesk/plesk@sha256:9af0b58c074560557120858846302094dc9bc416851e01544f3f2d995b61bbbd`
      (Plesk Obsidian 18.0.81.4): PASS in 724 s (12 November 2026), the
      new steps one ok line each. 25 Relical screens and forms opened,
      no line added to `panel.log`; 14 screens checked on their HTML.
      Step times: regression 145, 2, 6, 81, 87, 82 (slice 1), 89
      (5.1.2), 17 (5.1.3), 104 (5.1.4), 2 (5.1.5), 105 s. Each night
      found 6 0.3.0 copies, added 3 and left 6; with the job, its 2
      copies stayed; the 0.3.0 report had 4 OK rows, 0 failed and 0
      warnings before and with the job.

After the review (findings: the night could not prove the keep tag with
two job copies of a unit; any failure of `subscription --create`
counted as the licence's refusal), with the three job copies of step
4, `fact_try` with the licence's reason and `timer_calendars`:

- [x] `lab-lib-test.sh`: PASS, 21 checks (12 November 2026).
- [x] `SLICE=1 PARTS=regression NAME=relical-v2-s2-f3 v2-lab.sh` on a
      throwaway package built by `build-panel.sh` from `7d20997`, the
      task with `v2` merged (0.4.0 release 1, SHA256 823f1478...2bee,
      deleted after the run), same `BASE_ZIP` and image: PASS in 815 s
      (12 November 2026). A first run on `64b60ed` failed in the upgrade
      check: the archive timer had fired between the two looks at its
      calendar and its `next_elapse` had moved an hour, which
      `timer_calendars` now leaves out. 25 Relical screens and forms
      opened, no line added to `panel.log`; 14 screens checked on their
      HTML. Step times: regression 209, 2, 2, 90, 95, 84 (slice 1), 84
      (5.1.2), 36 (5.1.3), 107 (5.1.4), 1 (5.1.5), 103 s. Each night
      found 6 0.3.0 copies, added 3 and left 6; with the job, its 6
      copies (three of each unit, made the same day) all stayed; the
      0.3.0 report had 4 OK rows, 0 failed and 0 warnings before and
      with the job. The second subscription was refused with "There are
      no available resources of this type (domains) left".
- [x] The same run on a throwaway package from `ef0d000`, the task with
      `v2` merged again (Keep everything of task S2-C6 among the new
      commits; 0.4.0 release 1, SHA256 0e8737c7...57c0, deleted after
      the run): PASS in 799 s (12 November 2026), the same counts, 25
      screens and forms opened with no `panel.log` line, 14 checked on
      their HTML. Step times: regression 186, 4, 5, 100, 107, 86, 82
      (5.1.2), 32 (5.1.3), 91 (5.1.4), 1 (5.1.5), 96 s.

## v2 slice 2: the lab run (task S2-L1, 12 November 2026)

`v2-lab.sh SLICE=2` proves slice 2 on the real panel with the package
`relical-0.4.0-S2-L1-6faa7e9.zip` (0.4.0 release 2, built by
`build-panel.sh` from `6faa7e9`, the commit that lists a job that is off
in the inventory; the later commit changes only
`panels/plesk/tests/docker`, which the package does not ship). The first
runs of this task were made on `relical-0.4.0-S2-L1-8866828.zip`, built
before that fix (see "Found by the lab" below). Its three parts use their own
containers and ran at the same time as three runs of the script with
`NAME=relical-v2-s2-l1` and one part each:

    SLICE=2 NAME=relical-v2-s2-l1 PARTS=fresh ZIP=<package> v2-lab.sh
    SLICE=2 NAME=relical-v2-s2-l1 PARTS=regression ZIP=<package> BASE_ZIP=<0.3.0> NEXT_ZIP=<release 3> v2-lab.sh
    SLICE=2 NAME=relical-v2-s2-l1 PARTS=upgrade ZIP=<package> PREV_ZIP=<slice 1 package> v2-lab.sh

### The timer in the lab

`relical-jobs.timer` elapses at :00, :15, :30 and :45; the checks wait
for the real timer and never start `relical-jobs.service` by hand. A
job's slot is the first whole minute at least a minute ahead of the
container's clock (`date +%Z%z` in the container: the core's zone, the
zone Runs are counted in; UTC+0000 in the image), and the timer's next
elapse (`NextElapseUSecRealtime`) must be at least two minutes away,
else the check waits for it to pass (`lab_slot`, `wait_elapse_gap`).
A start must come from `backup --due`: the run log's note `job J
started, due at <slot>` for that slot, and every start line of `backup
--job J` written by a pass (its pid is that of a start line of `backup
--due`), none by Run now (`log_due_start`). Each wait has a budget of
1020 seconds from the slot to the start and 1800 seconds for the run.
A pass that should start nothing is proved by
`ExecMainExitTimestamp` of `relical-jobs.service` later than the
elapse, with no start line and no new copy of the job. The first timer
check of each part runs against the timer as the package installs it.
The later waits (Turn off and Turn on, the upgrade from the slice 1
package) add, in the lab container only, the drop-in
`relical-jobs.timer.d/lab-every-minute.conf` (`OnCalendar=`,
`OnCalendar=*:*:00`, `AccuracySec=1s`) after the installed unit files'
checksums are kept, and remove it again with the files checked byte
for byte (`fast_timer`); each such step says so in its ok line. The
owner's lab runs the timer as installed.

### What the lab proved

Fresh part (slice 1's checks, then slice 2's on the same server: the
slice 1 job `Website backup` is `j1`, so the slice 2 jobs are `j2`
Hourly sites, `j3` Site archive and `j4` Big sites):

- [x] 2.1 Hourly sites (every hour at the slot's minute, Keep Hourly 24
      and Daily 7) and Site archive (daily at the slot's time, Keep
      everything), both to `d1`, added over HTTP before the slot and
      the elapse; the Jobs list shows both On with the slot as next run
      and Keep "Everything". The first elapse after the slot started
      both through `backup --due` (786 s after the slot in the first
      run, where the slot fell 13 minutes before the elapse; within the
      budget each time); each made one copy of files and `example_wp`
      tagged `job:<id>` and `relical-job`, and Site archive's forget ran
      no restic ("the job keeps everything"). Hourly sites' Runs were
      then saved as daily at the same time, so no hourly slot falls
      while the later steps count its copies.
- [x] 2.2 The overlap: Big sites (Website files, Keep table) saved with
      Runs three days ahead and then turned off, so only Run now starts
      it. New random data under example.test's `httpdocs`, from 500 MB
      doubled until a `restic backup --dry-run` of it against the
      repository took 30 seconds: 16000 MB (8000 MB took 25 to 27 s,
      16000 MB 45 to 102 s with other labs running). Run now of Big
      sites while it is off ran it once: one new copy of its website
      files tagged `job:j4` and `relical-job`, one start line, and it
      stays off. Once `pgrep` saw its restic backup with the tag
      `job:j4`, `relical forget --job j2` (Keep 24/7, with prune) as
      root. The forget wrote `waiting for the repository of example.test
      at d1`, and its `... is free after 8m33s` and its results come
      after Big sites' backup result for example.test (the backup took
      513 s in the final run); no place note (two places, one each);
      every result OK. The data was then removed from the site.
- [x] 2.3 Run all jobs now (Overview's form, posted with the page's
      token) started Website backup, Hourly sites and Site archive
      once each, as their own processes, and not Big sites, which is
      off; Overview says "Started: Hourly sites, Site archive, Website
      backup. Backup jobs beyond 2 at once wait for a free place."
- [x] 2.4 Site archive's third run (Run now): 6 copies.
- [x] 2.5 Turn off and Turn on (the lab's drop-in): Hourly sites' Runs
      saved as daily at the next minute, then Turn off, both before
      that minute; the pass at that minute ran and started nothing.
      Turn on before the next elapse, nothing else set: `runs_since`
      moved past the missed slot, and the next pass did not run it.
      Runs saved as daily at the next minute: that elapse started it
      through `backup --due` (1 s after the slot), its run and forget
      OK. The drop-in removed, the units byte for byte as before.
- [x] 2.6 After Hourly sites' prunes, the slice 1 job's and a 0.3.0
      `forget --all` with prune, all 6 snapshot ids of Site archive's
      three runs are files in example.test's `snapshots/` at the SFTP
      container (`ls`), and `relical-test.txt` restored over HTTP from
      its first copy matches the site's.
- [x] 2.7 The restore page of example.test offers every job, Big sites
      (off) among them; each job's restore points offer its own files
      copies and none of another job's.
- [x] 2.8 Duplicate opens Add job filled as "Copy of Hourly sites"; the
      Jobs list shows the four jobs, Big sites Off; Overview's Jobs tile
      counts the four jobs that ran, Big sites (off) among them, none
      failed ("4 OK · 0 failed").
- [x] Every Relical screen opened passed S1-F2's checks (70 opened, 46
      checked on their HTML) and added no line to `panel.log`.

Regression part (on top of S2-F3's steps, which are not repeated):

- [x] After the upgrade from 0.3.0, the server has no job record (nothing
      at all in `/etc/relical/jobs`) and no `relical-jobs` unit (and
      systemd knows none), and the four 0.3.0 timers are byte for byte as
      before (`upgrade_check`, `jobs_units_check`). The caller names the
      state it expects (`none` here, `jobs` after the slices' regression
      steps added jobs), so an upgrade that wrongly wrote a job record
      and installed the units fails instead of passing as a server with
      jobs.
- [x] 5.2.1 The job that S2-F3's step adds over HTTP installed the jobs
      units: the package's templates byte for byte, enabled, waiting,
      every 15 minutes, no drop-in; the 0.3.0 units unchanged.
- [x] 5.2.2 Daily sites, added over HTTP with its slot before the next
      elapse, was started by that elapse through `backup --due` (781 s
      after the slot in the final run, 421 s in an earlier one): one
      copy of files and `example_wp`.
- [x] 5.2.3 `relical-backup.service` beside the two jobs ran `backup
      --all` to exit 0: 3 new 0.3.0 copies, listed, a file restored from
      the night's copy matches; every job copy kept.
- [x] 5.2.4 The 0.3.0 `forget --all` with prune, and while its restic
      forget ran (`pgrep`), Run now of j1: the job's backup wrote
      `waiting for the repository of example.test at d2`, then `... is
      free after` after the forget's result; both OK, no place note.
      The 0.3.0 forget of one small repository holds it for a second or
      two, less than Run now takes to reach it (three runs lost that
      race), so the SFTP container is paused once the restic forget
      runs, at most 90 seconds (within the ssh keepalive of 120), as a
      destination that stalls; it is unpaused as soon as the job's wait
      note is in the run log.
- [x] 6 Release 3 over release 2 (`NEXT_ZIP`): a throwaway package built
      by `build-panel.sh` from a scratch copy (`git archive`) of
      `6faa7e9` with `meta.xml`'s release 3, `ApiOps::EXTENSION_VERSION`
      `0.4.0-3` and the installer test's stamp changed in that copy
      only (SHA256 05d14e9f...0b395d56, kept out of the packages folder
      and deleted after the run; the earlier runs used one made the same
      way from `8866828`, SHA256 4aa3f391...dde5c372). Plesk upgrades in place, the control
      interface answers 0.4.0-3, and the jobs units keep their SHA256,
      enabled and waiting, with `relical-backup.timer` and the other
      0.3.0 units unchanged.

Upgrade part (from the slice 1 package as the owner has it,
`relical-0.4.0-S1-F3-27de0ae.zip`):

- [x] On release 1: Lab SFTP and the job j1 added over HTTP (no Runs),
      Run now; no jobs timer. Release 2 over it, in place: the jobs
      timer installed (the package's units, enabled, every 15 minutes),
      j1 unchanged (Runs null, on) and its page reads "When you press
      Run now". Over one elapse (the lab's drop-in)
      `relical-jobs.service` ran (`ExecMainExitTimestamp` after the
      elapse) and j1 was not started: no start line, no new copy.

`run.sh` under `flock` on the same package: PASS (109 screens opened; also on `relical-0.4.0-S2-L1-8866828.zip` before the review).

The final runs, on `relical-0.4.0-S2-L1-6faa7e9.zip` after the review
(12 November 2026, the three parts at the same time, every part PASS,
no `panel.log` line added by any screen):

- fresh: 2731 s, 70 screens and forms opened, 46 checked on their HTML.
  Steps: fresh 1 169 s, 2 3 s, 3 4 s; slice 1.1 to 1.7 1, 5, 5, 54, 2,
  233, 19 s; slice 2.1 1006 s (the wait for the elapse; both jobs
  started 783 and 784 s after the slot), 2.2 885 s (16000 MB written,
  dry runs, the backup of the off job and the forget), 2.3 77 s, 2.4
  7 s, 2.5 221 s, 2.6 14 s, 2.7 24 s, 2.8 2 s.
- regression: 1796 s, 29 opened, 16 checked. Steps: 157, 3, 5, 82, 81 s;
  5.1 77 s, 5.1.2 79 s, 5.1.3 22 s, 5.1.4 79 s, 5.1.5 0 s; 5.2.1 1 s,
  5.2.2 884 s (the wait for the elapse; started 781 s after the slot),
  5.2.3 87 s, 5.2.4 21 s; 6 216 s.
- upgrade: 247 s, 12 opened, 6 checked. Steps: 159, 2, 22, 6, 57 s.

The runs before the review, on `relical-0.4.0-S2-L1-8866828.zip` (every
part PASS, no `panel.log` line added by any screen), with Big sites on
during its Run now and the tile expecting three jobs:

- fresh: 1985 s, 70 screens and forms opened, 46 checked on their HTML.
  Steps: fresh 1 100 s, 2 2 s, 3 3 s; slice 1.1 to 1.7 1, 4, 5, 40, 2,
  230, 15 s; slice 2.1 655 s (the wait for the elapse), 2.2 596 s (16000
  MB written, dry runs, the backup and the forget), 2.3 70 s, 2.4 7 s,
  2.5 216 s, 2.6 13 s, 2.7 23 s, 2.8 3 s.
- regression: 1646 s, 29 opened, 16 checked. Steps: 90, 1, 3, 81, 84 s;
  5.1 79 s, 5.1.2 87 s, 5.1.3 36 s, 5.1.4 85 s, 5.1.5 1 s; 5.2.2 913 s
  (the wait for the elapse), 5.2.3 87 s, 5.2.4 11 s; 6 87 s. An earlier
  run failed in S2-F3's step 5.1 when the second SFTP container did not
  yet offer its ed25519 host key; the rerun passed.
- upgrade: 143 s, 12 opened, 6 checked. Steps: 105, 1, 17, 3, 17 s.

Earlier runs of this task found the lab's own faults, fixed before the
final runs: the pass's start line carries its whole command line
(`-config ... backup --due`) and a Run now's start line too, so the run
log readers match `--due` and `--job <id>` within the args; the Jobs
list writes Keep everything as "Everything"; `unzip -l | grep -q` under
`pipefail` read a package as one without the jobs units.

### What the lab could not show

- Daylight saving (a slot the clock skips or repeats), monthly on the
  last day, and Jobs at once above 2 (the extension writes no
  `jobs_at_once`): proved by the core's unit tests only (S2-C1, S2-C4).
- A real stalled destination for the regression's overlap: the pause of
  the SFTP container stands in for it.

### Found by the lab

- Run now of a job that is off backed up nothing: the inventory listed
  a job that is off for no subscription (`Inventory::jobsCovering`), so
  `backup --job` found nothing to do, although the job's page says Run
  now runs it once. The first runs kept Big sites on until its Run now
  had run.
- Overview's Jobs tile left the job that is off out of its counts:
  four jobs that all ran OK read "3 OK · 0 failed" with Big sites off.
  Same cause: the report's rows of a job come from the inventory's
  lists, so the off job had no last run.

The review sent both back to this task. `6faa7e9` lists every job, on
or off, in the inventory (the contract's section on jobs per
subscription already said so; its restore paragraph is amended), with
`InventoryJobsTest::testAJobThatIsOffIsListedLikeOneThatIsOnSoRunNowBacksItUp`;
an off job is still started neither by `backup --due` nor by Run all
jobs now. The lab now turns Big sites off before its Run now, checks
the copy it leaves, and expects the tile to count all four jobs.

## v2 slice 2: the fix pass (task S2-L2, 12 November 2026)

S2-F4 changed screens the lab quoted and S2-F5 changed how a pass lets
a job's lock go. The lab now reads the new screens and adds checks, each
in `lab-lib.sh` (`FIX_PL`, `fix_check`) with fixture tests in
`lab-lib-test.sh` section 8:

- the tab bar reads Overview, Destinations, Jobs on all three tab pages;
- Overview with nothing set up reads "Add a destination, then a job."
  (not "Relical is installed"), in `v2-lab.sh` and in `run.sh` step 4,
  and no page the fresh part kept says "Relical is installed";
- Add destination and a destination's page name no preset (no
  `dest_preset`) and no storage company, the lab posts no preset, and
  the saved record has no `preset` key;
- the box `relical-dest-host-key` holds Check host key and its result
  line, is no row of its own, and the page script puts it into the Host
  row;
- before any job, without the 0.3.0 settings and `config.json`, the
  administrator's `restore/index?dom_id=<example.test>` answers 200 with
  "No job backs up example.test yet, so there is nothing to restore
  here." and a Jobs link, and the body says neither "every night" nor
  "config.json"; once the job has run, the same address shows the job's
  restore points as before;
- the upgrade part: the record the slice 1 package wrote with `"preset":
  "none"` is unchanged by the install, listed, opens without a preset,
  tests OK (the test's last-result write leaves the key out, as the
  contract says of any write), backs up by Run now, and its Save writes
  the next revision without the key.

Each new check was run once against the release 2 package
(`relical-0.4.0-S2-L1-6faa7e9.zip`) on a fresh lab server of its own,
reading its pages with the same `FIX_PL` checks and the same posts: every
check failed there, for the reason it names (tabs Overview, Jobs,
Destinations; "Relical is installed"; the core's `config.json` error on
the Backups page; `dest_preset`, Preset and the storage company on both
destination pages; the host key box a row of its own; the record and its
next save keeping `preset`).

- [x] Release 3, first build (`relical-0.4.0-S2-L2-47d4ba9.zip`):
      stopped by a finding. The fresh part failed at slice 1.1.1: every
      restore page answered 500, "Class "Noiz\Relical\RestoreFlow" not
      found" at `RestoreController.php:80` in `panel.log`. S2-F4 gave the
      controller a property default that reads `RestoreFlow::PROCEED`;
      PHP evaluates it when Plesk creates the controller, before `init()`
      loads the autoloader (the fault S1-E4 found with class constants).
      Fixed in `aff42e8`: `init()` sets the value, and
      `ControllerConstantsTest` now also refuses a controller property
      default that reads another class. The upgrade part found a fault of
      the lab: it expected the key to stay until the Save, but Test
      connection writes the record.
- [x] Release 3 (`relical-0.4.0-S2-L2-aff42e8.zip`), the three parts at
      the same time in their own containers, scripts at `fe63219`:
      fresh PASS in 2074 s (74 screens opened, 50 checked on their HTML,
      no line added to `panel.log`), regression PASS in 1684 s (NEXT_ZIP
      a throwaway release 4; 29 screens, 16 checked, no line), upgrade
      PASS in 212 s (PREV_ZIP the slice 1 package
      `relical-0.4.0-S1-F3-27de0ae.zip`; 20 screens, 11 checked, no
      line). Three lab faults found on the way and fixed: with one job
      and no 0.3.0 settings the Backups page shows the job as plain text,
      not a select; the check that opens it read j1's restore points into
      the restore screens' five-minute cache, which slice 1.7 then read
      stale, so the lab clears it with `cache-clear.php`; and the
      "Relical is installed" check now reads Plesk's own pages (the login
      link's landing page) whole. `run.sh` PASS in 607 s under the flock
      with OLD_ZIP 0.2.2 (109 screens, 83 lines in `panel.log`, no ERR
      but a message the page showed or an expected refusal).
- [x] The owner's slice 2 lab upgraded in place to this package
      (`plesk bin extension -i`): job and destination records, each
      job's snapshot ids and the repository's unchanged, the jobs timer
      enabled, the installed binaries matching `SHA256SUMS`, and both
      ways in (a `plesk login` link and the login page with the
      administrator's password) landing on Overview.

## v2 slice 3: lab facts for slice 4 (task S3-L1, 13 November 2026)

Two facts slice 4 builds on, measured on one subscription in worker
labs on the official `plesk/plesk:latest` image (Plesk Obsidian
18.0.81.4). Nothing was timed on a real server. The scripts are on the
throwaway branch `v2-task/S3-L1` (never merged): `config-facts.sh` and
a version of `inventory-reads.sh` that takes `NAME` and `ZIP`.

### Lab fact 5: one subscription's Plesk configuration through restic, and put back

Lab: `KEEP=1 SLICE=0 PARTS=fresh v2-lab.sh` with the release 3 package
(PASS), then `config-facts.sh` against it. The bundled restic 0.19.1
wrote to a local repository whose key file is also
`PLESK_BACKUP_PASSWORD` (rule 25).

- Ten calls of `restic backup --tag panel-config --stdin-filename
  example.test-config.tar --stdin-from-command -- plesk bin pleskbackup
  --domains-name example.test -exclude-mail -exclude-files
  -exclude-databases -exclude-logs -output-file stdout`: every one exit 0,
  one snapshot each, about 14.2 KB stored per call, nothing on stderr;
  median 63.1 s, slowest 65.1 s.
- Ten calls of the same `pleskbackup` alone into `/dev/null`: median
  61.5 s, slowest 85.4 s (the first). restic adds about 1.5 s.
- Where the minute goes: Plesk's own backup log shows the dump done in
  about 2 s; `pleskbackup` hands the work to its task daemon and asks
  for the task's status 2 s in and then once a minute
  (`/var/log/plesk/PMM/pmmcli.log`), so a call never ends in under
  about 61 s. `pleskbackup --help` offers no asynchronous mode.
- The dump: a GNU tar of 62,483 bytes with 12 entries
  (`backup_info_<stamp>.xml`, `backup_pd_`, `backup_conf_`,
  `backup_privatekey_` `.tzst` parts, `dump-header`, `dump-index`,
  `archive-index`, `.discovered/`); `pleskrestore --info` reads it as
  type Domain, example.test.
- One whole-server configuration dump as 0.3.0 runs it
  (`pleskbackup --server ... -include-server-settings`): 63.1 s,
  955,126 bytes. This is route B's cost per run on a server with one
  subscription; it pays the same one-minute poll.
- Put back: `PLESK_BACKUP_PASSWORD=<key> plesk bin pleskrestore
  --restore <file> -level domains -filter list:example.test
  -configuration-only` with the file where it was (dumped by
  `restic dump`): accepted at the first try, exit 0, 66.6 s, no output.
  - The A record `relicaltest` came back to 192.0.2.10 and 192.0.2.20
    was gone.
  - alice's password came back: the old one authenticates again, the new
    one fails (`doveadm auth test`).
  - memory_limit: the subscription's PHP settings
    (`plesk bin subscription --show-php-settings`) read 256M again, but
    the site's own settings (`plesk bin site --show-php-settings`) and its
    `php.ini` read 128M, Plesk's default, neither 256M nor 512M. So it
    came back only in part.
  - alice's INBOX (1 message), example_wp (1 row) and
    `httpdocs/relical-test.txt` (sha256) were unchanged.
- Route: B. Route A needs every call within 30 s and every call took
  more than 61 s; at the slowest, 1,000 subscriptions one call each
  would take about 65,100 s (18.1 hours) of a 20-hour job limit.

### Lab fact 6: the switch Backup with Relical, read in bulk

Lab: `inventory-reads.sh` with `NAME=relical-v2-3-proto-b` and a
throwaway package that adds the permission `relical_backup` (default
false), which Plesk names `ext_permission_relical_relical_backup`.
PASS, 59 checks: 57 ok, 2 not observable (as before), 0 FAIL (the run
was at commit c9aa0f6; review then made each case fail when
`subscription_settings --info` gives neither true nor false, and count a
difference from MODEL under its own label, proved by
`inventory-reads-test.sh`; the lab was not rerun).

- Set on a plan with `plesk bin service_plan -u 'Default Domain'
  -ext_permission_relical_relical_backup false|true`, on the add-on plan
  `Backup` with `plesk bin service_plan_addon -u Backup
  -ext_permission_relical_relical_backup true`; the add-on plan attached
  and removed with `<webspace><add-subscription>` and
  `<webspace><remove-subscription>` with its plan GUID (both `ok`).
- Read two ways: the inventory's `<webspace><get>` with
  `<permissions/>` added to its dataset, through `pm_ApiRpc`; and one
  psa query (`domains`, `Subscriptions`, `SubscriptionProperties`
  `permissionsId`, `Permissions`), with `plesk db -Ne` and from PHP
  through `pm_Bootstrap::getDbAdapter()`. Both agreed with each other and
  with `plesk bin subscription_settings --info` in every case, and none
  added a line to `panel.log`.
- As installed: false. (1) plan off, add-on attached: true. (2) plan on,
  no add-on: true. (3) plan off, add-on removed: false. (4) plan off and
  add-on attached: true; the subscription's own value set false with
  `subscription_settings --update` locks it (locked true); the plan then
  set on: still false; after `--unlock-subscription` and
  `--sync-subscription`: true, locked false. All as MODEL rules 8 and 10
  expect. `synchronized` read true in every case, the locked one too.
- Timings, ten runs each, inside PHP: the webspace get as the inventory
  sends it, median 0.575 s, slowest 1.479 s; with `<permissions/>`,
  median 0.538 s, slowest 0.607 s (no cost that stands out from the
  noise); the psa query from PHP, median 0.0006 s; with `plesk db -Ne`,
  0.020 s wall.
- 1,000 subscriptions: five webspace gets of 200 ids, 5 x 0.607 s =
  about 3.0 s worked out, of which the switch adds at most about 0.16 s;
  the psa query is one query. One subscription shows the cost of a call,
  not how it grows with 200 ids in it.
- Route: the batched webspace get with `<permissions/>`. Both reads pass
  (well within 50 s, no `panel.log` line), and every Plesk read of the
  inventory already goes through `PleskSource` and API-RPC.

### What the lab cannot show

- 1,000 subscriptions, or a webspace get with 200 ids in it (the trial
  licence allows one subscription).
- A real WHMCS attaching and removing the add-on plan.
- A reseller's plan or add-on plan carrying the switch.
- Whether a real server's `pleskbackup` keeps the same one-minute status
  poll under load.

- [x] `config-facts.sh` against a held `v2-lab.sh` lab: every timing and
      value printed; the lab removed with `v2-lab-down.sh`.
- [x] `inventory-reads.sh` with `NAME` and `ZIP`: PASS; the container
      and the throwaway package removed.

## v2 slice 3: the lab run (tasks S3-L2a to S3-L2c, 16 November 2026)

`v2-lab.sh SLICE=3` proves slice 3 on the real panel with the package
`relical-0.4.0-S3-L2-bbc896c.zip` (0.4.0 release 4, built by
`build-panel.sh` from `bbc896c`; the later lab commits change only
`panels/plesk/tests/docker`, which the package does not ship). The work
was split in three: S3-L2a stamped release 4 and taught the lab the
slice 3 screens and posts, S3-L2b added the slice 3 checks and the
upgrade part, and S3-L2c the owner's lab. Every run used the image
`plesk/plesk@sha256:9af0b58c...` (Plesk Obsidian 18.0.81), whose
containers run in UTC.

S3-L2a changed the lab's helpers to post what the slice 3 pages post
(the time as an hour and a minute select, `job_back_up`, `job_covers`,
`job_keep_yearly`, `dest_type`), and added checks in `lab-lib.sh`
(`FIX_PL`, with fixtures in `lab-lib-test.sh` section 8): `tabs` (the
six tabs), `steps` (Overview's set-up block in each state, and neither
"Relical is installed" nor "Add a destination, then a job." on any page
the fresh part keeps), `notyet` (Recovery, Settings and Log), `destform`,
`destlist`, `jobslist`, and `nocover` (no administrator page of v2
shows the word cover, covers, covered or covering, read from what the
page shows, not from ids or scripts). With them, `SLICE=2 PARTS=fresh`
passed on release 4 (1513 s), and `run.sh` passed under the flock with
OLD_ZIP 0.2.2.

S3-L2b added `slice_3` (thirteen steps), `regression_3` and the upgrade
part, which takes one server through every release:

    SLICE=3 NAME=relical-v2-3-l2 PARTS=fresh ZIP=<package> v2-lab.sh
    SLICE=3 NAME=relical-v2-3-l2 PARTS=regression ZIP=<package> BASE_ZIP=<0.3.0> NEXT_ZIP=<throwaway release 5> v2-lab.sh
    SLICE=3 NAME=relical-v2-3-l2 PARTS=upgrade ZIP=<package> FIRST_ZIP=<release 1> PREV_ZIP=<release 3> v2-lab.sh

The throwaway release 5 was made from a scratch copy of `bbc896c` with
every stamp raised, used once and deleted.

### What the lab proved

Fresh part (slices 1 and 2, then slice 3 on the same server):

- [x] 3.1 Overview with Lab SFTP and four jobs: the six tabs; "Set up
      backups in three steps" with Destinations Done ("Lab SFTP, test OK
      <time>"), Jobs Done ("4 jobs"), Recovery Not available yet and the
      recover line; then the Jobs tile, Run all jobs now, the
      Subscriptions table and the 0.3.0 link, in that order. Recovery,
      Settings and Log each show only "Not available yet in this
      version."
- [x] 3.2 Add a destination as the screens sheet draws it (six
      destination types, four greyed; Port and Check host key on the Host
      row; Sign in with; More options), and the Destinations list with
      Name, Destination type, Where and Last test.
- [x] 3.3 Test connection removes only its own file: ten tests of the
      saved destination and ten of the typed values each answered "Relical
      wrote, read back and removed a test file in relical on
      sftp.example.test."; the folder (1034 files and folders, the
      repository and a decoy named like a test file among them) was the
      same before and after, file for file (type, mode, owner, size,
      SHA-256), and the decoy unchanged. A test of `relical2` left it
      empty.
- [x] 3.4 A folder on this server: `/var/www/vhosts/x`, and a link under
      `/var/backups` that leads into `/var/www/vhosts`, refused with the
      sheet's lines; `/var/backups/relical-lab` created and tested OK,
      saved as a folder destination; a job backed up to it by Run now and
      a file restored from it matches the site's.
- [x] 3.5 Add a job opens with the usual settings (the whole
      subscription, the whole server with "1 subscription", Daily at
      01:00 with the next three runs, Keep 14 days, 8 weeks, 12 months,
      0 years); `jobs/next-runs` gives the same three times and 30 backups
      kept, and no times with "Only when I press Run now".
- [x] 3.6 Save and run now of Daily backup: its page says J2, the run
      backs up mail, website files and `example_wp`; the job's record
      keeps `whole_subscription` with the sources files, db and mail, and
      `config.json`'s entry has the sources and no `whole_subscription`.
      Add a job then opens as "Daily backup 2".
- [x] 3.7 Job mail survives other forgets: after three 0.3.0 backups,
      two more of Daily backup (three copies each of mail, website files
      and `example_wp`) and one of a job Mail only, `forget --all` kept
      every job copy and thinned the 15 0.3.0 copies to 6; `forget --job`
      of Daily backup removed no 0.3.0 copy and none of Mail only's.
- [x] 3.8 restore/index with Daily backup has the Mail section and the
      sheet's paragraph; restore/mail offers the job's mail copies, not
      0.3.0's; alice@example.test restored into "INBOX.Restored
      2026-11-16 a085bdf6" on Plesk's Dovecot 2.4.5: all 10 messages,
      each folder under its name with its count, her other folders
      unchanged.
- [x] 3.9 A years row changes no older job's forget: the job Yearly
      (Keep 1 year) runs restic `forget ... --keep-daily 0 --keep-weekly 0
      --keep-monthly 0 --keep-yearly 1 --keep-tag archive --prune`, and
      Hourly sites keeps its release 3 line with no `--keep-yearly`
      (read with `pgrep -af` while the SFTP container was paused).
- [x] 3.10 The saved job's page shows Back up, Subscriptions, Keep and
      Destination as text; Save with Runs Hourly on a daily job is
      refused with J5 and changes nothing; Weekly on Sunday is saved.
- [x] 3.11 The Jobs list's columns and rows as the sheet's 8c, and Run
      all jobs now from the Jobs tab leads back to it.
- [x] 3.12 The package carries the stand-in icons.
- [x] 3.13 No v2 administrator page shows the word cover.

Fresh PASS in 2051 s: 150 screens and forms opened, 82 checked on their
HTML, 64 administrator pages read for the word cover, 33 lines added to
`panel.log`, none an ERR line.

Regression part (0.3.0, then release 4, then the throwaway release 5):
the 0.3.0 connection probe still only lists and leaves the 0.3.0
repositories as they were; Test connection of the 0.3.0 folder's
values leaves it as it was; a whole-subscription job's mail copy stands
in the 0.3.0 repository and the 0.3.0 night keeps every job copy; with
the 0.3.0 settings saved, the job's mail restore page offers its own
copy and none of 0.3.0's. PASS in 1325 s (38 screens, 22 checked, no
line in `panel.log`).

Upgrade part (release 1, then release 3, then release 4 on one
server): the four record files the earlier releases wrote (a
destination with `preset`, a job without Runs, Hourly sites and Site
archive) are byte for byte as before by `cmp`; `config.json`'s job
entries, each job's snapshot ids and the restic forget lines of two
jobs are the same; the pages read the old records; the release 1
destination lists, tests, backs up and loses `preset` at its next save;
one elapse of the jobs timer starts nothing for the job without Runs.
PASS twice (230 s and 202 s; 31 screens, 18 checked, no line).

Each check S3-L2b added was run against release 3 on a lab of its own:
all 15 that must fail there failed for the reason they name, and each of
the 12 guards that nothing changed failed with one planted change.

### The owner's lab

    SLICE=3 HOLD=1 NAME=relical-v2-demo-3 ZIP=<package> v2-lab.sh

`slice_3_hold`, over HTTP as a person would: alice@example.test gets
two more messages in INBOX and three in a new folder Lab Folder; the
destination Lab SFTP (SFTP server sftp.example.test, port 2222, user
u000000-sub1, folder relical); one job, Daily backup, with every value
Add a job opens with (checked on the page first), saved with Save and
run now; its first run finished OK. Nothing else is saved.

- [x] Overview: Done, Done, Not available yet ("Lab SFTP, test OK
      <time>", "Daily backup"), the tile "1 OK · 0 failed" with Run all
      jobs now.
- [x] The Jobs list: "Daily backup | The whole subscription / Plesk
      configuration is not available yet. | The whole server (1) | Lab
      SFTP | Daily at 01:00 | 14 days · 8 weeks · 12 months | OK <time> |
      <tomorrow> 01:00".
- [x] The restore page of example.test with Daily backup has its Mail
      section with Restore mail.
- [x] Test connection (not saved) of the folders relical2 and relical3:
      each OK and left empty.
- [x] The job's record keeps `whole_subscription`, `config.json` does not;
      the jobs timer as the package installs it, no drop-in.
- [x] Both ways in, with curl: a fresh `plesk login admin` link with
      `success_redirect_url=/modules/relical/index.php`, and a POST of the
      administrator's name and password to `login_up.php`; each ended 200
      at `/modules/relical/index.php` on Overview with the set-up block and
      the tile, and `/logout.php` after it.
- [x] Webmail: Plesk's Roundcube answers only at the name
      webmail.example.test (the address alone gives Plesk's default page
      or 404); with that name pointed at the lab (`curl --resolve`)
      alice@example.test logs in. The workstation does not resolve the
      name, so the check the owner can see after a mail restore is its
      status page, which names the new folder and counts the messages.

PASS in 131 s (17 screens, 10 checked on their HTML, no line in
`panel.log`). The same hold ran first on a worker's lab of its own
(PASS in 144 s), which was removed.

### What the lab could not show

- More than one subscription (the trial licence allows one).
- The four other Subscriptions choices and Except: not built in this
  slice, shown as not yet available.
- Plesk configuration in a job: not built in this slice.
- Job mail of a domain whose mail the 0.3.0 email archive holds: proved
  by the core's test of S3-C1 only.
- A real WHMCS.

### Found by the lab

Nothing wrong in the code: the pages and the core answered as the
contract says.

## v2 slice 3: the fix pass (tasks S3-F1 to S3-F5, 16 November 2026)

After the lab run above, release 4 was clicked through in a browser
(Chromium, 1440 px wide, on a lab of its own). The browser found faults
no curl check could see, because they depend on Plesk's style sheet,
on Plesk's form script and on the order in which a page's scripts run:
the Host row broken in two, a refused save that left an error box for
the next page, a Host error shown on Port, a result line under Keep
that never changed, the buttons of Add a job, the J5 refusal said twice,
a Keep error that pushed its unit word away, empty ticks under The
whole subscription, a Jobs list that did not reload itself while a job
ran, a restore's status page that lost its job, and a sentence with no
full stop for a host that gives no key. S3-F1, S3-F2, S3-F3 and S3-F5
fixed them in the extension; the corrected package keeps the number
0.4.0 release 4, because the first one was never installed outside
the labs of this build:

    relical-0.4.0-S3-F4-85cdd8c.zip   (built from 85cdd8c; the first
                                       package relical-0.4.0-S3-L2-bbc896c.zip
                                       is superseded)

### The checks added

`slice_3` now checks over HTTP what HTTP can show of each fault:

- 3.2: Add a destination and the page of d1 hold the Host row's rules
  (a wrapping flex line; Port's row and its box `display: contents`;
  the Port row's `::before` and `::after` off; the two error lines and
  the host key line under it, in that order).
- 3.2: Check host key of port 2223, where no SSH server answers, says
  "sftp.example.test gave no ED25519 host key on port 2223. Check the
  host name and the port, and that the backup server lets this server
  in, then press Check host key again."
- 3.2: Save with the name Lab SFTP, which is taken, is refused under
  Name with no redirect, stores nothing, and the Destinations tab opened
  next shows no error box. The status messages are read from the page's
  data (`"data":{"status":[...]}`), where Plesk writes them, not from
  elements.
- 3.5: on Add a job, the script that fills the result line stands after
  `#relical-keep-result`.
- 3.6: while Daily backup's first run holds its lock, the Jobs list
  carries its reload (`<meta http-equiv="refresh"
  content="5;url=/modules/relical/index.php/jobs/index">`) and shows the
  job Running. The SFTP container is paused for that one reading, so the
  run cannot end between the two readings of the lock around it.
- 3.8 and 3.8.1: a mail, a files and a database restore started from
  Daily backup each lead to the status page with `&job=`, and the
  page's reload, Reload now (while it runs) and Back to the backups
  carry the job; Back's page names Daily backup.
- 3.10: the page opened after the J5 refusal shows no error box; a Save
  from a page opened before the job's last save is refused under Name
  ("This job was changed since the page was opened; ..."), changes
  nothing, and the Jobs tab opened next shows no error box.
- 3.11: with no job running, the Jobs list does not reload itself.

Each was run once on a lab made from the superseded package (`SLICE=0
HOLD=1`, then the same posts and pages; removed after), and each failed
there: the Host row's rules missing on both pages; Check host key of
port 2223 answered "[sftp.example.test]:2223 did not offer an ed25519
host key"; the Destinations tab after the refused save showed the error
"Name is already used by another destination."; the result line's
script stood before its line (offsets 33202 and 44843 in the page's
content); no reload on the Jobs list while the run held its lock; each
status page's reload and Reload now without the job, and Back to
restore/index without it; the Jobs tab after the stale save showed
"This job was changed since the page was opened; ..." as an error. The
page after the J5 refusal showed no error box on that package either:
that refusal was never queued (as S3-F2 measured), which is why the
stale save is checked beside it.

### A message read after a redirect

In one of S3-F2's three lab runs, J2 was not on the job's page right
after Save and run now. The likely cause is Plesk's own: it can answer
the form post before it writes the session that holds the queued
message, so a GET sent at once can miss it and the next page shows it.
Where the lab reads such a message after a redirect (`msg_page`: J1 and
J2, a destination's "saved", Turn off and Turn on, Started on Overview
and on the Jobs tab) it reads the page a second time before it fails,
and counts how often the first reading missed. No other check was
loosened. In these runs the first reading missed it 0 times: 13
messages read in the fresh part, 4 in the regression part, 0 in the
upgrade part (its forms are an earlier release's), 2 in the owner's lab.

### The runs

The three parts as S3-L2b ran them, with the scripts at `85cdd8c`:

- [x] fresh: PASS in 2091 s (176 screens and forms opened, 103 checked
      on their HTML, 33 lines in `panel.log`, none an ERR line).
- [x] regression (NEXT_ZIP a throwaway release 5 made from a scratch
      copy of `85cdd8c` with every stamp raised, deleted after): PASS
      in 1795 s (42 screens, 26 checked, no line in `panel.log`).
- [x] upgrade (FIRST_ZIP release 1, PREV_ZIP release 3): PASS in
      1046 s, of which 874 s waiting for a quiet part of the hour
      (31 screens, 18 checked, no line).
- [x] `run.sh` under the flock with OLD_ZIP 0.2.2: PASS in 673 s (109
      screens, 83 lines in `panel.log`, no ERR but a message the page
      showed or an expected refusal).

The regression and upgrade parts were started beside the fresh part
first and each stopped at its first step, "Plesk did not answer on
8880 within 15 minutes": a fault of the workstation, not of the
package. Five Plesk containers of other labs were running beside the
fresh part's, the swap was full, and the upgrade part's third Plesk
container, which did come up, logged "Failed to create inotify watch
... Too many open files" at its start. The upgrade part failed so once
more beside the fresh part, then passed on its third start (with KEEP=1
to look inside the container; it was removed after); the regression
part passed on its second start, alone.

### What the fix pass could not show without a browser

Which rule wins inside Plesk's form, where a box stands and what a
person sees: the Host row on one line and each error under its own
field; no error box after a corrected save; the result line following
Keep and Run this job; the Keep and Run this job rows with an error;
J5 said once; the three buttons of Add a job before and after a refused
save and while the form is sent; the ticks under The whole
subscription; the Jobs list turning from Running to its result by
itself; Back to the backups after a restore from a second job. These
are left to the browser pass on a lab of its own made from the new
package, with the 27 steps of the hand-over check list.

### The owner's lab

relical-v2-demo-3, made by S3-L2c from the superseded package and never
given to the owner, was taken down and made again from the new package
with `SLICE=3 HOLD=1 NAME=relical-v2-demo-3`: PASS in 346 s (18
screens, 11 checked on their HTML, no line in `panel.log`). It holds
what S3-L2c's lab held: the destination Lab SFTP, the job Daily backup
saved with Save and run now and its first run OK, alice's messages in
INBOX and Lab Folder, nothing else. Plesk records 0.4.0 release 4, the
installed binaries match `SHA256SUMS`, and both ways in (a fresh `plesk
login admin` link and a POST of the administrator's name and password
to `login_up.php`) ended 200 on Overview with the set-up block, Daily
backup and "1 OK · 0 failed", each followed by `/logout.php`. The SFTP
server has a new host key, which the hold note gives.

## v2 slice 4: plans, owners and the switch read in bulk (task S4-E1, 16 November 2026)

Lab: `NAME=relical-v2-4-e1 ZIP=<the package built from 168eead>
OUT=<scratch> inventory-reads.sh` on `plesk/plesk:latest` (Plesk
Obsidian 18.0.81.4). PASS, 97 checks: 94 ok, 3 not observable, 0 differ
from the model, 0 FAIL; the container and network removed. What it
observed is in `docs/contract/0.3.0-pinned-plesk.md`, "The facts read
only when asked (task S4-E1)" (R10 to R15).

- Section 6 (from S3-L1, now with the package of this branch): the
  seven cases of the switch, read through the webspace get of scope
  plan-items and of scope all, agree with `subscription_settings --info`
  and with the psa query in every case; case 4b is locked, synchronized
  true.
- Section 7: the customer read by id carries the customer's guid;
  example.test's vendor-guid is the administrator's GUID and no reseller
  has it; the plan lists name each plan and its owner; the empty-filter
  reads list every service plan and every customer. Every new read adds
  0 lines to `panel.log`; the times are in the contract section.
- `inventory-reads-test.sh` proves the counting helpers without Docker.

### What the lab cannot show

- A reseller's customer, and so its subscription's vendor-guid and its
  own owner fields (the trial licence allows one client account).
- More than one subscription, or a get with 200 ids in it: the
  1,000-subscription request counts are pinned on the stand-in.

- [x] `inventory-reads.sh` with `NAME` and the package of this branch:
      PASS.
- [x] `inventory-reads-test.sh`: PASS.

## Docker Plesk run, 29 October 2026 (final)

`run.sh`, unmodified, passed on `main` at `4f00a6c` ("Command refuses ls
--subscription _server with --path, as the core does"), with the fixes from
the pre-pilot section above in place. Commands, in order:

    make tools
    make plesk-ext
    panels/plesk/tests/docker/run.sh

It exited 0 on the first attempt (47 lines of output). `run.sh` runs under
`set -euo pipefail`, stops at the first failed check, and prints `PASS`
only after the last step, so exit 0 means every step passed:

1. containers (Plesk with systemd, `atmoz/sftp` as the Storage Box)
2. Plesk and test data
3. install: binaries match `SHA256SUMS`; modes on `/etc/relical`, the keys,
   ssh and `mysql.cnf`; timers enabled; no `config.json` yet; `OnFailure=`
   and `relical-notify@` in place; `plesk bin extension --exec relical`
   reaches root; `relical-root` clears the environment (`PHP_INI_SCAN_DIR`
   and `PHPRC` do not reach PHP)
4. settings, host key, probe: the settings page shows the key and the
   unconfigured status; the forgery token is required, field errors show,
   saving writes `config.json` 0600, the inventory resolves and the timer
   moves to 02:15; the host key scan matches `ssh-keygen -l`, a changed key
   pins nothing, `known_hosts` is 0600, the probe fails and then connects
5. backup: mail, files, database and panel-config backed up with the real
   `pleskbackup`, no dump left on disk, status and report; the deliberately
   failed run (the "Job for relical-backup.service failed" lines in the log
   are this step) starts the failure notice
6. restores, as the customer screens start `restore-run.php`
7. HTTP: administrator and customer screens, with the `panel.log` check
8. a stopped run and a timed-out run
9. install edge cases (reinstall and removal)

The same commit passed the other suites:

- `gofmt`: 0 files to format
- `go vet` and `go vet -tags integration`: clean
- `make test`: 218 top-level tests (259 with subtests) pass, 0 fail
- `make integration`: 232 top-level tests (273 with subtests) pass, 0 fail
- `make e2e` (`--network host`): E2E PASS
- `composer test`: OK, 718 tests, 1579 assertions
- `php -l`: 97 of 97 files OK
- `bash -n`: 6 of 6 scripts OK
- `sh -n`: 1 of 1 script OK

Checks made while closing the pre-pilot fixes:

- `go test ./...` (core): all ok
- `go test -race -run TargetAppears ./internal/restore`: PASS (the
  `renameat2` and EXDEV-fallback subtests)
- `composer test`: OK, 718 tests, 1579 assertions
- the step 7 `panel.log` grep logic, simulated on a sample `panel.log`: 4
  cases, all as intended
- a PHP probe of `RestoreRecord::recentCustomerRestores` and
  `customerError`: the race, the pre-check, root-owned files, the database
  rename and 7 leak negatives
- a differential probe of 13 `ls` argument vectors against the built core
  binary and `Command::parse`
