# Email archiving: a guide for clients

This guide is for the owner of a hosting subscription whose provider offers email archiving with Relical for Plesk. It explains what the archive keeps, what the two ways of archiving do, and how to get archived mail back. Your provider decides which of the settings below you can change yourself; the pages say "Set by your provider" next to the others.

## Where to find it

Log in to Plesk and open Websites & Domains. A domain whose email is archived shows a button **Email archive** on its card. It opens the overview of your archived domains:

- how many messages are archived, how much space they take, the oldest and newest message and when the archive last ran;
- each mailbox, including mailboxes that have since been deleted ("Still in the panel": no).

From there, **Restore archived mail** brings archived messages back, and **Settings** (when your provider allows you to change anything) holds your choices.

If a domain shows "The email archive is not available at the moment.", the archive is paused. Nothing is lost; ask your provider when it will be available again.

## What is archived

Every message in every folder of every mailbox of an archived domain is copied into the archive, including Sent, Drafts and folders you made yourself. The archive keeps a message even after you delete it from your mailbox, or after the mailbox itself is deleted.

The archive copies your mailboxes regularly: every 24, 12 or 6 hours, as set on the Settings page. A message that arrives and is deleted again before the next copy is not archived.

Each message is checked after it is copied, so a message only counts as archived once the archive is known to hold it intact.

## Copy, or copy and delete

There are two ways of archiving. The Settings page shows which one is in force under "Mail in the mailboxes".

**Keep a copy and leave the mail in the mailboxes** (copy). The archive keeps a copy of everything, and your mailboxes stay exactly as they are. This is the usual setting.

**Keep a copy and remove mail older than the age below from the mailboxes** (copy and delete). The archive keeps a copy of everything, and mail older than the age you choose (for example 365 days, counted from the day it was received) is removed from your mailboxes once it is safely in the archive. This frees space in the mailboxes. The removed mail is then kept only in the archive; you can restore it at any time.

What copy and delete never removes:

- **Flagged messages.** Messages you have flagged (starred) in your mail program stay in your mailbox. The Settings page says "Flagged messages are never removed from the mailboxes." Your provider can change this; the page then says "Flagged messages are removed like the others."
- **Restored mail.** Folders made by a restore from the archive are never emptied again.
- **Mail younger than the age you chose.**

To choose copy and delete, you tick "I understand that mail removed from the mailboxes is then kept only in the archive." The youngest age you can choose is set by your provider.

Nothing is removed straight away. After you switch to copy and delete, choose a younger age, or your provider changes a setting that would remove more, the overview shows a notice such as "On 7 November 2026 after 03:05, 812 messages older than 365 days will be removed from your mailboxes. They stay in your archive." Until that time you can change your mind and nothing is removed.

Before you switch, **Show what would be removed now** on the Settings page lists, for each mailbox, how many messages would be removed and how many flagged messages would stay. It removes nothing.

## Restoring archived mail

1. Open **Email archive**, then **Restore archived mail**.
2. Next to the mailbox whose mail you want back, click **Restore from this mailbox**. Deleted mailboxes are listed too.
3. Under "What to restore", choose:
   - **Everything archived**: every message the archive holds for that mailbox;
   - **One folder**: the folder you pick, under every name it has had;
   - **The mailbox as it was on**: the mailbox as the archive saw it at one moment.
4. Optionally, limit the restore to mail received from one date ("Only mail received from") and before another ("Only mail received before"), as YYYY-MM-DD.
5. Under "Restore into", choose the mailbox the messages should go to. It can be the same mailbox or another mailbox of your subscription.
6. Click **Restore**. A status page shows when it has finished.

The messages arrive in a new folder of the chosen mailbox whose name starts with "Restored archive", with the original folders inside it. Nothing that is already in the mailbox is changed. Move what you need to where you want it, then delete the restored folder when you no longer need it.

A restore is refused before anything happens when the mailbox would go over its size limit; make room or choose another mailbox. You can start three restores from the archive in 24 hours for each subscription. If a restore could not bring back every message, its status page says how many and from which folders; the rest has arrived.

## If you switched to copy and delete by mistake

Mail that copy and delete removed is still in your archive. Do these two steps in this order:

1. **Set the mode back to copy first.** Open **Email archive**, then **Settings**. Under "Mail in the mailboxes", choose "Keep a copy and leave the mail in the mailboxes" and click **Save**. The change takes effect at the next archive run, within the hour, and from then on nothing more is removed. If the Settings page says "Set by your provider" next to the mode, ask your provider to set it back to copy.
2. **Then restore the removed mail.** Follow "Restoring archived mail" above, choosing **Everything archived** (or **One folder**, or a date range) for each mailbox that lost mail, and the same mailbox under "Restore into". The mail arrives in a new "Restored archive" folder of that mailbox, where it is never removed again.

Doing it the other way round brings the mail back, but old mail that is still in your other folders would go on being removed until the mode is set back.

If the overview still shows a notice that messages "will be removed" on a date that has not come yet, step 1 alone is enough: nothing has been removed.

## Other settings

Depending on what your provider allows, the Settings page also has:

- **How often mail is archived**: every 24, 12 or 6 hours, from the choices your provider offers.
- **Backup copies to keep**: how many of the newest backup copies of your website and databases are kept. Leave it empty for your provider's choice.
- **Switch archiving off for** a domain: stops archiving that domain. Your provider decides whether this is offered; you cannot switch archiving on for a further domain yourself.

A choice outside what your provider allows is not used; the page then says which value is in force and why.

## Questions

Your hosting provider sets up the archive, decides which settings you can change, and can help with anything this guide does not cover.
