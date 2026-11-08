# Email archiving: a guide for administrators

This guide is for the administrator of a Plesk server with Relical for Plesk 0.3.0. It covers setting email archiving up, the daily checks, and what to do when something needs attention. The [extension's README](../panels/plesk/README.md) describes every screen and the install, upgrade and rollback steps; the [repository's README](../README.md) describes how the core archives, removes, restores, holds and purges, and every command. The client's side is in the [client guide](client-guide.md), which you can give to clients as it is.

The pages named below are under Extensions > Relical for Plesk unless another place is given. Every action on a page has a command-line form, given in brackets; run commands as root (`/usr/local/lib/relical/relical`, with the default configuration).

## What email archiving does

Archiving works per mail domain. For an archived domain, Relical copies every message of every mailbox into an archive of that domain's own on the Storage Box, beside the backups (`<path>/_archive/<archive id>`), and reads each batch back before it counts as archived. A run starts every hour and archives each domain whose interval (24, 12 or 6 hours) has come round. The archive records every message, folder and run, so clients can restore everything, one folder, or a mailbox as it was after any run, also from mailboxes deleted since.

In copy mode the mailboxes are left alone. In copy-and-delete mode, mail older than the chosen age is also removed from the mailboxes, but only after Relical has fetched its copy from the Storage Box again and compared it, in the same run. Flagged messages stay unless you change that, and folders made by restores are never emptied.

Once an archive's first pass is complete, the nightly mail backup leaves that domain out: the archive is its mail backup. Where "Back up" on the settings page is "Every subscription", the domain is backed up by the mail backup again whenever its archive stops (frozen, held, an open alarm, or no success for twice its interval). Where it is "Subscriptions whose plan includes a Relical item", no subscription has a mail backup: the plan item "Email archiving and backup (Relical)" gives the archive only, so the nightly mail backup of such a subscription ends with the upgrade to 0.3.0, before the archive's first pass is complete; while its archive is stopped no new copy of its mail is made; and when the item is taken off, its mail has neither an archive nor a backup.

## Before the first archive

1. **Storage Box.** The archives use the Storage Box and SSH key the backups use; nothing new is needed there. Switch on the Storage Box's own snapshots in its settings and keep them for weeks: once copy and delete removes mail, the archive holds the only copy, and Relical keeps no second copy of an archive.
2. **Key escrow.** Every archive has its own key on this server, and without it the archive cannot be read. Make an escrow key pair on your own computer, not on the server: `relical escrow-keygen` (the core binary runs anywhere and needs no configuration) or `age-keygen`. Keep the secret identity (`AGE-SECRET-KEY-1...`) in your password manager. Paste only the public key (`age1...`) into "Escrow recipients" in the Email archiving section and save. Click **Upload now** and check that "Last verified upload" shows a time. From then on the keys are uploaded every day at 05:30, and whenever a new archive is created. Copy and delete cannot be chosen, and nothing is removed from any mailbox, while there is no recipient or the archive's key is not in a verified upload.
3. **Defaults.** In the Email archiving section choose what a subscription without settings of its own gets: "Archive mail every", the default mode (copy is the safe default), "Age in days" for copy and delete, and "Keep flagged messages in the mailboxes". Then choose what clients may change ("Clients may change": how often, copy and delete with the age, backup copies, switching a domain off), the intervals they may choose, "Youngest age a client may choose (days)" and "Most backup copies a client may keep".
4. **Hold period.** "Hold period after archiving ends (days)" (365 by default) is how long an archive is kept after archiving ends for its domain before it can be purged. Leave "Purge held archives automatically" off unless you have decided that held archives should be deleted without anyone looking at them.

## Switching archiving on

A domain is archived when any of these switches it on, and none switches it off:

- **The plan item.** On a service plan (or among a subscription's own plan items), the custom plan item "Email archiving and backup (Relical)" switches archiving on for the subscription's **main domain**.
- **The administrator.** On the subscription's page ("Manage" in the status table), set a domain's switch to **On**. **Off** switches it off whatever any other source says. **Automatic** leaves it to the plan item, the billing system and the client.
- **A billing system** through the control interface (`archive-enable`; see the extension's README).

A client can switch a domain off where you allow it, never on. The subscription page shows for each domain its switch, the sources and the result. Changes take effect at the next archive run, within the hour. Use **Archive now** on the subscription page to start a domain's archive at once (`relical archive --domain example.test`).

The first run copies the whole of each mailbox and may take several runs on a large domain: each run copies up to its budget and the archive is "behind" until it has caught up. The subscription page shows how much is left.

## Settings for one subscription

On the subscription's page, under Settings, you can override the mode, the age, the interval, whether flagged messages are kept, and the backup copies kept (daily, weekly, monthly, latest) for that subscription, and lock any of them for the client ("The client may not change"). The table shows each value in force and where it comes from: the client, the administrator (this subscription) or the global default. A client's value outside the limits is ignored, and the page says why.

"Freeze archiving of every domain of this subscription" pauses archiving: nothing is copied or removed, the client's archive pages show "not available", and nobody can restore from it; backups go on. Archiving resumes where it stopped when you lift the freeze. Plesk's own suspension of a subscription freezes its archives in the same way, as does a billing system's freeze.

## Copy and delete

Copy and delete is chosen for a subscription by you, or by the client where "Clients may change" includes it (the client must tick that removed mail is then kept only in the archive). Before anything is removed:

- every change that makes removal take more starts a 24-hour grace period. The subscription page and the client's overview say how many messages will be removed and when. **Cancel (set the mode back to copy)** on the subscription page stops it by setting the mode to copy for the whole subscription as your override (and locking it when the client had chosen copy and delete);
- each run removes at most 5,000 messages or 10% of a mailbox's messages, whichever is more, and a scheduled run removes from one archive at most once in 20 hours;
- **Show what would be removed now** on the subscription page (`relical archive --domain example.test --dry-run`) lists per mailbox what removal would take now, without removing anything.

If a client switched to copy and delete by mistake: set the mode back to copy first (the client can, or you with the override), then restore the removed mail from the archive into the mailbox (see Restores). The client guide gives the client the same steps.

## Daily checks

The top of the settings page shows the last successful backup and failures. When email archiving needs attention, a red box **Email archiving needs attention** lists the critical entries: open alarms, lost mail, a domain that two archives claim, or an archive owner file that cannot be read. The status table's Archive column shows each subscription's archived domains by state, with errors and warnings, and the key escrow's last run.

You get a mail from `relical-notify` when an archive run or the escrow upload fails, at most once in six hours for the same failures, and at once for a new critical entry. The report also warns about an archive behind for more than 3 days, removal skipped for 3 days, held archives, purges that are due, no verified escrow upload for 48 hours, and a mailbox that failed on three runs in a row (`relical report`).

## When an alarm is raised

An alarm stops removal from that archive until you acknowledge it; copying goes on. The subscription page shows each alarm with its kind and detail (`relical archive-status --domain example.test`).

- **Snapshots disappeared** (a rollback): the Storage Box lost data of the archive, for example after it was restored from one of its own snapshots. The alarm names the removed messages whose copy went. Find out what happened on the Storage Box first. Acknowledge only once you know the archive is complete again or have accepted the loss.
- **Integrity**: a weekly check found damaged data. Click **Repair (dry run first)** (`relical archive-repair --archive A --dry-run`): it lists the archived messages in the damaged data, those still in a mailbox (the next run archives them again) and those that are only in the archive. Then **Repair** (`--actor <your login>`), which repairs what can be repaired and records the messages that could not be saved as lost. Acknowledge afterwards.
- **Replaced repository**, **unknown writer**, **ineffective expunge**, **reused UID**: something other than this server's Relical touched the archive, or the mail server did not do what it was asked. Investigate before acknowledging.

**Acknowledge** asks for a reason, which is kept in the audit with your login (`relical archive-ack --archive A --alarm ID --actor <login>`).

If an archive's index on the server is lost or damaged, **Rebuild index (dry run first)**, then **Rebuild index** (`relical archive-rebuild --domain example.test`), rebuilds it from the Storage Box. The old index is kept beside the new one.

## Clean-up

**Clean-up** on the subscription page removes a domain's mail received before a date, or older than a number of days, from every mailbox or one, whatever the mode. It starts with a dry run that shows what would be removed and what must be archived first. The run then needs the domain name typed and does exactly what that dry run showed, within 24 hours; mail that arrived or changed since is left alone (`relical archive-cleanup --domain example.test --before <unix seconds> --dry-run`, then `--plan P --confirm example.test`).

## Restores

Clients restore their archived mail themselves (see the client guide). As administrator, **Restore archived mail** on the subscription page offers the same restore for any mailbox of the subscription, and you may restore even when the target would go over its quota. Restored mail lands in a new "Restored archive ..." folder; the existing folders are not touched, and the restored folders are never removed from.

Nobody can restore from a frozen archive, administrators included. Lift the freeze first if a restore is needed.

## When archiving ends: held archives

When archiving is no longer on for a domain (the plan item removed, switched off, ended by a billing system), its archive becomes **held** once two inventories at least an hour apart no longer list it as archived, and nothing more is copied. If archiving is switched on again for the same domain before the archive is purged, the same archive carries on.

**Held email archives** on the settings page lists held archives with their last domain, subscription, account, size, held since and purge due (`relical archive-list --held`). For each you can:

- **Restore into a mailbox**: bring its mail back into any live mailbox; a mailbox of another customer needs the login of the archive's previous account typed (the account the list shows).
- **Adopt into a domain**: give the archive to a live domain, for example a domain that was deleted and created again under the same name (`relical archive-adopt`).
- **Purge (dry run first)**, then **Purge**: delete the archive at the Storage Box for good, once its hold period is over. The dry run lists every guard; the purge needs the old domain name typed. A domain that is still live and only lost its plan item must be switched **Off** on its subscription page before its archive can be purged.

A domain moved by Plesk to another subscription of the same customer keeps its archive and its switches. Moved to another customer, its archive is held ("its domain changed owner") until you adopt it into the domain under its new owner.

## Billing systems

A billing system such as Relical for WHMCS calls Plesk's XML API as an administrator to read usage and to enable, freeze, unfreeze and end archiving per domain. Create a secret key bound to its address with `plesk bin secret_key --create -ip-address <its address>`. Every call is recorded in `/var/lib/relical/panel/audit.jsonl`, and changes in Plesk's Action Log. Your own switch On or Off on the subscription page decides over the billing system's calls. Nothing the billing system can call removes mail or deletes an archive.

## If the server is lost

The archives and backups are on the Storage Box; their keys are in the escrow bundles beside them (`<path>/_escrow/<server name>/`). To recover on a new server, decrypt the newest bundle on your own computer with your secret identity (`relical escrow-decrypt`), copy its `keys/` to `/etc/relical/keys` on the new server before installing Relical for Plesk, install it, save the same Storage Box settings, and rebuild each archive's index (`relical archive-rebuild --archive <id>`). The repository's README, section Key escrow, gives every step.
