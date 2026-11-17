<?php

declare(strict_types=1);

namespace Noiz\Relical;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use Throwable;

/**
 * What the Jobs tab, Add job and the page of one job show (CONTENT s-jobs,
 * s-job-add, "The page of one job"), built from the job records
 * (jobs.php), the destination records (destinations.php), the core's
 * report (its `jobs`, contract 0.4.0 "Reading a job" and "The report: on
 * or off and the next run") and the run locks (running.php), and what
 * their forms send to jobs.php. Pure, so the views can be rendered in
 * tests with exactly what JobsController hands them, and every payload
 * the forms make can be checked with a recording jobs.php.
 *
 * This version builds any number of jobs (SCREENS-3 sections 6 and 7):
 * Name, Back up (the whole subscription, or only the ticked parts),
 * Subscriptions (every choice, with Except; SCREENS-4 section 3),
 * Destination, Runs and Keep are fields; the backup type (Incremental) is
 * plain text. A part this version does not build is shown greyed and says
 * so (NotAvailable), never left off, and a post that names a value a
 * greyed control would give refuses the whole save. On a saved job's page
 * the name, Runs and Leave out log files can change
 * (BackupJobRules::changeable()); Back up, Subscriptions, Keep and
 * Destination are text. A job can be turned off and on, Duplicate opens
 * Add a job filled from it, and Save and run now stores the job and
 * starts it at once.
 */
final class BackupJobsView
{
    /** The form's element names. */
    public const ELEMENTS = [
        'name' => 'job_name',
        'back_up' => 'job_back_up',
        'sources' => 'job_sources',
        'covers' => 'job_covers',
        'leave_out_logs' => 'job_leave_out_logs',
        'destination' => 'job_destination',
        'run_now' => 'job_run_now',
        'runs_every' => 'job_runs_every',
        'runs_hours' => 'job_runs_hours',
        'runs_minute' => 'job_runs_minute',
        'runs_weekday' => 'job_runs_weekday',
        'runs_month_day' => 'job_runs_month_day',
        'runs_at_hour' => 'job_runs_at_hour',
        'runs_at_minute' => 'job_runs_at_minute',
        'keep_mode' => 'job_keep_mode',
        // The chips of the three pickers and of Except, each the GUIDs
        // joined by "," (hidden elements the page's script writes;
        // SCREENS-4 3c). Empty without the script.
        'covers_plans' => 'job_covers_plans',
        'covers_clients' => 'job_covers_clients',
        'covers_subscriptions' => 'job_covers_subscriptions',
        'except' => 'job_except',
    ];
    /** The six Keep sentences' boxes, in the order of SCREENS-3 6g. */
    public const KEEP_ELEMENTS = [
        'hourly' => 'job_keep_hourly',
        'daily' => 'job_keep_daily',
        'weekly' => 'job_keep_weekly',
        'monthly' => 'job_keep_monthly',
        'yearly' => 'job_keep_yearly',
        'last' => 'job_keep_last',
    ];
    /**
     * The Keep rows that may be hidden (the hours and newest rows) and the
     * years row: a box of these that the post leaves out reads 0 (6g); a
     * posted empty box is still refused.
     */
    public const KEEP_UNPOSTED_ZERO = ['hourly', 'yearly', 'last'];
    /**
     * The Run this job row's fields, left to right (SCREENS-3 6e): the
     * select, then the fields each choice needs: every [N] hours at minute
     * [00]; on [Sunday]; on day [1]; at [01] : [00].
     */
    public const RUNS_ELEMENTS = ['job_runs_every', 'job_runs_hours', 'job_runs_minute', 'job_runs_weekday', 'job_runs_month_day', 'job_runs_at_hour', 'job_runs_at_minute'];
    /**
     * The phrases of the row (SCREENS-4 V9), each kept on one line: the
     * select; "every [6] hours at minute [00]"; "on [Sunday]"; "on day
     * [1]"; "at [01] : [00]". The row breaks only between them.
     */
    public const RUNS_GROUPS = [
        ['job_runs_every'],
        ['job_runs_hours', 'job_runs_minute'],
        ['job_runs_weekday'],
        ['job_runs_month_day'],
        ['job_runs_at_hour', 'job_runs_at_minute'],
    ];
    /** Which of the row's fields each choice of the select shows. */
    public const RUNS_SHOWS = [
        'daily' => ['job_runs_at_hour', 'job_runs_at_minute'],
        'hours' => ['job_runs_hours', 'job_runs_minute'],
        'weekly' => ['job_runs_weekday', 'job_runs_at_hour', 'job_runs_at_minute'],
        'monthly' => ['job_runs_month_day', 'job_runs_at_hour', 'job_runs_at_minute'],
        self::RUNS_NONE => [],
    ];
    public const REV_ELEMENT = 'job_rev';
    /** Run now's, Turn off's and Turn on's field: the job they act on. */
    public const RUN_ELEMENT = 'job_id';

    /** The list's columns (SCREENS-3 8c). */
    public const COLUMNS = ['Name', 'Backs up', 'Subscriptions', 'Destination', 'Runs', 'Keeps', 'Last run', 'Next run'];

    // CONTENT's words.
    public const ADD_JOB = 'Add a job';
    public const RUN_NOW = 'Run now';
    public const TURN_OFF = 'Turn off';
    public const TURN_ON = 'Turn on';
    public const DUPLICATE = 'Duplicate';
    /** Seconds between reloads of a job's page, and of the Jobs list, while a job's own run holds its lock. */
    public const REFRESH_SECONDS = 5;
    /** The empty Jobs list (SCREENS-3 8b). */
    public const EMPTY = 'No jobs yet. A job says what is backed up, which subscriptions, when, and how long backups are kept.';
    /** After EMPTY on a server with no destination; EMPTY_LINK in it is a link to Add a destination. */
    public const EMPTY_NO_DESTINATION = 'Add a destination first.';
    public const EMPTY_LINK = 'Add a destination';
    /** The id of Add a job on the Jobs list's toolbar (SCREENS-3 8a). */
    public const ADD_JOB_ID = 'relical-add-job';
    /** The grey words after a disabled Add a job on a server with no destination (8a). */
    public const ADD_FIRST = 'Add a destination first';
    /** Run all jobs now's hidden field `return` on the Jobs list (RunAllJobs::RETURN_JOBS). */
    public const RUN_ALL_RETURN = RunAllJobs::RETURN_JOBS;
    /** The Next run cell of a job with no next run to show (8c). */
    public const NO_NEXT_RUN = self::NO_VALUE;

    /** The one mark for "none" in every fact and cell of ours (SCREENS-4 X2): U+2013. */
    public const NO_VALUE = '–';

    /** The Status fact of a job with no result to show (SCREENS-4 X1): its list is known and holds no subscription; else. */
    public const STATUS_NO_SUBSCRIPTION = 'Nothing to back up: no subscription is in this job now.';
    public const STATUS_NOT_YET = 'Nothing backed up yet.';

    /** The Jobs list's Last run cell for the same two cases, grey. */
    public const LAST_RUN_NO_SUBSCRIPTION = 'No subscription';
    public const LAST_RUN_NOT_YET = 'Not backed up yet';
    /** The grey line above Add a job's rows (SCREENS-3 6a row 0). */
    public const LEAD = 'The usual settings are already chosen. Check the destination, then save.';
    /** The name a blank Add a job opens with; a taken name gets the lowest free number from 2 (6b). */
    public const DEFAULT_NAME = 'Daily backup';

    // ----- Back up (SCREENS-3 6c) -----
    public const BACK_UP = 'Back up';
    /** The two radios of Back up: the whole subscription, or only the ticked parts. */
    public const BACK_UP_MODES = ['whole' => 'The whole subscription', 'parts' => 'Only these parts:'];
    /** The helper line under "The whole subscription" (rule 22; SCREENS-4 4). */
    public const WHOLE_HELP = [
        'Website files, databases, mail and Plesk configuration of each subscription.',
    ];
    /** The four parts, in the order of the ticks. */
    public const SOURCE_LABELS = ['panel-config' => 'Plesk configuration', 'mail' => 'Mail', 'files' => 'Website files', 'db' => 'Databases'];
    /** The parts a blank Add a job opens with ticked: all four, in tick order (SCREENS-4 4). */
    public const DEFAULT_SOURCES = ['panel-config', 'mail', 'files', 'db'];
    public const PARTS_HELP = 'Plesk configuration is the subscription\'s settings in Plesk: hosting, PHP, mail accounts, DNS, SSL/TLS certificates and database users.';
    public const DATABASES_HELP = 'MySQL and MariaDB databases on this server; PostgreSQL and remote databases are skipped and listed on Overview.';
    /** A Back up no screen offers: the whole save is refused, never made smaller. */
    public const BACK_UP_BAD = 'Back up must be the whole subscription or only these parts.';

    // ----- Subscriptions (SCREENS-3 6d) -----
    public const SUBSCRIPTIONS = 'Subscriptions';
    public const COVERS = 'The whole server';
    /** The Subscriptions radios, every one live (SCREENS-4 3a). */
    public const COVERS_MODES = [
        'server' => 'The whole server',
        'switched_on' => 'Subscriptions that have Relical switched on',
        'plans' => 'Subscriptions on these service plans',
        'clients' => 'Subscriptions of these customers or resellers',
        'subscriptions' => 'Only these subscriptions',
    ];
    /** The choice a blank Add a job opens on, and the one a post without job_covers reads as. */
    public const COVERS_DEFAULT = 'server';
    /** The helper under a Subscriptions radio, where it has one. */
    public const COVERS_HELP = [
        'server' => 'Every subscription. New ones are included as they are created.',
        'switched_on' => 'Switched on by their service plan or an add-on plan, for example from your billing system.',
    ];
    /** The button that opens a choice's picker (SCREENS-4 3a, 3c; markup of ours, never posted). */
    public const COVERS_CHOOSE = [
        'plans' => 'Choose service plans',
        'clients' => 'Choose',
        'subscriptions' => 'Choose subscriptions',
    ];
    /** The placeholder of each picker's search box (3c). */
    public const PICKER_SEARCH = [
        'plans' => 'Search service plans',
        'clients' => 'Search customers and resellers',
        'subscriptions' => 'Search subscriptions',
        'except' => 'Search subscriptions',
    ];
    // The count and Show them of each choice (3b).
    public const COUNTING = 'Counting…';
    public const COUNT_SEPARATOR = ' · ';
    public const COUNT_ONE = '1 subscription';
    public const COUNT_MANY = '%d subscriptions';
    public const SHOW_THEM = 'Show them';
    public const HIDE_THEM = 'Hide them';
    /** The helper's second sentence when a count cannot be had: the reason, then COUNT_FAILED_WHAT of the choice. */
    public const COUNT_FAILED = 'The number of subscriptions could not be worked out now: %s. The job still takes %s.';
    public const COUNT_FAILED_WHAT = [
        'server' => 'every subscription',
        'switched_on' => 'every subscription that has Relical switched on',
        'plans' => 'the subscriptions on these service plans',
        'clients' => 'the subscriptions of these customers or resellers',
        'subscriptions' => 'the subscriptions chosen',
    ];
    /** The reason when Plesk could not list the subscriptions as the page was drawn (the built count). */
    public const COUNT_NOT_LISTED = 'Plesk did not list the subscriptions';
    // The list under Show them (3b).
    public const LIST_COLUMNS = ['Subscription', 'Customer or reseller', 'Service plan'];
    public const LIST_LOCKED = 'Locked';
    public const LIST_LOCKED_LINE = 'Set on the subscription itself: changes to its service plan and add-on plans reach it only after it is unlocked and synced in Plesk.';
    public const LIST_MORE_ONE = '1 more is not shown.';
    public const LIST_MORE = '%d more are not shown.';
    public const ITEMS_TOTAL_ONE = '1 item total';
    public const ITEMS_TOTAL = '%d items total';
    public const LIST_FAILED = 'The list could not be worked out now: %s.';
    // The pickers (3c).
    public const MATCH_LIMIT = 50;
    public const MATCH_MORE_ONE = '1 more match. Type more to narrow the list.';
    public const MATCH_MORE = '%d more match. Type more to narrow the list.';
    public const MATCH_NONE = 'Nothing matches %s.';
    public const CHIP_REMOVE = 'Remove %s';
    public const CHIP_NOT_IN_CHOICE = ' (not in the choice above)';
    public const CHIP_GONE = 'No longer in Plesk';
    /** The mark of a chip's button; its name for screen readers is CHIP_REMOVE. */
    public const CHIP_CROSS = '×';
    /** How long the page waits for jobs/coverage before it gives NEXT_RUNS_UNREACHABLE as the reason, in milliseconds. */
    public const COVERAGE_WAIT_MS = 25000;
    /**
     * How long the page waits after a chip or a choice changes before it
     * asks jobs/coverage, in milliseconds: a burst of clicks sends one
     * count, each request of which reads every webspace as root.
     */
    public const COVERAGE_SETTLE_MS = 300;
    public const EXCEPT = 'Except';
    public const EXCEPT_BUTTON = 'Choose subscriptions';
    public const EXCEPT_HELP = 'Left out of this job although the choice above includes them.';
    // Except (3d).
    public const EXCEPT_LEFT_OUT_ONE = '1 left out';
    public const EXCEPT_LEFT_OUT = '%d left out';
    public const EXCEPT_NOT_USED = 'Except is not used with Only these subscriptions.';
    // "How to switch Relical on" (3e), drawn by jobs/_switch-help.phtml.
    public const SWITCH_HOW = 'How to switch Relical on';
    public const SWITCH_HELP = [
        'Relical is switched on for a subscription by the permission "Backup with Relical" on its service plan or on one of its add-on plans. It is off on every plan until you tick it.',
        '1. In Plesk, open Service Plans and press "Add an Add-on". Name the add-on plan, for example "Backup". On its Permissions tab tick "Backup with Relical", at the foot of the list, and press OK.',
        '2. Add that add-on plan to a subscription: Subscriptions, tick the subscription, Change Plan, choose "add" beside the add-on plan, then OK. Your billing system can add and remove it for you when a customer buys or cancels backups.',
        '3. Or open a service plan in Service Plans, tick "Backup with Relical" on its Permissions tab and press Update & Sync: every subscription on that plan is then switched on.',
        '4. Come back here: the count follows. A subscription whose permissions were changed by hand is locked and keeps its own value until you press "Unlock & sync" in the Account box at the side of its page in Plesk.',
    ];
    /** A Subscriptions choice no screen offers: the whole save is refused (SCREENS-4 3f). */
    public const COVERS_BAD = 'Subscriptions must be one of the choices on the form.';
    // The check at Save (SCREENS-4 3f), each under the radios (job_covers).
    public const EXCEPT_LEAVES_NONE = 'Except leaves no subscription in this job. Take at least one subscription out of Except.';
    /** A chip Plesk no longer has, by the list of coverage.php's `unknown` it stands in. */
    public const GONE = [
        'plans' => 'A service plan you chose is no longer in Plesk. Remove it, then save again.',
        'clients' => 'A customer or reseller you chose is no longer in Plesk. Remove it, then save again.',
        'subscriptions' => 'A subscription you chose is no longer in Plesk. Remove it, then save again.',
        'except' => 'A subscription in Except is no longer in Plesk. Remove it, then save again.',
    ];
    /** J15 (SCREENS-4 section 9), after plain Save of a switched-on job while none has Relical switched on. */
    public const NONE_SWITCHED_ON = 'Job %s saved. No subscription has Relical switched on yet, so it backs up nothing until one has.';
    /** A post whose ticks are not a list (no screen sends one). */
    public const SOURCES_BAD = 'Sources must be a list';

    // ----- Backup type, Destination, More options -----
    /** The Backup type row: read only (decision 045; MODEL 3.2; SCREENS-3 6f). */
    public const BACKUP_TYPE = 'Incremental';
    public const BACKUP_TYPE_HELP = 'Each run stores only what changed; every backup restores on its own.';
    public const CHOOSE_DESTINATION = 'Choose a destination';
    public const NO_DESTINATION_YET = 'You have no destination yet.';
    public const MORE_OPTIONS = 'More options: leave out log files and folders, warnings, what customers may restore';
    /** The Leave out row of More options: the live tick, then the parts that are not built (6i). */
    public const LEAVE_OUT = 'Leave out';
    public const LEAVE_OUT_LOGS = 'Log files';
    public const LEAVE_OUT_FILES = 'Files and folders';
    public const LEAVE_OUT_FILES_HELP = 'One pattern per line, from the subscription\'s home folder. * matches inside a folder, ** across folders. Example: httpdocs/cache/**';
    public const WARN = 'Warn me';
    public const WARN_BEFORE = 'when the newest good backup is older than';
    public const WARN_AFTER = 'hours';
    public const WARN_HOURS = '48';
    public const WARN_HELP = 'Twice the time between runs, until you type a number.';
    public const NOTIFY = 'Mail warnings to';
    public const NOTIFY_HELP = 'Empty: the address on Settings is used.';
    public const CUSTOMERS = 'Customers';
    public const CUSTOMERS_TICK = 'Customers may restore from this job\'s backups';
    public const CUSTOMERS_HELP = 'Each customer sees only their own subscriptions\' backups.';
    /** The primary button of Add a job (6j) and the Delete of a saved job (7a). */
    public const SAVE_RUN = 'Save and run now';
    public const DELETE = 'Delete';
    /** The grey line under Name on a saved job's page (SCREENS-3 7b). */
    public const FIXED_LINE = 'Back up, Subscriptions, Keep and Destination cannot be changed yet: a change there would leave earlier backups outside this job\'s Keep, and the list that keeps them safe is not built yet. To change them, use Duplicate, change the new job, then turn this one off. This job\'s backups stay restorable.';
    /** The line under Name of a job that may have an Except: every choice but "Only these subscriptions" (SCREENS-4 5c). */
    public const FIXED_LINE_EXCEPT = 'Back up, Subscriptions, Except, Keep and Destination cannot be changed yet: a change there would leave earlier backups outside this job\'s Keep, and the list that keeps them safe is not built yet. To change them, use Duplicate, change the new job, then turn this one off. This job\'s backups stay restorable.';

    // ----- a saved job's Subscriptions and Except (SCREENS-4 5a) -----
    /** The value of a choice that lists items: its radio's words, ": ", then the items' words. */
    public const SAVED_ITEMS = '%s: %s';
    /** Items Plesk no longer has, named last (5a): one, several. */
    public const GONE_ITEMS = [
        'plans' => ['1 service plan no longer in Plesk', '%d service plans no longer in Plesk'],
        'clients' => ['1 customer or reseller no longer in Plesk', '%d customers or resellers no longer in Plesk'],
        'subscriptions' => ['1 subscription no longer in Plesk', '%d subscriptions no longer in Plesk'],
    ];
    /**
     * Items Plesk was not asked about, or did not answer about, while the
     * page was drawn (CoverageWords `unread`), named after the gone ones:
     * never said to be gone (sheet silent; 3b's "could not be ... now").
     */
    public const UNREAD_ITEMS = [
        'plans' => ['1 service plan that could not be read from Plesk now', '%d service plans that could not be read from Plesk now'],
        'clients' => ['1 customer or reseller that could not be read from Plesk now', '%d customers or resellers that could not be read from Plesk now'],
        'subscriptions' => ['1 subscription that could not be read from Plesk now', '%d subscriptions that could not be read from Plesk now'],
    ];
    /** A saved job's Except with no subscription. */
    public const EXCEPT_NONE = 'None';

    // ----- the Jobs list's Subscriptions cell (SCREENS-4 6a) -----
    public const CELL_SERVER = 'The whole server';
    public const CELL_SWITCHED_ON = 'Relical switched on';
    public const CELL_PLAN = 'Service plan %s';
    public const CELL_PLANS = '%d service plans';
    public const CELL_CUSTOMER = 'Customer %s';
    public const CELL_RESELLER = 'Reseller %s';
    public const CELL_RESELLERS_CUSTOMER = 'Customer %s of reseller %s';
    public const CELL_CLIENTS = '%d customers or resellers';
    public const CELL_SUBSCRIPTIONS = '%d subscriptions';
    /** The cell's grey second line with an Except: one, several. */
    public const CELL_EXCEPT_ONE = 'Except %s';
    public const CELL_EXCEPT = 'Except %d subscriptions';

    // ----- the subscriptions in this job, and those no longer in it (SCREENS-4 5b) -----
    public const MEMBERS_HEADING = 'Subscriptions in this job';
    public const MEMBERS_NONE = 'No subscription is in this job now.';
    public const MEMBERS_NONE_SWITCHED_ON = ' Subscriptions join it when Relical is switched on for them.';
    public const MEMBERS_COLUMNS = ['Subscription', 'Last backup by this job', ''];
    public const MEMBERS_RESTORE = 'Restore';
    /** After the count of a saved job's Subscriptions while members are missing at a check (SCREENS-4 X8). */
    public const COUNT_MISSING = ' · %d missing at the last check';
    public const MEMBERS_MISSED = 'Missing at the check of %s. It leaves this job if it is still missing at a check an hour or more later.';
    /** At most this many rows in each list of 5b, as under Show them (3b). */
    public const MEMBERS_ROWS = 100;
    public const LEAVERS_HEADING = 'No longer in this job';
    /** One row under "No longer in this job" (SCREENS-4 X9). */
    public const LEAVERS_LINE_ONE = 'This subscription was backed up by this job and is no longer in it. Its backups in this job are kept as they are: nothing thins or removes them, and they can still be restored.';
    public const LEAVERS_LINE = 'These subscriptions were backed up by this job and are no longer in it. Their backups in this job are kept as they are: nothing thins or removes them, and they can still be restored.';
    public const LEAVER_GONE = 'No longer in Plesk.';
    /** The Restore cell of a subscription Plesk no longer has: the restore pages open by subscription id. */
    public const NO_RESTORE = self::NO_VALUE;
    /** The reason when a job has no list yet and none could be worked out while the page was drawn. */
    public const MEMBERS_NOT_YET = 'the list of this job is worked out at its next check';

    // ----- Run this job (SCREENS-3 6e) -----
    public const RUNS_LABEL = 'Run this job';
    /** The choice of a job that runs only when Run now is pressed (its Runs are null). */
    public const RUNS_NONE = 'none';
    public const RUNS = 'Only when I press Run now';
    /** The select, in the drawing's order (BS 284); Daily is the default. */
    public const RUNS_OPTIONS = ['daily' => 'Daily', 'hours' => 'Hourly', 'weekly' => 'Weekly', 'monthly' => 'Monthly', self::RUNS_NONE => self::RUNS];
    /** The words before each field of the row; the select's own is for screen readers. */
    public const RUNS_LABELS = [
        'job_runs_every' => self::RUNS_LABEL,
        'job_runs_hours' => 'every',
        'job_runs_minute' => 'hours at minute',
        'job_runs_weekday' => 'on',
        'job_runs_month_day' => 'on day',
        'job_runs_at_hour' => 'at',
        'job_runs_at_minute' => ':',
    ];
    public const WEEKDAY_LABELS = [
        'sunday' => 'Sunday', 'monday' => 'Monday', 'tuesday' => 'Tuesday', 'wednesday' => 'Wednesday',
        'thursday' => 'Thursday', 'friday' => 'Friday', 'saturday' => 'Saturday',
    ];
    public const MONTH_LAST_DAY = 'the last day';
    /** The minutes the minute selects offer; a saved or posted other minute is added. */
    public const QUARTER_MINUTES = [0, 15, 30, 45];
    /** A blank Hourly: every 6 hours (BS 286). */
    public const DEFAULT_HOURS = 6;
    public const DEFAULT_WEEKDAY = 'sunday';
    /** A minute or a time Runs cannot take (a post no page makes). */
    public const RUNS_MINUTE_BAD = 'Use a minute from 0 to 59.';
    public const RUNS_AT_BAD = 'Use a time from 00:00 to 23:59, as HH:MM.';
    /** The lines under the row. */
    public const RUNS_ZONE = 'Time zone: %s, the server\'s.';
    public const NEXT_RUNS = 'Next runs: %s.';
    /** The Next runs line of a job that is off (SCREENS-4 C17); its fact Next run stays "–". */
    public const NEXT_RUNS_OFF = 'Next runs once it is turned on: %s.';
    public const NEXT_RUNS_WAITING = 'Next runs: working them out…';
    public const NEXT_RUNS_FAILED = 'Next runs could not be worked out: %s. The job still runs at the times chosen above.';
    public const NEVER_RUNS = 'This job never runs by itself.';
    /** The reason in NEXT_RUNS_FAILED when the page gets no answer at all. */
    public const NEXT_RUNS_UNREACHABLE = 'the page got no answer from the server';
    /** The reason when the page's post was refused (no valid forgery token). */
    public const NEXT_RUNS_REFUSED = 'the page has expired; open it again';
    /** How long the page waits for the core's next-runs. */
    public const NEXT_RUNS_TIMEOUT = 10.0;

    // ----- The live count of Add a job: jobs/coverage (SCREENS-4 3b, 3c; task S4-E4a) -----
    /** The posted field naming coverage.php's operation: count, list or choices. */
    public const COVERAGE_OP = 'op';
    /** The posted field naming the Subscriptions choice counted or listed (and Except's choice). */
    public const COVERAGE_KIND = 'kind';
    /** The posted field naming the picker whose items are asked. */
    public const COVERAGE_PICKER = 'picker';
    /**
     * The four hidden elements of Add a job jobs/coverage reads, each the
     * GUIDs of its chips joined by ",", and the coverage.php flag each
     * GUID is handed with.
     */
    public const COVERAGE_LISTS = [
        'job_covers_plans' => '--plan',
        'job_covers_clients' => '--client',
        'job_covers_subscriptions' => '--subscription',
        'job_except' => '--except',
    ];

    // ----- Keep (SCREENS-3 6g) -----
    /** The words before each Keep box. */
    public const KEEP_LABELS = [
        'hourly' => 'One backup an hour for the last',
        'daily' => 'One backup a day for the last',
        'weekly' => 'One backup a week for the last',
        'monthly' => 'One backup a month for the last',
        'yearly' => 'One backup a year for the last',
        'last' => 'Always keep the newest',
    ];
    /** The words after each Keep box. */
    public const KEEP_UNITS = [
        'hourly' => 'hours', 'daily' => 'days', 'weekly' => 'weeks', 'monthly' => 'months', 'yearly' => 'years',
        'last' => 'backups, whatever their age',
    ];
    /** The unit of a count of 1 (8c), for the saved Keep and the Keeps cell. */
    public const KEEP_UNIT_ONE = [
        'hourly' => 'hour', 'daily' => 'day', 'weekly' => 'week', 'monthly' => 'month', 'yearly' => 'year',
        'last' => 'backup, whatever their age',
    ];
    /** The hours count Hourly sets on a new job whose hours count is 0 (rule 17; MODEL 3.2). */
    public const HOURLY_KEEP = 24;
    public const KEEP_HELP = 'Days, weeks, months and years without a backup are not counted. A backup that any line keeps stays.';
    /** The Keep radios. */
    public const KEEP_MODES = ['table' => 'Keep these, and remove older backups:', 'everything' => 'Keep every backup'];
    /** The result line of Keep every backup (BS 156). */
    public const KEEP_EVERYTHING_LINE = 'Nothing is ever removed. Every backup stays, so anything deleted later can still be restored. Space used grows with every run.';
    /** The Keeps cell of a job that keeps every backup (SCREENS-3 8c). */
    public const KEEP_EVERYTHING_SHORT = 'Every backup';
    /** A post that chose neither Keep radio: refused, never saved as a Keep table. */
    public const KEEP_MODE_NONE = 'Choose one: Keep these, and remove older backups, or Keep every backup.';

    /** The result line under Keep (6g), filled with the core's numbers. */
    public const RESULT_MANY = 'After a year of %s this keeps %d backups; the oldest is %s. The newest backup always stays.';
    public const RESULT_ONE = 'After a year of %s this keeps 1 backup: the newest.';
    public const RESULT_DAY = ' Of each day only its last backup is kept.';
    public const RESULT_RUN_NOW = 'The newest backup always stays.';
    public const RESULT_BAD_BOX = 'Use a whole number from 0 to 999 in each line.';
    public const RESULT_FAILED = 'The number of backups kept could not be worked out now. The newest backup always stays.';

    public const STATUS_ON = 'On';
    public const STATUS_OFF = 'Off';
    public const LOG = 'Log';

    /** A pill's word and its colour class (CONTENT section 0, C3). */
    private const PILLS = [
        'OK' => 'ok', 'On' => 'ok',
        'Warning' => 'warn',
        'Failed' => 'fail',
        'Running' => 'info',
        'Locked' => 'info',
    ];

    // ----- the list -----

    /**
     * The Jobs list's rows, by name.
     *
     * @param list<array<string, mixed>>   $records      jobs.php list
     * @param array<string, string>        $destinations destination id => name
     * @param array{available: bool, message: string, jobs: array<string, array<string, mixed>>} $results results()
     * @param array{known: bool, running: bool, jobs: list<string>, message: string} $locks locks()
     * @param callable(string): string     $url          the page of a job id
     * @param ?array{error: string, jobs: array<string, ?array<string, mixed>>} $members the subscriptions in each job (JobMembersView::fromAnswer() of jobs.php list); a job it does not know has no count
     * @param ?DateTimeImmutable           $now          the server's clock, for "today" and "this year" in Last run and Next run (now when null)
     * @param array<string, mixed>         $words        the words of the items the jobs name (CoverageWords::read())
     * @return list<array{name: string, url: string, backs_up: array{text: string, line: string}, covers: array{head: string, lead: string, tail: string, except: string}, destination: string, runs: string, keep: string, last_run: array{word: string, class: string, time: string, reason: string, none: string}, next_run: array{word: string, class: string, text: string}, running: bool}> `running`: the job's own run holds its lock
     */
    public static function rows(array $records, array $destinations, array $results, array $locks, callable $url, DateTimeZone $zone, ?array $members = null, ?DateTimeImmutable $now = null, array $words = []): array
    {
        $now ??= new DateTimeImmutable('now');
        usort($records, static fn (array $a, array $b): int => strnatcasecmp((string) $a['name'], (string) $b['name']) ?: strcmp((string) $a['id'], (string) $b['id']));
        $rows = [];
        foreach ($records as $record) {
            $id = (string) $record['id'];
            $rows[] = [
                'name' => (string) $record['name'],
                'url' => $url($id),
                'backs_up' => self::backsUpCell($record),
                'covers' => self::coversCell($record, $members['jobs'][$id] ?? null, $words),
                'destination' => self::destinationName($record, $destinations),
                'runs' => self::runsText($record['runs'] ?? null),
                'keep' => self::keepColumn($record['keep']),
                'last_run' => self::lastRun($id, $results, $locks, $zone, $now, $members['jobs'][$id] ?? null),
                'next_run' => self::nextRunCell($record, $results, $now),
                'running' => self::busy($id, $locks) !== null,
            ];
        }

        return $rows;
    }

    /**
     * How often the Jobs list reloads itself (SCREENS-3 section 8):
     * REFRESH_SECONDS while any listed job's own run holds its lock, as a
     * saved job's page does, else 0 (no reload). The rows say which, from
     * the one read of the locks the list makes.
     *
     * @param list<array{running: bool}> $rows rows()
     */
    public static function listRefreshSeconds(array $rows): int
    {
        foreach ($rows as $row) {
            if (($row['running'] ?? false) === true) {
                return self::REFRESH_SECONDS;
            }
        }

        return 0;
    }

    /**
     * The Backs up cell (SCREENS-3 8c, SCREENS-4 6a): "The whole
     * subscription" for a whole-subscription job, with no grey line; else
     * its parts (partsText()).
     *
     * @param array<string, mixed> $record
     * @return array{text: string, line: string}
     */
    public static function backsUpCell(array $record): array
    {
        if (($record['whole_subscription'] ?? false) === true) {
            return [
                'text' => self::BACK_UP_MODES['whole'],
                'line' => '',
            ];
        }

        return ['text' => self::partsText((array) ($record['sources'] ?? [])), 'line' => ''];
    }

    /**
     * Parts in 6c's order as the list writes them (8c): one "Mail only";
     * two "Website files and databases"; three "Mail, website files and
     * databases". The first with a capital, the others small, "Plesk
     * configuration" always with a capital P. "" for none.
     *
     * @param list<mixed> $sources
     */
    public static function partsText(array $sources): string
    {
        $names = [];
        foreach (self::SOURCE_LABELS as $source => $label) {
            if (in_array($source, $sources, true)) {
                $names[] = $names === [] || $source === 'panel-config' ? $label : strtolower($label);
            }
        }
        $last = array_pop($names);
        if ($last === null) {
            return '';
        }
        if ($names === []) {
            return $last . ' only';
        }

        return implode(', ', $names) . ' and ' . $last;
    }

    /** "Website files, Databases": the ticked data sources in the form's order and names (the saved job's page, 7b). */
    public static function backsUp(array $record): string
    {
        $names = [];
        foreach (self::SOURCE_LABELS as $source => $label) {
            if (in_array($source, (array) ($record['sources'] ?? []), true)) {
                $names[] = $label;
            }
        }

        return implode(', ', $names);
    }

    /**
     * The Runs cell, one line (SCREENS-3 8c): "Daily at 01:00", "Hourly,
     * every hour at minute 0", "Hourly, every 6 hours at minute 15",
     * "Weekly on Sunday at 03:00", "Monthly on day 1 at 01:00", "Monthly on
     * the last day at 01:00"; "Only when I press Run now" for a job without
     * Runs (null).
     *
     * @param ?array<string, mixed> $runs
     */
    public static function runsText(?array $runs): string
    {
        if ($runs === null) {
            return self::RUNS;
        }
        $at = (string) ($runs['at'] ?? '');

        return match ($runs['every'] ?? '') {
            'hours' => (int) $runs['hours'] === 1
                ? sprintf('Hourly, every hour at minute %d', (int) $runs['minute'])
                : sprintf('Hourly, every %d hours at minute %d', (int) $runs['hours'], (int) $runs['minute']),
            'weekly' => sprintf('Weekly on %s at %s', self::WEEKDAY_LABELS[(string) $runs['weekday']] ?? (string) $runs['weekday'], $at),
            'monthly' => $runs['month_day'] === BackupJobRules::RUNS_LAST_DAY
                ? sprintf('Monthly on the last day at %s', $at)
                : sprintf('Monthly on day %s at %s', (string) $runs['month_day'], $at),
            default => sprintf('Daily at %s', $at),
        };
    }

    /**
     * The Runs cell of the Jobs list in phrases (SCREENS-4 V6): the text
     * of runsText() cut before each " on " and " at ", so that the list
     * keeps a time with its word ("at 01:00", "at minute 0", "on Sunday")
     * and breaks only before "on" or "at". The first part is the lead
     * ("Daily", "Hourly, every 6 hours"); the page puts each later part in
     * a span that does not break.
     *
     * @return non-empty-list<string>
     */
    public static function runsParts(string $text): array
    {
        $parts = preg_split('/ (?=(?:on|at) )/', $text);

        return $parts === false || $parts === [] ? [$text] : $parts;
    }

    /**
     * The Keeps cell (SCREENS-3 8c): the rows above 0, in order, joined by
     * " · ": "14 days · 8 weeks · 12 months", "24 hours · 7 days",
     * "1 year", "newest 10". A Keep written before years reads them as 0.
     *
     * @param array<string, mixed> $keep
     */
    public static function keepShort(array $keep): string
    {
        $parts = [];
        foreach (BackupJobRules::KEEP_KEYS as $tier) {
            $count = (int) ($keep[$tier] ?? 0);
            if ($count <= 0) {
                continue;
            }
            $parts[] = $tier === 'last'
                ? sprintf('newest %d', $count)
                : sprintf('%d %s', $count, $count === 1 ? self::KEEP_UNIT_ONE[$tier] : self::KEEP_UNITS[$tier]);
        }

        return implode(' · ', $parts);
    }

    /**
     * The Keeps cell of a record (SCREENS-3 8c): "Every backup" for a job
     * that keeps every backup, else the rows above 0 (keepShort()).
     *
     * @param array<string, mixed> $keep
     */
    public static function keepColumn(array $keep): string
    {
        return ($keep['everything'] ?? false) === true ? self::KEEP_EVERYTHING_SHORT : self::keepShort($keep);
    }

    /**
     * The saved Keep as text on a saved job's page (SCREENS-3 7b): one
     * line per row above 0, in 6g's words with the count filled ("One
     * backup a day for the last 14 days"; for 1 the unit of 8c, "the last
     * 1 day"), or "Keep every backup".
     *
     * @param array<string, mixed> $keep
     * @return list<string>
     */
    public static function keepLong(array $keep): array
    {
        if (($keep['everything'] ?? false) === true) {
            return [self::KEEP_MODES['everything']];
        }
        $lines = [];
        foreach (BackupJobRules::KEEP_KEYS as $tier) {
            $count = (int) ($keep[$tier] ?? 0);
            if ($count > 0) {
                $lines[] = sprintf('%s %d %s', self::KEEP_LABELS[$tier], $count, $count === 1 ? self::KEEP_UNIT_ONE[$tier] : self::KEEP_UNITS[$tier]);
            }
        }

        return $lines;
    }

    /** "334 subscriptions", "1 subscription"; "" when the count is not known. */
    public static function subscriptionCount(?int $count): string
    {
        if ($count === null || $count < 0) {
            return '';
        }

        return sprintf('%d %s', $count, $count === 1 ? 'subscription' : 'subscriptions');
    }

    /**
     * A next run of the report (`next_run_local`) as CONTENT writes a time,
     * in the wall time the core wrote it: the core's zone, the zone Runs
     * are counted in, never converted to the panel's PHP zone. "" when
     * there is none or it cannot be read.
     */
    public static function nextRun(mixed $local): string
    {
        if (!is_string($local) || preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(\.\d+)?(Z|[+-]\d{2}:\d{2})$/D', $local) !== 1) {
            return '';
        }
        try {
            return (new DateTimeImmutable($local))->format('j M Y H:i');
        } catch (Throwable $e) {
            return '';
        }
    }

    // ----- the page of one job -----

    /**
     * A job page's facts (CONTENT "The page of one job", item 1): Status
     * with its pill (Running, Off with the time it was turned off, or the
     * last run's result), its line and its reason; Newest good backup;
     * Next run from the report (NO_VALUE while the job is off or runs only
     * by Run now). With no result to show, Status says why in `none`
     * (SCREENS-4 X1, from $members: the job's list, null when unknown);
     * Newest good backup is the newest of the job's own and the last
     * backups of the subscriptions that left it ("No longer in this job"),
     * NO_VALUE when neither exists. Running, and `refresh_seconds` (how often the page reloads
     * itself, REFRESH_SECONDS), only while this job's own lock is held:
     * the job runs, or waits for a free place under Jobs at once. A job's
     * run no longer takes relical.lock, so that lock (the nightly 0.3.0
     * run) is not this job's.
     *
     * @param array<string, mixed> $record
     * @param ?array{count: int, left?: list<array{name: string, time: string}>} $members the job's list (JobMembersView), null when unknown
     * @return array{status: array{word: string, class: string, time: string, reason: string, none: string, text: string}, newest_good: string, next_run: string, running: bool, refresh_seconds: int}
     */
    public static function facts(array $record, array $results, array $locks, DateTimeZone $zone, ?array $members = null): array
    {
        $id = (string) $record['id'];
        $result = $results['jobs'][$id] ?? null;
        $times = is_array($result) && is_string($result['last_success'] ?? null) ? [$result['last_success']] : [];
        foreach ($members['left'] ?? [] as $leaver) {
            $times[] = (string) ($leaver['time'] ?? '');
        }
        $status = self::lastRun($id, $results, $locks, $zone, null, $members);
        $status['text'] = $status['time'] !== '' ? 'last run ' . $status['time'] : '';
        if ($status['word'] !== 'Running' && ($record['enabled'] ?? true) === false) {
            $off = is_string($record['turned_off'] ?? null) ? DestinationsView::time($record['turned_off'], $zone) : '';
            $status = self::pill(self::STATUS_OFF) + ['time' => '', 'reason' => '', 'none' => '', 'text' => $off !== '' ? 'Turned off ' . $off : ''];
        }
        $next = self::onOff($record, $results)['next'];
        $success = self::newest($times, $zone);

        return [
            'status' => $status,
            'newest_good' => $success !== '' ? $success : self::NO_VALUE,
            'next_run' => $next !== '' ? $next : self::NO_VALUE,
            'running' => $status['word'] === 'Running',
            'refresh_seconds' => self::busy($id, $locks) === 'job' ? self::REFRESH_SECONDS : 0,
        ];
    }

    /**
     * The newest of UTC times in the fact form (DestinationsView::time()),
     * '' when none can be read.
     *
     * @param list<string> $times
     */
    private static function newest(array $times, DateTimeZone $zone): string
    {
        $newest = null;
        foreach ($times as $time) {
            if ($time === '') {
                continue;
            }
            try {
                $at = new DateTimeImmutable($time);
            } catch (Throwable $e) {
                continue;
            }
            if ($newest === null || $at > $newest[0]) {
                $newest = [$at, $time];
            }
        }

        return $newest === null ? '' : DestinationsView::time($newest[1], $zone);
    }

    /**
     * The saved job as text (SCREENS-3 7b, SCREENS-4 5a): Back up,
     * Subscriptions, Except (not for "Only these subscriptions"), Backup
     * type and Destination, each its own row with its own id, because Run
     * this job and Keep stand between them (section 6's order). Leave out
     * log files is no row here: it is the live tick of More options.
     *
     * Subscriptions is the radio's words, with the items' words of a
     * choice that lists items (savedCovers()); the line under it is the
     * number of subscriptions in the job now, from its list ($members),
     * "0 subscriptions" in amber for "Subscriptions that have Relical
     * switched on" without Except (`warn`, with "How to switch Relical
     * on"; with an Except the grey count, SCREENS-4 X3), or 3b's
     * sentence with $reason when the list is not known; while one or more
     * of its members are missing at a check, the count says how many
     * (SCREENS-4 X8), and that line does not break (`nowrap`). Except names its
     * subscriptions or "None"; its line counts those it leaves out, said
     * only where the page knows it: under "The whole server" every
     * Except subscription Plesk still has is left out.
     *
     * @param array<string, mixed>  $record
     * @param array<string, string> $destinations destination id => name
     * @param ?array{count: int, subscriptions: list<array<string, mixed>>, left: list<array<string, mixed>>} $members the job's list (JobMembersView), null when unknown
     * @param array{plans?: array<string, string>, clients?: array<string, array{type: string, login: string, reseller: ?string}>, subscriptions?: array<string, string>} $words CoverageWords::read()
     * @param string $reason why the list is unknown (3b's {reason})
     * @return list<array{id: string, label: string, value: string, lines: list<string>, warn: bool, nowrap: bool}>
     */
    public static function savedRows(array $record, array $destinations, ?array $members, array $words = [], string $reason = ''): array
    {
        $whole = ($record['whole_subscription'] ?? false) === true;
        $kind = self::kindOf($record);
        $words = self::words($words);
        $count = $members === null ? null : $members['count'];
        $missing = $members === null ? 0 : count(array_filter($members['subscriptions'] ?? [], static fn (array $member): bool => is_string($member['missed'] ?? null)));
        $rows = [
            [
                'id' => 'relical-job-saved',
                'label' => self::BACK_UP,
                'value' => self::backUpText($record),
                'lines' => $whole ? self::WHOLE_HELP : [],
                'warn' => false,
                'nowrap' => false,
            ],
            [
                'id' => 'relical-job-saved-subscriptions',
                'label' => self::SUBSCRIPTIONS,
                'value' => self::savedCovers($record, $words),
                'lines' => [$count === null ? self::countFailed($kind, $reason !== '' ? $reason : self::MEMBERS_NOT_YET) : self::subscriptionCount($count) . ($missing > 0 ? sprintf(self::COUNT_MISSING, $missing) : '')],
                // Amber only without Except: with one, 0 may be Except's doing (X3).
                'warn' => $count === 0 && $kind === 'switched_on' && self::guidsOf($record['except'] ?? []) === [],
                'nowrap' => $count !== null && $missing > 0,
            ],
        ];
        if ($kind !== 'subscriptions') {
            $except = self::guidsOf($record['except'] ?? []);
            // Said only where the page knows it: none of Except's subscriptions unread.
            $known = array_diff($except, array_keys($words['unread']['subscriptions'])) === $except;
            $leftOut = $kind === 'server' && $known ? count(array_filter($except, static fn (string $guid): bool => isset($words['subscriptions'][$guid]))) : 0;
            $rows[] = [
                'id' => 'relical-job-saved-except',
                'label' => self::EXCEPT,
                'value' => $except === [] ? self::EXCEPT_NONE : self::itemsText('subscriptions', $except, $words),
                'lines' => $leftOut > 0 ? [$leftOut === 1 ? self::EXCEPT_LEFT_OUT_ONE : sprintf(self::EXCEPT_LEFT_OUT, $leftOut)] : [],
                'warn' => false,
                'nowrap' => false,
            ];
        }
        $rows[] = [
            'id' => 'relical-job-type',
            'label' => 'Backup type',
            'value' => self::BACKUP_TYPE,
            'lines' => [self::BACKUP_TYPE_HELP],
            'warn' => false,
            'nowrap' => false,
        ];
        $rows[] = [
            'id' => 'relical-job-saved-destination',
            'label' => 'Destination',
            'value' => self::destinationName($record, $destinations),
            'lines' => [],
            'warn' => false,
            'nowrap' => false,
        ];

        return $rows;
    }

    /**
     * The line under Name (SCREENS-4 5c): with Except for every choice but
     * "Only these subscriptions", which keeps the slice 3 line.
     *
     * @param array<string, mixed> $record
     */
    public static function fixedLine(array $record): string
    {
        return self::kindOf($record) === 'subscriptions' ? self::FIXED_LINE : self::FIXED_LINE_EXCEPT;
    }

    /**
     * A saved job's Subscriptions in words (SCREENS-4 5a): the radio's
     * words; for a choice that lists items, ": " and the items' words of
     * 3c by name, joined by ", ", the items Plesk no longer has counted
     * last ("1 service plan no longer in Plesk").
     *
     * @param array<string, mixed> $record
     * @param array<string, mixed> $words  CoverageWords::read()
     */
    public static function savedCovers(array $record, array $words): string
    {
        $kind = self::kindOf($record);
        $mode = self::COVERS_MODES[$kind] ?? self::COVERS;
        if (!isset(self::GONE_ITEMS[$kind])) {
            return $mode;
        }

        return sprintf(self::SAVED_ITEMS, $mode, self::itemsText($kind, self::guidsOf($record['covers']['items'] ?? []), self::words($words)));
    }

    /**
     * The Jobs list's Subscriptions cell (SCREENS-4 6a), in three parts so
     * no number stands apart from its unit and the count in brackets stays
     * with the word before it (V6): `head`, a leading number with its unit
     * ("1 service plan" of "1 service plan no longer in Plesk"), never
     * breaks; `lead`, the words after it but the last, may break; `tail`,
     * the last word with " ({n})", never breaks. Words that are only a
     * number and its unit ("2 service plans") are all tail. One item Plesk
     * has keeps its whole name with the count (SCREENS-4 X6): `head` is
     * "Service plan", "Customer" or "Reseller", `tail` the name with
     * " ({n})" ("Default Domain (1)", "cust2 of reseller Webco (1)"), and
     * one subscription is all tail. `except` is the
     * grey second line, "Except {name}" or "Except {k} subscriptions", ''
     * with no Except. {n} is the number of subscriptions in the job's list
     * now ($members); without it the words stand without " ({n})". "Only
     * these subscriptions" has no count.
     *
     * @param array<string, mixed> $record
     * @param ?array{count: int} $members the job's list (JobMembersView), null when unknown
     * @param array<string, mixed> $words CoverageWords::read()
     * @return array{head: string, lead: string, tail: string, except: string}
     */
    public static function coversCell(array $record, ?array $members, array $words): array
    {
        $kind = self::kindOf($record);
        $words = self::words($words);
        $items = self::guidsOf($record['covers']['items'] ?? []);
        $one = count($items) === 1 ? $items[0] : null;
        $count = $kind === 'subscriptions' || $members === null ? null : $members['count'];
        $named = $one === null ? null : self::namedCell($kind, $one, $words);
        if ($named !== null) {
            return ['head' => $named[0], 'lead' => '', 'tail' => $named[1] . ($count !== null ? sprintf(' (%d)', $count) : ''), 'except' => self::exceptCell($kind, $record, $words)];
        }
        $text = match ($kind) {
            'switched_on' => self::CELL_SWITCHED_ON,
            'plans' => $one === null ? sprintf(self::CELL_PLANS, count($items)) : (isset($words['plans'][$one]) ? sprintf(self::CELL_PLAN, $words['plans'][$one]) : self::missingOne('plans', $one, $words)),
            'clients' => $one === null ? sprintf(self::CELL_CLIENTS, count($items)) : (isset($words['clients'][$one]) ? self::clientCell($words['clients'][$one]) : self::missingOne('clients', $one, $words)),
            'subscriptions' => $one === null ? sprintf(self::CELL_SUBSCRIPTIONS, count($items)) : ($words['subscriptions'][$one] ?? self::missingOne('subscriptions', $one, $words)),
            default => self::CELL_SERVER,
        };
        $head = '';
        if (preg_match('/^([0-9]+ (?:service plans?|customers? or resellers?|subscriptions?))(?: (.+))?$/D', $text, $m) === 1) {
            [$head, $text] = [$m[1], $m[2] ?? ''];
        }
        $parts = $text === '' ? [] : explode(' ', $text);
        $tail = (string) array_pop($parts);
        if ($tail === '') {
            [$head, $tail] = ['', $head];
        }
        if ($count !== null) {
            $tail .= sprintf(' (%d)', $count);
        }

        return ['head' => $head, 'lead' => implode(' ', $parts), 'tail' => $tail, 'except' => self::exceptCell($kind, $record, $words)];
    }

    /**
     * The one item of a choice that Plesk has, as the cell's word before
     * its name and the whole name: ["Service plan", "Default Domain"],
     * ["Customer", "cust2 of reseller Webco"], ["", "example.test"]; null
     * for an item Plesk does not have, or could not be read.
     *
     * @param array<string, mixed> $words words()
     * @return ?array{0: string, 1: string}
     */
    private static function namedCell(string $kind, string $guid, array $words): ?array
    {
        if ($kind === 'plans' && isset($words['plans'][$guid])) {
            return [trim(str_replace('%s', '', self::CELL_PLAN)), (string) $words['plans'][$guid]];
        }
        if ($kind === 'clients' && isset($words['clients'][$guid])) {
            $client = $words['clients'][$guid];
            if ($client['type'] === 'reseller') {
                return [trim(str_replace('%s', '', self::CELL_RESELLER)), $client['login']];
            }
            $customer = trim(str_replace('%s', '', self::CELL_CUSTOMER));

            return $client['reseller'] === null ? [$customer, $client['login']] : [$customer, substr(self::clientCell($client), strlen($customer) + 1)];
        }
        if ($kind === 'subscriptions' && isset($words['subscriptions'][$guid])) {
            return ['', (string) $words['subscriptions'][$guid]];
        }

        return null;
    }

    /**
     * The grey second line of the Subscriptions cell: "Except {name}" or
     * "Except {k} subscriptions", '' with no Except.
     *
     * @param array<string, mixed> $record
     * @param array<string, mixed> $words words()
     */
    private static function exceptCell(string $kind, array $record, array $words): string
    {
        $except = $kind === 'subscriptions' ? [] : self::guidsOf($record['except'] ?? []);
        if (count($except) === 1) {
            return sprintf(self::CELL_EXCEPT_ONE, $words['subscriptions'][$except[0]] ?? self::missingOne('subscriptions', $except[0], $words));
        }

        return $except === [] ? '' : sprintf(self::CELL_EXCEPT, count($except));
    }

    /**
     * "Subscriptions in this job" (SCREENS-4 5b): the job's list now, by
     * name, at most MEMBERS_ROWS rows. Each row: the name; for
     * "Subscriptions that have Relical switched on" whether the switch is
     * set on the subscription itself (`locked`: the pill Locked and its
     * line); the line of a subscription missing at one check (it stays in
     * until a check an hour later misses it too, rule 4); Last backup by
     * this job (lastBackupBy()); the Restore link of the subscription for
     * this job ('' when Plesk does not list it, or the row reads "Not
     * backed up": nothing to restore yet). `failed` is the sentence
     * when the list is not known, `none` when it holds none; `more` the
     * line past MEMBERS_ROWS; `total` the foot, counting every one.
     *
     * @param array<string, mixed> $record
     * @param ?array{count: int, subscriptions: list<array{name: string, locked: ?bool, missed: ?string}>} $members the job's list, null when unknown
     * @param array{available: bool, message: string, jobs: array<string, array<string, mixed>>} $results results()
     * @param callable(string): ?string $restore the restore page of a subscription name for this job, null when Plesk does not list it, '' when Plesk cannot say
     * @return array{failed: string, none: string, rows: list<array{name: string, locked: bool, missed: string, last: array{word: string, class: string, time: string, reason: string}, restore: string}>, more: string, total: string}
     */
    public static function members(array $record, ?array $members, array $results, DateTimeZone $zone, DateTimeImmutable $now, callable $restore, string $reason = ''): array
    {
        $out = ['failed' => '', 'none' => '', 'rows' => [], 'more' => '', 'total' => ''];
        if ($members === null) {
            $out['failed'] = sprintf(self::LIST_FAILED, $reason !== '' ? $reason : self::MEMBERS_NOT_YET);

            return $out;
        }
        $kind = self::kindOf($record);
        if ($members['count'] === 0 || $members['subscriptions'] === []) {
            $out['none'] = self::MEMBERS_NONE . ($kind === 'switched_on' ? self::MEMBERS_NONE_SWITCHED_ON : '');

            return $out;
        }
        foreach (array_slice($members['subscriptions'], 0, self::MEMBERS_ROWS) as $member) {
            $missed = is_string($member['missed'] ?? null) ? self::listTimeOf($member['missed'], $zone, $now) : '';
            $last = self::lastBackupBy((string) $record['id'], (string) $member['name'], $results, $zone, $now);
            $out['rows'][] = [
                'name' => (string) $member['name'],
                'locked' => $kind === 'switched_on' && ($member['locked'] ?? null) === true,
                'missed' => $missed !== '' ? sprintf(self::MEMBERS_MISSED, $missed) : '',
                'last' => $last,
                // Nothing to restore before its first backup (SCREENS-4 X10).
                'restore' => $last['word'] === Overview::NOT_BACKED_UP ? '' : (string) ($restore((string) $member['name']) ?? ''),
            ];
        }
        [$out['more'], $out['total']] = self::listFoot($members['count']);

        return $out;
    }

    /**
     * "No longer in this job" (SCREENS-4 5b): the subscriptions this job
     * backed up (jobs-copied.json) that are not in its list now, by name,
     * at most MEMBERS_ROWS rows, each with the time this job last backed it
     * up in the list form, and its Restore link; `gone` for one Plesk no
     * longer lists ($restore gives null), whose Restore cell is NO_RESTORE
     * ($restore gives '' when Plesk cannot say: no link, and not gone).
     * `line` is the sentence over the list, for one row or for several
     * (SCREENS-4 X9). No rows when none
     * left or the list is not known: the heading is then not shown.
     *
     * @param ?array{left: list<array{name: string, time: string}>} $members
     * @param callable(string): ?string $restore
     * @return array{line: string, rows: list<array{name: string, gone: bool, time: string, restore: string}>, more: string, total: string}
     */
    public static function leavers(?array $members, DateTimeZone $zone, DateTimeImmutable $now, callable $restore): array
    {
        $left = $members['left'] ?? [];
        if ($left === []) {
            return ['line' => '', 'rows' => [], 'more' => '', 'total' => ''];
        }
        $rows = [];
        foreach (array_slice($left, 0, self::MEMBERS_ROWS) as $leaver) {
            $url = $restore((string) $leaver['name']);
            $rows[] = ['name' => (string) $leaver['name'], 'gone' => $url === null, 'time' => self::listTimeOf((string) $leaver['time'], $zone, $now), 'restore' => $url ?? ''];
        }
        [$more, $total] = self::listFoot(count($left));

        return ['line' => count($left) === 1 ? self::LEAVERS_LINE_ONE : self::LEAVERS_LINE, 'rows' => $rows, 'more' => $more, 'total' => $total];
    }

    /**
     * Last backup by this job of one subscription (SCREENS-4 5b), as
     * Overview's Last backup for this job alone: from the job's last
     * results for the subscription (one per part), "OK {time}" when none
     * failed, else "Failed {time}" with the first failed one's reason
     * (failureReason(), so a re-created subscription reads as 5d says),
     * "Not backed up" before its first backup; times in the list form.
     * Nothing when the report cannot be read.
     *
     * @param array{available: bool, message: string, jobs: array<string, array<string, mixed>>} $results
     * @return array{word: string, class: string, time: string, reason: string}
     */
    public static function lastBackupBy(string $jobId, string $subscription, array $results, DateTimeZone $zone, DateTimeImmutable $now): array
    {
        if (!$results['available']) {
            return ['word' => '', 'class' => '', 'time' => '', 'reason' => ''];
        }
        $newest = null;
        $failed = null;
        foreach ($results['jobs'][$jobId]['rows'] ?? [] as $row) {
            if (!is_array($row) || ($row['subscription'] ?? null) !== $subscription) {
                continue;
            }
            if (($row['ok'] ?? false) !== true) {
                $failed ??= $row;
            }
            try {
                $time = is_string($row['time'] ?? null) ? new DateTimeImmutable($row['time']) : null;
            } catch (Throwable $e) {
                $time = null;
            }
            if ($time !== null && ($newest === null || $time > $newest)) {
                $newest = $time;
            }
        }
        if ($newest === null) {
            return self::pill(Overview::NOT_BACKED_UP) + ['time' => '', 'reason' => ''];
        }
        $time = self::listTime($newest->setTimezone($zone), $now);

        return $failed === null
            ? self::pill('OK') + ['time' => $time, 'reason' => '']
            : self::pill('Failed') + ['time' => $time, 'reason' => self::failureReason($failed)];
    }

    /**
     * A job's list from coverage.php's `list` answer, for a job that has
     * no list yet (saved, not yet checked by an inventory): what its
     * choice takes now, as `count` and the rows coverage.php gives (at
     * most 100), none left. With the reason (3b's {reason}) when the
     * answer is not that.
     *
     * @param array{code: int, data: ?array<mixed>, stdout: string, stderr: string, timed_out: bool} $result
     * @return array{members: ?array{count: int, subscriptions: list<array{guid: string, name: string, locked: ?bool, missed: ?string}>, left: list<array{name: string, time: string}>}, reason: string}
     */
    public static function coverageMembers(array $result): array
    {
        $data = $result['data'];
        if ($result['code'] !== 0 || $result['timed_out'] || !is_array($data) || array_key_exists('error', $data) || !is_int($data['total'] ?? null) || !is_array($data['rows'] ?? null)) {
            $error = !$result['timed_out'] && is_array($data) && is_string($data['error'] ?? null) ? $data['error'] : RootScripts::error($result);

            return ['members' => null, 'reason' => self::coverageReason($error !== '' ? $error : 'the answer of coverage.php could not be read')];
        }
        $subscriptions = [];
        foreach ($data['rows'] as $row) {
            if (is_array($row) && is_string($row['name'] ?? null)) {
                $subscriptions[] = ['guid' => '', 'name' => $row['name'], 'locked' => is_bool($row['locked'] ?? null) ? $row['locked'] : null, 'missed' => null];
            }
        }

        return ['members' => ['count' => $data['total'], 'subscriptions' => $subscriptions, 'left' => []], 'reason' => ''];
    }

    /**
     * coverage.php's arguments for the list of what a saved job's choice
     * takes now: `list <kind>` with its items and its Except.
     *
     * @param array<string, mixed> $record
     * @return list<string>
     */
    public static function coverageListArgs(array $record): array
    {
        $kind = self::kindOf($record);
        $flag = ['plans' => '--plan', 'clients' => '--client', 'subscriptions' => '--subscription'][$kind] ?? '';
        $args = ['list', $kind];
        foreach ($flag === '' ? [] : self::guidsOf($record['covers']['items'] ?? []) as $guid) {
            array_push($args, $flag, $guid);
        }
        foreach ($kind === 'subscriptions' ? [] : self::guidsOf($record['except'] ?? []) as $guid) {
            array_push($args, '--except', $guid);
        }
        Command::coverageArgs($args);

        return $args;
    }

    /** @return array{0: string, 1: string} the line past MEMBERS_ROWS ('' up to it) and the foot */
    private static function listFoot(int $count): array
    {
        $more = $count - self::MEMBERS_ROWS;

        return [$more <= 0 ? '' : ($more === 1 ? self::LIST_MORE_ONE : sprintf(self::LIST_MORE, $more)), DestinationsView::itemsTotal($count)];
    }

    /**
     * The words of a choice's items (or Except's, $kind subscriptions):
     * those Plesk has, by name, joined by ", ", then the count of those it
     * no longer has.
     *
     * @param list<string>          $guids
     * @param array<string, mixed>  $words
     */
    private static function itemsText(string $kind, array $guids, array $words): string
    {
        $known = [];
        $gone = 0;
        $unread = 0;
        foreach ($guids as $guid) {
            $word = CoverageWords::itemWords($words, $kind, $guid);
            if ($word !== null) {
                $known[] = $word;
            } elseif (isset($words['unread'][$kind][$guid])) {
                $unread++;
            } else {
                $gone++;
            }
        }
        usort($known, 'strnatcasecmp');
        if ($gone > 0) {
            $known[] = $gone === 1 ? self::GONE_ITEMS[$kind][0] : sprintf(self::GONE_ITEMS[$kind][1], $gone);
        }
        if ($unread > 0) {
            $known[] = $unread === 1 ? self::UNREAD_ITEMS[$kind][0] : sprintf(self::UNREAD_ITEMS[$kind][1], $unread);
        }

        return implode(', ', $known);
    }

    /**
     * The words of one item without words: unread, or no longer in Plesk.
     *
     * @param array{unread: array<string, array<string, true>>} $words words()
     */
    private static function missingOne(string $kind, string $guid, array $words): string
    {
        return isset($words['unread'][$kind][$guid]) ? self::UNREAD_ITEMS[$kind][0] : self::GONE_ITEMS[$kind][0];
    }

    /** @param array{type: string, login: string, reseller: ?string} $client */
    private static function clientCell(array $client): string
    {
        if ($client['type'] === 'reseller') {
            return sprintf(self::CELL_RESELLER, $client['login']);
        }

        return $client['reseller'] === null ? sprintf(self::CELL_CUSTOMER, $client['login']) : sprintf(self::CELL_RESELLERS_CUSTOMER, $client['login'], $client['reseller']);
    }

    /** @param array<string, mixed> $record */
    private static function kindOf(array $record): string
    {
        $kind = is_array($record['covers'] ?? null) ? (string) ($record['covers']['kind'] ?? 'server') : 'server';

        return isset(self::COVERS_MODES[$kind]) ? $kind : 'server';
    }

    /** @return list<string> */
    private static function guidsOf(mixed $list): array
    {
        return is_array($list) ? array_values(array_map(static fn ($guid): string => strtolower((string) $guid), $list)) : [];
    }

    /**
     * CoverageWords::read() with every key, `unread` as GUID sets.
     *
     * @param array<string, mixed> $words
     * @return array{plans: array<string, string>, clients: array<string, array{type: string, login: string, reseller: ?string}>, subscriptions: array<string, string>, unread: array{plans: array<string, true>, clients: array<string, true>, subscriptions: array<string, true>}}
     */
    private static function words(array $words): array
    {
        $unread = [];
        foreach (['plans', 'clients', 'subscriptions'] as $kind) {
            $unread[$kind] = array_fill_keys(array_map(static fn ($guid): string => strtolower((string) $guid), (array) ($words['unread'][$kind] ?? [])), true);
        }

        return ['plans' => (array) ($words['plans'] ?? []), 'clients' => (array) ($words['clients'] ?? []), 'subscriptions' => (array) ($words['subscriptions'] ?? []), 'unread' => $unread];
    }

    /**
     * What a saved job backs up, in words (SCREENS-3 7b): "The whole
     * subscription", or "Only these parts:" with its parts in the order
     * and words of the ticks (6c).
     *
     * @param array<string, mixed> $record
     */
    public static function backUpText(array $record): string
    {
        if (($record['whole_subscription'] ?? false) === true) {
            return self::BACK_UP_MODES['whole'];
        }

        return trim(self::BACK_UP_MODES['parts'] . ' ' . self::backsUp($record));
    }

    /**
     * The saved Keep as text (SCREENS-3 7b): its lines (keepLong()); the
     * result line under them follows the Runs as the page holds them
     * (forecast()).
     *
     * @param array<string, mixed> $record
     * @return array{label: string, lines: list<string>}
     */
    public static function savedKeep(array $record): array
    {
        return ['label' => 'Keep', 'lines' => self::keepLong((array) $record['keep'])];
    }

    // ----- the forms -----

    /**
     * Add job's elements, in CONTENT's order, for the controller to add to
     * its pm_Form_Simple: each with its element name, type, label, value,
     * whether it is required, its options, its helper text and its
     * attributes. Covers and Backup type, each with one built choice, are
     * plain rows (plainRows()), not elements; the Runs fields and the Keep
     * radios and counts are elements that the page script sets in their
     * rows (formScript(), runsScript()).
     *
     * The blank job: nothing ticked, Leave out log files on, "Choose a
     * destination" unless there is one destination only, Runs daily at
     * 01:00, the Keep table chosen at 0, 14, 8, 12, 0, 0. Filled from a job
     * ($from, Duplicate): every field as that job has it, Name "Copy of
     * (name)", "Only when I press Run now" for a job without Runs, and
     * Keep everything chosen for a job that keeps everything (its table
     * then shows the blank job's counts).
     *
     * @param array<string, string>  $destinations destination id => name
     * @param ?array<string, mixed>  $from         the job Duplicate copies
     * @return list<array{name: string, type: string, label: string, value: mixed, required: bool, options: array<string, string>, description: string, attributes: array<string, mixed>}>
     */
    public static function addFields(array $destinations, ?array $from = null, array $names = []): array
    {
        $destination = count($destinations) === 1 ? (string) array_key_first($destinations) : '';
        $everything = false;
        $keep = BackupJobRules::DEFAULT_KEEP;
        $whole = true;
        $sources = self::DEFAULT_SOURCES;
        $kind = self::COVERS_DEFAULT;
        $chips = ['plans' => '', 'clients' => '', 'subscriptions' => ''];
        $except = '';
        if ($from !== null) {
            // Duplicate opens on the job's own choice, its items in that
            // choice's hidden element and Except in job_except, each the
            // GUIDs joined by "," (SCREENS-4 3c): the page's script draws
            // the chips from them.
            $kind = (string) ($from['covers']['kind'] ?? self::COVERS_DEFAULT);
            if (isset($chips[$kind])) {
                $chips[$kind] = implode(',', (array) ($from['covers']['items'] ?? []));
            }
            $except = implode(',', (array) ($from['except'] ?? []));
            $destination = (string) $from['destination'];
            $everything = ($from['keep']['everything'] ?? false) === true;
            if (!$everything) {
                $keep = array_intersect_key($from['keep'], BackupJobRules::DEFAULT_KEEP);
            }
            $whole = ($from['whole_subscription'] ?? false) === true;
            // A whole-subscription job's ticks are greyed, so they open as a blank job's.
            $sources = $whole ? self::DEFAULT_SOURCES : array_values((array) $from['sources']);
        }
        $fields = [
            self::field(self::ELEMENTS['name'], 'text', 'Name', $from === null ? self::defaultName($names) : self::duplicateName((string) $from['name']), true),
            self::field(self::ELEMENTS['back_up'], 'radio', self::BACK_UP, $whole ? 'whole' : 'parts', true, self::BACK_UP_MODES),
            // The ticks stand under "Only these parts:"; the row's own name is hidden (layout rule 6).
            self::field(self::ELEMENTS['sources'], 'multiCheckbox', '', $sources, false, self::sourceOptions(), self::DATABASES_HELP, ['disable' => self::notBuiltSources()]),
            self::field(self::ELEMENTS['covers'], 'radio', '', $kind, false, self::coversOptions()),
            self::field(self::ELEMENTS['leave_out_logs'], 'checkbox', self::LEAVE_OUT_LOGS, $from === null || $from['leave_out_logs'] === true ? '1' : '0', false),
            self::field(self::ELEMENTS['run_now'], 'hidden', '', '', false),
            // The chips of the pickers and of Except (SCREENS-4 3c): empty
            // on a blank job, a duplicated job's own; the page's script
            // writes them.
            self::field(self::ELEMENTS['covers_plans'], 'hidden', '', $chips['plans'], false),
            self::field(self::ELEMENTS['covers_clients'], 'hidden', '', $chips['clients'], false),
            self::field(self::ELEMENTS['covers_subscriptions'], 'hidden', '', $chips['subscriptions'], false),
            self::field(self::ELEMENTS['except'], 'hidden', '', $except, false),
        ];
        if ($destinations !== []) {
            $fields[] = self::field(self::ELEMENTS['destination'], 'select', 'Destination', $destination, true, ['' => self::CHOOSE_DESTINATION] + $destinations);
        }
        // A job saved without Runs is copied as it runs: only by Run now (6a).
        $fields = array_merge($fields, self::runsFields($from === null ? BackupJobRules::DEFAULT_RUNS : ($from['runs'] ?? null)));
        $fields[] = self::field(self::ELEMENTS['keep_mode'], 'radio', 'Keep', $everything ? 'everything' : 'table', true, self::KEEP_MODES);
        foreach (self::KEEP_ELEMENTS as $tier => $name) {
            $fields[] = self::field($name, 'text', self::KEEP_LABELS[$tier], (string) ($keep[$tier] ?? 0), false, [], '', ['size' => '3', 'maxlength' => '3', 'inputmode' => 'numeric']);
        }

        return $fields;
    }

    /**
     * The page of one job's elements (CONTENT "The page of one job", item
     * 3, as far as this version lets a saved job change): Name, the Runs
     * row and the revision the page was built from. A job without Runs
     * opens on "Only when I press Run now".
     *
     * @param array<string, mixed> $record
     * @return list<array{name: string, type: string, label: string, value: mixed, required: bool, options: array<string, string>, description: string, attributes: array<string, mixed>}>
     */
    public static function jobFields(array $record): array
    {
        $fields = [self::field(self::ELEMENTS['name'], 'text', 'Name', (string) $record['name'], true)];
        // Leave out log files is a field only where the job may change it
        // (BackupJobRules::changeable(): a job that backs up Website files).
        if (in_array('leave_out_logs', BackupJobRules::changeable($record), true)) {
            $fields[] = self::field(self::ELEMENTS['leave_out_logs'], 'checkbox', self::LEAVE_OUT_LOGS, $record['leave_out_logs'] === true ? '1' : '0', false);
        }

        return array_merge(
            $fields,
            self::runsFields($record['runs'] ?? null),
            [self::field(self::REV_ELEMENT, 'hidden', '', (string) $record['rev'], false)]
        );
    }

    /**
     * Run this job's elements (SCREENS-3 6e), filled from $runs (null:
     * "Only when I press Run now"). A field the chosen form does not use
     * keeps the blank job's value, so choosing that form shows it filled,
     * and switching back shows each field as it was. A saved minute that is
     * not a quarter hour is one more option of its select, chosen, so the
     * job reads and saves unchanged.
     *
     * @param ?array<string, mixed> $runs
     * @return list<array{name: string, type: string, label: string, value: mixed, required: bool, options: array<string, string>, description: string, attributes: array<string, mixed>}>
     */
    public static function runsFields(?array $runs): array
    {
        $every = $runs === null ? self::RUNS_NONE : (string) $runs['every'];
        $uses = static fn (string $form, string $key): bool => $runs !== null && $runs['every'] === $form && ($runs[$key] ?? '') !== '';
        $hours = [];
        foreach (BackupJobRules::RUNS_HOURS as $n) {
            $hours[(string) $n] = (string) $n;
        }
        $days = [];
        for ($day = 1; $day <= BackupJobRules::RUNS_MAX_MONTH_DAY; $day++) {
            $days[(string) $day] = (string) $day;
        }
        $days[BackupJobRules::RUNS_LAST_DAY] = self::MONTH_LAST_DAY;
        $atHours = [];
        for ($hour = 0; $hour < 24; $hour++) {
            $atHours[sprintf('%02d', $hour)] = sprintf('%02d', $hour);
        }
        $at = $runs !== null && $runs['every'] !== 'hours' ? (string) $runs['at'] : (string) BackupJobRules::DEFAULT_RUNS['at'];
        [$atHour, $atMinute] = preg_match('/^([0-9]{2}):([0-9]{2})$/D', $at, $m) === 1 ? [$m[1], $m[2]] : ['01', '00'];
        $minute = $runs !== null && $runs['every'] === 'hours' ? (string) (int) $runs['minute'] : '0';
        $label = self::RUNS_LABELS;

        return [
            self::field('job_runs_every', 'select', $label['job_runs_every'], $every, true, self::RUNS_OPTIONS),
            self::field('job_runs_hours', 'select', $label['job_runs_hours'], $uses('hours', 'hours') ? (string) $runs['hours'] : (string) self::DEFAULT_HOURS, false, $hours),
            self::field('job_runs_minute', 'select', $label['job_runs_minute'], $minute, false, self::minuteOptions($minute, false)),
            self::field('job_runs_weekday', 'select', $label['job_runs_weekday'], $uses('weekly', 'weekday') ? (string) $runs['weekday'] : self::DEFAULT_WEEKDAY, false, self::WEEKDAY_LABELS),
            self::field('job_runs_month_day', 'select', $label['job_runs_month_day'], $uses('monthly', 'month_day') ? (string) $runs['month_day'] : '1', false, $days),
            self::field('job_runs_at_hour', 'select', $label['job_runs_at_hour'], $atHour, false, $atHours),
            self::field('job_runs_at_minute', 'select', $label['job_runs_at_minute'], $atMinute, false, self::minuteOptions($atMinute, true)),
        ];
    }

    /**
     * $fields with a posted minute that is not a quarter hour (0 to 59)
     * added to its select (SCREENS-3 6e), so a refused post shows the
     * minute as it was typed. Other posted values change nothing.
     *
     * @param list<array{name: string, type: string, label: string, value: mixed, required: bool, options: array<string, string>, description: string, attributes: array<string, mixed>}> $fields
     * @param array<string, mixed> $post
     * @return list<array{name: string, type: string, label: string, value: mixed, required: bool, options: array<string, string>, description: string, attributes: array<string, mixed>}>
     */
    public static function withPostedMinutes(array $fields, array $post): array
    {
        foreach ($fields as $i => $field) {
            $padded = $field['name'] === self::ELEMENTS['runs_at_minute'];
            if (!$padded && $field['name'] !== self::ELEMENTS['runs_minute']) {
                continue;
            }
            $posted = $post[$field['name']] ?? null;
            if (is_string($posted) && preg_match($padded ? '/^[0-5][0-9]$/D' : '/^(0|[1-9]|[1-5][0-9])$/D', $posted) === 1) {
                $fields[$i]['options'] = self::minuteOptions($posted, $padded) + $field['options'];
                ksort($fields[$i]['options'], SORT_NUMERIC);
            }
        }

        return $fields;
    }

    /**
     * The Keep boxes to put back on a refused Add a job page: with "Keep
     * every backup" the page greys the six boxes, so the post leaves them
     * out and Plesk's form reads each as empty; each box the post leaves
     * out comes back with the value the page opened with ($fields), so
     * choosing "Keep these, and remove older backups:" again shows the
     * usual counts (SCREENS-3 6g). A box the post carries keeps what was
     * posted. With "Keep these" nothing is put back: a box left out is
     * refused under itself (keepCounts()).
     *
     * @param list<array{name: string, value: mixed}> $fields the form's fields as it opened
     * @param array<string, mixed>                    $post
     * @return array<string, string> element name => value
     */
    public static function unpostedKeep(array $fields, array $post): array
    {
        if (($post[self::ELEMENTS['keep_mode']] ?? null) !== 'everything') {
            return [];
        }
        $opened = array_column($fields, 'value', 'name');
        $out = [];
        foreach (self::KEEP_ELEMENTS as $element) {
            if (!array_key_exists($element, $post) && array_key_exists($element, $opened)) {
                $out[$element] = (string) $opened[$element];
            }
        }

        return $out;
    }

    /**
     * A minute select's options: 00, 15, 30, 45, and $minute where it is
     * another minute, in order. The values are "0", "15" ... for the
     * minute of Hourly and "00", "15" ... (padded, as `at` holds them) for
     * the minute after the hour.
     *
     * @return array<string, string>
     */
    private static function minuteOptions(string $minute, bool $padded): array
    {
        $options = [];
        foreach (self::QUARTER_MINUTES as $quarter) {
            $options[$padded ? sprintf('%02d', $quarter) : (string) $quarter] = sprintf('%02d', $quarter);
        }
        if (ctype_digit($minute) && (int) $minute <= 59 && !isset($options[$minute])) {
            $options[$minute] = sprintf('%02d', (int) $minute);
            ksort($options, SORT_NUMERIC);
        }

        return $options;
    }

    /** Name "Copy of (name)" for Duplicate, cut to the longest name a job takes. */
    public static function duplicateName(string $name): string
    {
        return rtrim(mb_substr('Copy of ' . $name, 0, BackupJobRules::NAME_MAX, 'UTF-8'));
    }

    /**
     * The name a blank Add a job opens with (SCREENS-3 6b): "Daily backup",
     * or "Daily backup N" with the lowest free N from 2 when that name is
     * taken. Names are compared as they are saved, trimmed, ignoring case.
     *
     * @param list<string> $names the names of the jobs there are
     */
    public static function defaultName(array $names): string
    {
        $taken = [];
        foreach ($names as $name) {
            $taken[mb_strtolower(trim($name), 'UTF-8')] = true;
        }
        if (!isset($taken[mb_strtolower(self::DEFAULT_NAME, 'UTF-8')])) {
            return self::DEFAULT_NAME;
        }
        for ($n = 2; $n < 1000; $n++) {
            $name = self::DEFAULT_NAME . ' ' . $n;
            if (!isset($taken[mb_strtolower($name, 'UTF-8')])) {
                return $name;
            }
        }

        return self::DEFAULT_NAME;
    }

    /** The four ticks of Back up, a part that is not built greyed (6c; shared pattern; every part is built from slice 4). */
    public static function sourceOptions(): array
    {
        $options = [];
        foreach (self::SOURCE_LABELS as $source => $label) {
            $options[$source] = in_array($source, BackupJobRules::BUILT_SOURCES, true) ? $label : NotAvailable::label($label);
        }

        return $options;
    }

    /** The five Subscriptions radios, every one live (SCREENS-4 3a). */
    public static function coversOptions(): array
    {
        return self::COVERS_MODES;
    }

    /** The ticks that cannot be chosen: a part this version does not build. */
    public static function notBuiltSources(): array
    {
        return array_values(array_diff(array_keys(self::SOURCE_LABELS), BackupJobRules::BUILT_SOURCES));
    }

    /**
     * The helper under "The whole server" (6d): what the choice means, and,
     * when Plesk cannot count the subscriptions, 3b's sentence that the
     * job still takes every one of them.
     */
    public static function subscriptionsHelp(?int $count): string
    {
        $help = self::COVERS_HELP['server'];

        return self::subscriptionCount($count) === '' ? $help . ' ' . self::countFailed('server', self::COUNT_NOT_LISTED) : $help;
    }

    /** 3b's second sentence of a choice's helper: the count of $kind could not be had, for $reason. */
    public static function countFailed(string $kind, string $reason): string
    {
        return sprintf(self::COUNT_FAILED, $reason, self::COUNT_FAILED_WHAT[$kind]);
    }

    /**
     * Add a job's plain rows: the fields with one built choice, shown as
     * text, each under its id in FORM_ORDER. Subscriptions is no plain row:
     * it is the radios of 6d.
     *
     * @return list<array{id: string, label: string, value: string, hint: string}>
     */
    public static function plainRows(): array
    {
        return [
            ['id' => 'relical-job-type', 'label' => 'Backup type', 'value' => self::BACKUP_TYPE, 'hint' => self::BACKUP_TYPE_HELP],
        ];
    }

    /**
     * Add job's rows top to bottom (CONTENT s-job-add items 2 to 9 as far
     * as this version builds them): an element name is the row Plesk's form
     * draws for it, "#id" a row of the page (plainRows(), the Runs row and
     * the Keep row). Leave out log files stands inside Back up, under
     * Website files; the Runs fields inside the Runs row; the Keep radios
     * and the six Keep boxes inside the Keep row.
     */
    public const FORM_ORDER = [
        self::ELEMENTS['name'],
        self::ELEMENTS['back_up'],
        '#relical-job-subscriptions',
        '#relical-job-runs',
        '#relical-job-type',
        '#relical-job-keep',
        self::ELEMENTS['destination'],
        '#relical-job-more',
    ];

    /**
     * The page of one job's rows top to bottom (SCREENS-3 7b, section 6's
     * order): Name with the line that says what cannot change yet, the
     * saved job as text, the Runs row, the saved Keep, the Destination and
     * More options.
     */
    public const JOB_ORDER = [
        self::ELEMENTS['name'],
        '#relical-job-fixed',
        '#relical-job-saved',
        '#relical-job-saved-subscriptions',
        '#relical-job-saved-except',
        '#relical-job-runs',
        '#relical-job-type',
        '#relical-job-saved-keep',
        '#relical-job-saved-destination',
        '#relical-job-more',
    ];

    /**
     * Plesk's forgery token in a rendered Plesk form, for a control of the
     * page that posts as a Plesk form would (Run now, Turn off, Turn on);
     * '' when it has none.
     */
    public static function formToken(string $formHtml): string
    {
        if (preg_match('/<input\b[^>]*\bname="forgery_protection_token"[^>]*>/', $formHtml, $input) !== 1
            || preg_match('/\bvalue="([0-9A-Fa-f]+)"/', $input[0], $value) !== 1) {
            return '';
        }

        return $value[1];
    }

    /**
     * Add job's posted values as jobs.php add's payload fields, with the
     * Runs and Keep everything the form chose (formRuns(), keepChoice()).
     * With Keep everything the counts are sent as 0, whatever the hidden
     * table holds; with the Keep table they are sent as typed, for
     * BackupJobRules to check.
     *
     * Back up (SCREENS-3 6c): "The whole subscription" sends
     * `whole_subscription` true and every part this version builds; "Only
     * these parts:" sends the ticks as posted. A post that names neither
     * reads as parts when a tick is posted, else as whole.
     *
     * Subscriptions (SCREENS-4 3c, 3f): the chosen radio (none posted
     * reads as the whole server), the GUIDs of that choice's hidden
     * element only, in the order posted and each once, and job_except
     * unless the choice is "Only these subscriptions", where a non-empty
     * Except refuses the whole save. A value no screen offers, in Back
     * up, in Subscriptions (a choice, or a hidden value that is not
     * lower-case GUIDs joined by ","), or among the ticks, refuses the
     * whole save (shared pattern): nothing is dropped to make a smaller
     * job.
     *
     * Keep (SCREENS-3 6g): the six counts in the record's order, years
     * between months and newest; a box of the hours, years or newest row
     * that the post leaves out reads 0 (keepCounts()).
     *
     * @param callable(string): mixed      $value the form's value of an element name
     * @param ?array<string, int|string>   $runs  null for "Only when I press Run now"
     * @return array{name: string, whole_subscription: bool, sources: list<mixed>, leave_out_logs: bool, covers: array{kind: string, items: list<string>}, except: list<string>, destination: string, runs: ?array<string, int|string>, keep: array<string, int|string|bool>}
     * @throws InvalidArgumentException for a Back up, a Subscriptions or ticks no screen offers
     */
    public static function posted(callable $value, ?array $runs, bool $everything): array
    {
        $text = static fn (string $element): string => is_string($v = $value($element)) ? $v : '';
        $sources = $value(self::ELEMENTS['sources']);
        if ($sources === null || $sources === '') {
            $sources = [];
        } elseif (!is_array($sources)) {
            // Ticks posted as one plain value are refused, never read as
            // no ticks (which would turn into the whole subscription).
            throw new InvalidArgumentException(self::SOURCES_BAD);
        }
        $sources = array_values($sources);
        $backUp = $value(self::ELEMENTS['back_up']);
        if ($backUp === null || $backUp === '') {
            $backUp = $sources === [] ? 'whole' : 'parts';
        }
        if (!is_string($backUp) || !isset(self::BACK_UP_MODES[$backUp])) {
            throw new InvalidArgumentException(self::BACK_UP_BAD);
        }
        $kind = $value(self::ELEMENTS['covers']);
        if ($kind === null || $kind === '') {
            $kind = self::COVERS_DEFAULT;
        }
        if (!is_string($kind) || !array_key_exists($kind, BackupJobRules::COVERS_KINDS)) {
            throw new InvalidArgumentException(self::COVERS_BAD);
        }
        $items = BackupJobRules::COVERS_KINDS[$kind] ? self::postedGuids($value, self::ELEMENTS['covers_' . $kind]) : [];
        $except = self::postedGuids($value, self::ELEMENTS['except']);
        if ($kind === 'subscriptions' && $except !== []) {
            throw new InvalidArgumentException(BackupJobRules::EXCEPT_NOT_USED);
        }
        // With the whole subscription the parts sent are the built ones;
        // a posted part that is not one of them is sent as posted, so the
        // rules refuse the whole save in their own words (it is never
        // dropped).
        $whole = $backUp === 'whole';
        if ($whole && array_filter($sources, 'is_string') === $sources && array_diff($sources, BackupJobRules::BUILT_SOURCES) === []) {
            $sources = BackupJobRules::BUILT_SOURCES;
        }
        $keep = $everything ? array_fill_keys(BackupJobRules::KEEP_KEYS, 0) : self::keepCounts($value);

        return [
            'name' => $text(self::ELEMENTS['name']),
            'whole_subscription' => $whole,
            'sources' => $sources,
            'leave_out_logs' => in_array($text(self::ELEMENTS['leave_out_logs']), ['1', 'on', 'true'], true),
            'covers' => ['kind' => $kind, 'items' => $items],
            'except' => $except,
            'destination' => $text(self::ELEMENTS['destination']),
            'runs' => $runs,
            'keep' => $keep + ['everything' => $everything],
        ];
    }

    /**
     * The GUIDs of one hidden element of the Subscriptions row (SCREENS-4
     * 3c), in the order posted, each once; none when it is empty or not
     * posted.
     *
     * @param callable(string): mixed $value
     * @return list<string>
     * @throws InvalidArgumentException unless it is lower-case GUIDs joined by "," (never filtered)
     */
    private static function postedGuids(callable $value, string $element): array
    {
        $posted = $value($element);
        if ($posted === null || $posted === '') {
            return [];
        }
        $guids = is_string($posted) ? explode(',', $posted) : [''];
        foreach ($guids as $guid) {
            if (!CoreRules::validGuid($guid)) {
                throw new InvalidArgumentException(sprintf('The value of %s must be GUIDs in lower case joined by ","', $element));
            }
        }

        return array_values(array_unique($guids));
    }

    /**
     * The six Keep counts as the form posts them, in the record's order:
     * the digits as typed (BackupJobRules checks them), and 0 for a box of
     * the hours, years or newest row that the post does not carry (a row
     * the page hid, or a post made without the years line). A posted
     * empty box stays empty and is refused.
     *
     * @param callable(string): mixed $value
     * @return array<string, int|string>
     */
    public static function keepCounts(callable $value): array
    {
        $keep = [];
        foreach (self::KEEP_ELEMENTS as $tier => $element) {
            $posted = $value($element);
            if ($posted === null && in_array($tier, self::KEEP_UNPOSTED_ZERO, true)) {
                $keep[$tier] = 0;
                continue;
            }
            $keep[$tier] = is_string($posted) ? trim($posted) : '';
        }

        return $keep;
    }

    /**
     * The Runs the form chose, as the core takes them (BackupJobRules::runs):
     * only the fields of the chosen form are read, the time as the hour
     * and minute selects give it ("HH:MM"). A minute or a time the Runs
     * cannot take gets its message under its select in $errors (the time's
     * under the hour); a choice no select offers (a post no page makes)
     * gets the rules' refusal under the select. "Only when I press Run
     * now" is null, on both pages (SCREENS-3 6e); null is also the answer
     * of a refused Runs, which $errors then says.
     *
     * @param callable(string): mixed $value
     * @param array<string, string>   $errors element name => message, added to
     * @return ?array<string, int|string> null for Run now only, or when refused
     */
    public static function formRuns(callable $value, array &$errors): ?array
    {
        $text = static fn (string $element): string => is_string($v = $value($element)) ? trim($v) : '';
        $every = $text(self::ELEMENTS['runs_every']);
        if ($every === self::RUNS_NONE) {
            return null;
        }
        $runs = ['every' => $every, 'hours' => 0, 'minute' => 0, 'at' => '', 'weekday' => '', 'month_day' => ''];
        $own = [];
        if ($every === 'hours') {
            $hours = $text(self::ELEMENTS['runs_hours']);
            $runs['hours'] = preg_match('/^[0-9]{1,2}$/D', $hours) === 1 ? (int) $hours : $hours;
            $minute = $text(self::ELEMENTS['runs_minute']);
            if (preg_match('/^[0-9]{1,2}$/D', $minute) === 1 && (int) $minute <= 59) {
                $runs['minute'] = (int) $minute;
            } else {
                $own[self::ELEMENTS['runs_minute']] = self::RUNS_MINUTE_BAD;
            }
        } elseif (in_array($every, ['daily', 'weekly', 'monthly'], true)) {
            $hour = $text(self::ELEMENTS['runs_at_hour']);
            $minute = $text(self::ELEMENTS['runs_at_minute']);
            if (preg_match('/^[0-9]{1,2}$/D', $hour) === 1 && (int) $hour <= 23 && preg_match('/^[0-9]{1,2}$/D', $minute) === 1 && (int) $minute <= 59) {
                $runs['at'] = sprintf('%02d:%02d', (int) $hour, (int) $minute);
            } else {
                $own[self::ELEMENTS['runs_at_hour']] = self::RUNS_AT_BAD;
            }
            if ($every === 'weekly') {
                $runs['weekday'] = $text(self::ELEMENTS['runs_weekday']);
            }
            if ($every === 'monthly') {
                $runs['month_day'] = $text(self::ELEMENTS['runs_month_day']);
            }
        }
        if ($own !== []) {
            $errors += $own;
            return null;
        }
        try {
            return BackupJobRules::runs($runs);
        } catch (InvalidArgumentException $e) {
            $errors[self::ELEMENTS['runs_every']] = ucfirst($e->getMessage()) . '.';
            return null;
        }
    }

    /**
     * Whether the Keep radios chose Keep everything (true) or the Keep
     * table (false). A post that chose neither is refused under the radios
     * ($errors), never taken as a Keep table: null.
     *
     * @param callable(string): mixed $value
     * @param array<string, string>   $errors element name => message, added to
     */
    public static function keepChoice(callable $value, array &$errors): ?bool
    {
        $mode = $value(self::ELEMENTS['keep_mode']);
        if ($mode === 'everything') {
            return true;
        }
        if ($mode === 'table') {
            return false;
        }
        $errors[self::ELEMENTS['keep_mode']] = self::KEEP_MODE_NONE;

        return null;
    }

    /**
     * Add job's Save, after Plesk's form (with its forgery token) is valid:
     * every refusal under its field and nothing stored, or jobs.php add
     * with the payload the form made, through $jobsPhp, and its answer.
     *
     * The check at Save (SCREENS-4 3f): once every field can be saved, a
     * job whose choice lists items, has an Except or takes the
     * subscriptions that have Relical switched on asks coverage.php once
     * ($coverage: `count <kind>` with the choice's items and Except) and
     * is refused under the radios when Except leaves none of a count
     * above 0, or when a chip is one Plesk no longer has; when the count
     * cannot be had the save goes on. A switched-on job saved while its
     * count is 0 comes back with level `warning` and J15 (section 9).
     *
     * @param callable(string): mixed $value        the form's value of an element name
     * @param list<string>            $destinations the ids of the destination records
     * @param callable(list<string>): array{code: int, data: ?array<mixed>, stdout: string, stderr: string, timed_out: bool} $jobsPhp runs jobs.php as root with these arguments
     * @param ?callable(list<string>): array{code: int, data: ?array<mixed>, stdout: string, stderr: string, timed_out: bool} $coverage runs coverage.php as root; null asks nothing
     * @return array{stored: bool, errors: array<string, string>, level: string, message: string, id: string, name: string}
     */
    public static function saveNew(callable $value, array $destinations, string $actor, callable $jobsPhp, ?callable $coverage = null): array
    {
        $errors = [];
        $runs = self::formRuns($value, $errors);
        $everything = self::keepChoice($value, $errors);
        try {
            // A refused Runs or Keep choice stops the save below ($errors);
            // the other fields' refusals are shown with it. A Back up, a
            // Subscriptions or a part no screen offers refuses the whole
            // save here, as a bad payload does.
            $posted = self::posted($value, $runs, $everything ?? false);
            $errors = self::errorElements(BackupJobRules::errors($posted, $destinations), $posted['keep']) + $errors;
            $payload = self::addPayload($posted);
            // Read as jobs.php reads it: a payload past what crosses
            // mod_wrapper (BackupJobRules::PAYLOAD_MAX) is refused here,
            // before the check at Save asks anything. More picks than a
            // job holds are refused under Subscriptions in plain words
            // first (BackupJobRules::PICKS_TOO_MANY), so the payload's
            // words are only the last guard.
            if (($errors[self::ELEMENTS['covers']] ?? '') !== BackupJobRules::PICKS_TOO_MANY) {
                BackupJobRules::addPayload($payload);
            }
        } catch (Throwable $e) {
            // One full stop, whether the refusal ends with one (BACK_UP_BAD) or not.
            return self::refused(rtrim(ucfirst($e->getMessage()), '.') . '.');
        }
        if ($errors !== [] || $everything === null) {
            return ['stored' => false, 'errors' => $errors, 'level' => '', 'message' => '', 'id' => '', 'name' => ''];
        }
        $check = $coverage === null ? ['refused' => [], 'none_switched_on' => false] : self::checkAtSave($posted['covers'], $posted['except'], $coverage);
        if ($check['refused'] !== []) {
            return ['stored' => false, 'errors' => [self::ELEMENTS['covers'] => implode(' ', $check['refused'])], 'level' => '', 'message' => '', 'id' => '', 'name' => ''];
        }
        $outcome = self::answer($jobsPhp(['add', $actor, $payload]), $posted['keep']);
        if ($outcome['stored'] && $check['none_switched_on']) {
            $outcome['level'] = 'warning';
            $outcome['message'] = self::noneSwitchedOn($outcome['name']);
        }

        return $outcome;
    }

    /**
     * The check at Save (SCREENS-4 3f) of a job's Subscriptions and
     * Except: nothing is asked for the whole server without Except;
     * otherwise coverage.php `count <kind>` once, with the choice's items
     * (--plan, --client or --subscription) and Except (--except). The
     * refusals, in this order: each chip Plesk no longer has (the
     * answer's `unknown`, the choice's list first, then Except's), then
     * Except that leaves none of a count above 0. A failed call, one that
     * timed out, or an answer that is no count refuses nothing and is no
     * 0 (the save goes on; open point 11); nor is a count beside a
     * non-empty `skipped` (webspaces Plesk could not report), which gives
     * neither Except-leaves-none nor J15.
     *
     * @param array{kind: string, items: list<string>} $covers
     * @param list<string>                             $except
     * @param callable(list<string>): array{code: int, data: ?array<mixed>, stdout: string, stderr: string, timed_out: bool} $coverage
     * @return array{refused: list<string>, none_switched_on: bool}
     */
    public static function checkAtSave(array $covers, array $except, callable $coverage): array
    {
        $kind = $covers['kind'];
        $none = ['refused' => [], 'none_switched_on' => false];
        if ($kind !== 'switched_on' && $covers['items'] === [] && $except === []) {
            return $none;
        }
        $flag = ['plans' => '--plan', 'clients' => '--client', 'subscriptions' => '--subscription'][$kind] ?? '';
        $args = ['count', $kind];
        foreach ($covers['items'] as $guid) {
            array_push($args, $flag, $guid);
        }
        foreach ($except as $guid) {
            array_push($args, '--except', $guid);
        }
        Command::coverageArgs($args);
        $result = $coverage($args);
        $data = $result['data'];
        if ($result['code'] !== 0 || $result['timed_out'] || !is_array($data) || array_key_exists('error', $data)
            || !is_array($data['counts'] ?? null) || !is_int($data['counts'][$kind] ?? null) || !is_int($data['except'] ?? null)) {
            return $none;
        }
        $count = $data['counts'][$kind];
        $refused = [];
        $unknown = is_array($data['unknown'] ?? null) ? $data['unknown'] : [];
        foreach (array_unique([$kind, 'except']) as $list) {
            if (isset(self::GONE[$list]) && is_array($unknown[$list] ?? null) && $unknown[$list] !== []) {
                $refused[] = self::GONE[$list];
            }
        }
        // A webspace Plesk could not report is in no count, so beside a
        // skipped list a count of 0 is no 0: neither refusal nor J15.
        $whole = !is_array($data['skipped'] ?? null) || $data['skipped'] === [];
        if ($whole && $count === 0 && $data['except'] > 0) {
            $refused[] = self::EXCEPT_LEAVES_NONE;
        }

        return ['refused' => $refused, 'none_switched_on' => $whole && $refused === [] && $kind === 'switched_on' && $count === 0];
    }

    /**
     * Save on the page of one job: the new name and Runs, from the revision
     * the page was built from, through jobs.php set.
     *
     * @param callable(string): mixed $value
     * @param array<string, mixed>    $record the job as the page was built
     * @param callable(list<string>): array{code: int, data: ?array<mixed>, stdout: string, stderr: string, timed_out: bool} $jobsPhp
     * @return array{stored: bool, errors: array<string, string>, level: string, message: string, id: string, name: string}
     */
    public static function saveJob(callable $value, array $record, string $actor, callable $jobsPhp): array
    {
        $errors = [];
        $runs = self::formRuns($value, $errors);
        if ($errors !== []) {
            return ['stored' => false, 'errors' => $errors, 'level' => '', 'message' => '', 'id' => '', 'name' => ''];
        }
        $rev = $value(self::REV_ELEMENT);
        try {
            $payload = self::setPayload(is_string($rev) && ctype_digit($rev) ? (int) $rev : 0, is_string($name = $value(self::ELEMENTS['name'])) ? $name : '', $runs, self::postedLeaveOutLogs($value, $record));
        } catch (Throwable $e) {
            return self::refused(ucfirst($e->getMessage()) . '.');
        }

        return self::answer($jobsPhp(['set', (string) $record['id'], $actor, $payload]), []);
    }

    /**
     * The form's values, but only of the fields the post carries: Plesk's
     * form gives an unposted tick its unticked value, and a saved job's
     * page must tell "not posted" (keep the saved value) from "unticked"
     * (SCREENS-3 7b).
     *
     * @param callable(string): mixed $value the form's value of an element name
     * @param array<string, mixed>    $post  the request's POST
     * @return callable(string): mixed
     */
    public static function postedOnly(callable $value, array $post): callable
    {
        return static fn (string $element): mixed => array_key_exists($element, $post) ? $value($element) : null;
    }

    /**
     * Leave out log files as a saved job's page sends it (SCREENS-3 7b):
     * the tick while the job may change it, the saved value where the page
     * has no tick (a job without Website files) or where the post carries
     * no such field at all.
     *
     * @param callable(string): mixed $value
     * @param array<string, mixed>    $record
     */
    public static function postedLeaveOutLogs(callable $value, array $record): bool
    {
        $posted = $value(self::ELEMENTS['leave_out_logs']);
        if ($posted === null || !in_array('leave_out_logs', BackupJobRules::changeable($record), true)) {
            return (bool) $record['leave_out_logs'];
        }

        return in_array(is_string($posted) ? $posted : '', ['1', 'on', 'true'], true);
    }

    /**
     * Turn off or Turn on (POST only): nothing is read or changed unless
     * Plesk's form, with its forgery token, is valid ($formValid). Then
     * jobs.php turn-off or turn-on, from the revision the page was built
     * from ($rev), and the message for the page (level '' when there is
     * none).
     *
     * @param array<string, mixed> $record
     * @param callable(list<string>): array{code: int, data: ?array<mixed>, stdout: string, stderr: string, timed_out: bool} $jobsPhp
     * @return array{level: string, message: string}
     */
    public static function switchJob(bool $formValid, bool $on, array $record, mixed $rev, string $actor, callable $jobsPhp): array
    {
        if (!$formValid) {
            return ['level' => '', 'message' => ''];
        }
        $name = (string) $record['name'];
        $payload = (string) json_encode(['rev' => is_string($rev) && ctype_digit($rev) ? (int) $rev : 0]);
        $result = $jobsPhp([$on ? 'turn-on' : 'turn-off', (string) $record['id'], $actor, $payload]);
        if ($result['code'] !== 0 || !is_array($result['data']) || ($result['data']['ok'] ?? false) !== true) {
            return ['level' => 'error', 'message' => self::notSwitched($name, $on, DestinationsView::refusal(RootScripts::error($result)))];
        }

        return ['level' => 'info', 'message' => $on ? self::turnedOn($name) : self::turnedOff($name)];
    }

    /**
     * Each refused field and the element its message stands under: the
     * refusals of BackupJobRules, word for word, with Keep's under the count
     * that is wrong, or, when every count is 0, under the years row, the
     * last row that is always shown (the newest row shows only above 0,
     * SCREENS-3 6g). J5, which jobs.php set gives under `runs`, stands under
     * the Run this job select (7c).
     *
     * @param array<string, string> $errors BackupJobRules::errors() or jobs.php's `errors`
     * @param array<string, mixed>  $keep   the posted counts
     * @return array<string, string> element name => message
     */
    public static function errorElements(array $errors, array $keep): array
    {
        $out = [];
        foreach ($errors as $field => $message) {
            if ($field === 'runs') {
                $out[self::ELEMENTS['runs_every']] = $message;
                continue;
            }
            if ($field !== 'keep') {
                $out[self::ELEMENTS[$field] ?? self::ELEMENTS['name']] = $message;
                continue;
            }
            $bad = [];
            foreach (self::KEEP_ELEMENTS as $tier => $element) {
                if (preg_match('/^[0-9]{1,3}$/D', trim((string) ($keep[$tier] ?? ''))) !== 1) {
                    $bad[] = $element;
                }
            }
            if ($bad === []) {
                $out[self::KEEP_ELEMENTS['yearly']] = $message;
            }
            foreach ($bad as $element) {
                $out[$element] = BackupJobRules::KEEP_RANGE;
            }
        }

        return $out;
    }

    /** jobs.php add's payload: printable ASCII JSON (non-ASCII escaped as \u). */
    public static function addPayload(array $posted): string
    {
        return (string) json_encode($posted, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    /**
     * jobs.php set's payload: the revision the page was built from, the
     * new name, the Runs (null for "Only when I press Run now") and Leave
     * out log files (the saved value while the page has no tick for it).
     *
     * @param ?array<string, int|string> $runs
     */
    public static function setPayload(int $rev, string $name, ?array $runs, bool $leaveOutLogs): string
    {
        return (string) json_encode(['rev' => $rev, 'name' => $name, 'runs' => $runs, 'leave_out_logs' => $leaveOutLogs], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    /**
     * What Add a job's page script needs: the element names, the order of
     * the rows, the Keep boxes in the order of the Keep row with the words
     * after each, the rows that hide (hours, newest) and the hours count
     * Hourly sets, the boxes that belong under a radio of Back up, the
     * parts this version builds (the ticks it may un-grey), More options
     * with the Leave out row, and Save and run now. The Subscriptions row
     * has a script and a config of its own (subscriptionsScript()).
     */
    public static function formScript(): array
    {
        $units = [];
        foreach (array_keys(self::KEEP_ELEMENTS) as $tier) {
            $units[$tier] = self::keepUnitId($tier);
        }

        return [
            'names' => self::ELEMENTS + self::KEEP_ELEMENTS,
            'order' => self::FORM_ORDER,
            'keep' => self::KEEP_ELEMENTS,
            'units' => $units,
            // The hours row shows while Hourly is chosen or when its count
            // was above 0 as the page opened; the newest row only then
            // (6g). Choosing Hourly sets an hours count of 0 to 24.
            'hideable' => ['hourly', 'last'],
            'hourly' => ['every' => 'hours', 'count' => (string) self::HOURLY_KEEP],
            // Keep every backup greys the six sentences with the shared grey.
            'greyed' => NotAvailable::NOTE_CLASS,
            'backUp' => ['boxes' => ['whole' => 'relical-job-whole', 'parts' => 'relical-job-parts'], 'built' => BackupJobRules::BUILT_SOURCES],
            'more' => self::moreScript(),
            'destinationNone' => 'relical-job-destination-none',
            'saveRun' => ['id' => 'relical-save-run', 'label' => self::SAVE_RUN],
        ];
    }

    /** The id of the words after a Keep box (6g), our own markup that the script sets after the box. */
    public static function keepUnitId(string $tier): string
    {
        return 'relical-keep-unit-' . $tier;
    }

    /**
     * What a saved job's page script needs: the element names, the order of
     * its rows, More options with the Leave out row, and for the J5 hint
     * under the Run this job select (7c) the saved every ("none" without
     * Runs), whether the job keeps every backup and its hours count. The
     * hint only warns: jobs.php set's refusal is the rule.
     *
     * @param array<string, mixed> $record
     */
    public static function jobScript(array $record): array
    {
        $keep = (array) $record['keep'];

        return [
            // Only what this page's script looks up: Keep and the ticks are
            // no fields of a saved job.
            'names' => ['name' => self::ELEMENTS['name'], 'leave_out_logs' => self::ELEMENTS['leave_out_logs'], 'runs_every' => self::ELEMENTS['runs_every']],
            'order' => self::JOB_ORDER,
            'more' => self::moreScript(),
            'j5' => [
                'every' => is_array($record['runs'] ?? null) ? (string) $record['runs']['every'] : self::RUNS_NONE,
                'everything' => ($keep['everything'] ?? false) === true,
                'hourly' => (int) ($keep['hourly'] ?? 0),
                'message' => BackupJobRules::HOURLY_NOT_KEPT,
            ],
            'j5Hint' => 'relical-runs-j5',
        ];
    }

    /** The box of our own markup that stands under each Subscriptions radio. */
    public static function coversBoxes(): array
    {
        $boxes = [];
        foreach (array_keys(self::COVERS_MODES) as $value) {
            $boxes[$value] = 'relical-job-covers-' . str_replace('_', '-', $value);
        }

        return $boxes;
    }

    /** The pickers of Add a job's Subscriptions row (SCREENS-4 3c): the three choices that take chips, and Except. */
    public const PICKERS = ['plans', 'clients', 'subscriptions', 'except'];

    /**
     * The ids of the Subscriptions row (SCREENS-4 3a to 3e), our own
     * markup: per choice the node that stands on its radio's line
     * (`line`; for a choice with a picker its button and its count line
     * `countLine`), the count, Show them, its list and the helper that takes
     * 3b's second sentence; per picker its box, the button that opens it,
     * the search box, the matches and the chips; the Except line; the
     * switch help.
     *
     * @return array{kinds: array<string, array{line: string, countLine: string, count: string, show: string, list: string, help: string}>, pickers: array<string, array{box: string, button: string, search: string, matches: string, chips: string}>, except: array{line: string, count: string, help: string}, switch: array{how: string, box: string}}
     */
    public static function subscriptionIds(): array
    {
        $kinds = [];
        foreach (array_keys(self::COVERS_MODES) as $kind) {
            $d = str_replace('_', '-', $kind);
            $server = $kind === 'server';
            $kinds[$kind] = [
                'line' => $server ? 'relical-job-count-line' : (isset(self::COVERS_CHOOSE[$kind]) ? 'relical-job-line-' . $d : 'relical-job-count-line-' . $d),
                'countLine' => $server ? 'relical-job-count-line' : 'relical-job-count-line-' . $d,
                'count' => $server ? 'relical-job-count' : 'relical-job-count-' . $d,
                'show' => $server ? 'relical-job-show-them' : 'relical-job-show-them-' . $d,
                'list' => 'relical-job-list-' . $d,
                'help' => 'relical-job-help-' . $d,
            ];
        }
        $pickers = [];
        foreach (self::PICKERS as $picker) {
            $pickers[$picker] = [
                'box' => 'relical-job-picker-' . $picker,
                'button' => $picker === 'except' ? 'relical-job-except-button' : 'relical-job-choose-' . $picker,
                'search' => 'relical-job-search-' . $picker,
                'matches' => 'relical-job-matches-' . $picker,
                'chips' => 'relical-job-chips-' . $picker,
            ];
        }

        return [
            'kinds' => $kinds,
            'pickers' => $pickers,
            'except' => ['line' => 'relical-job-except', 'count' => 'relical-job-except-count', 'help' => 'relical-job-except-help'],
            'switch' => ['how' => 'relical-switch-how', 'box' => 'relical-switch-help'],
        ];
    }

    /**
     * What the Subscriptions row's script needs (SCREENS-4 3a to 3e): the
     * action jobs/coverage ($url) and the fields it posts, the radios and
     * the four hidden elements the chips are written into, the ids of
     * subscriptionIds() and the boxes under the radios, and every word the
     * script writes, so the script's own text holds none.
     */
    public static function subscriptionsScript(string $url): array
    {
        return [
            'url' => $url,
            'post' => ['op' => self::COVERAGE_OP, 'kind' => self::COVERAGE_KIND, 'picker' => self::COVERAGE_PICKER],
            'covers' => self::ELEMENTS['covers'],
            'lists' => [
                'plans' => self::ELEMENTS['covers_plans'],
                'clients' => self::ELEMENTS['covers_clients'],
                'subscriptions' => self::ELEMENTS['covers_subscriptions'],
                'except' => self::ELEMENTS['except'],
            ],
            'ids' => self::subscriptionIds(),
            'choice' => 'relical-job-covers-choice',
            'boxes' => self::coversBoxes(),
            'help' => self::COVERS_HELP,
            'wait' => self::COVERAGE_WAIT_MS,
            'settle' => self::COVERAGE_SETTLE_MS,
            'matchLimit' => self::MATCH_LIMIT,
            'greyed' => NotAvailable::NOTE_CLASS,
            'pills' => ['zero' => 'relical-pill relical-pill-warn', 'locked' => 'relical-pill relical-pill-info'],
            'words' => [
                'counting' => self::COUNTING,
                'separator' => self::COUNT_SEPARATOR,
                'one' => self::COUNT_ONE,
                'many' => self::COUNT_MANY,
                'show' => self::SHOW_THEM,
                'hide' => self::HIDE_THEM,
                'failed' => self::COUNT_FAILED,
                'what' => self::COUNT_FAILED_WHAT,
                'unreachable' => self::NEXT_RUNS_UNREACHABLE,
                'columns' => self::LIST_COLUMNS,
                'locked' => self::LIST_LOCKED,
                'lockedLine' => self::LIST_LOCKED_LINE,
                'moreOne' => self::LIST_MORE_ONE,
                'more' => self::LIST_MORE,
                'totalOne' => self::ITEMS_TOTAL_ONE,
                'total' => self::ITEMS_TOTAL,
                'listFailed' => self::LIST_FAILED,
                'matchMoreOne' => self::MATCH_MORE_ONE,
                'matchMore' => self::MATCH_MORE,
                'matchNone' => self::MATCH_NONE,
                'remove' => self::CHIP_REMOVE,
                'notInChoice' => self::CHIP_NOT_IN_CHOICE,
                'gone' => self::CHIP_GONE,
                'cross' => self::CHIP_CROSS,
                'leftOutOne' => self::EXCEPT_LEFT_OUT_ONE,
                'leftOut' => self::EXCEPT_LEFT_OUT,
                'exceptHelp' => self::EXCEPT_HELP,
                'exceptNotUsed' => self::EXCEPT_NOT_USED,
            ],
        ];
    }

    /** More options: the link-button, its box and the Leave out row inside it. */
    private static function moreScript(): array
    {
        return ['button' => 'relical-job-more', 'box' => 'relical-job-more-box', 'logs' => 'relical-job-logs'];
    }

    /**
     * What the Run this job row's script needs: the select, the fields in
     * the row's order and which each choice shows; and for the Next runs
     * line and the result line, the action that asks the core
     * (jobs/next-runs, $url), the job on a saved job's page ($jobId), the
     * fields a request sends, the lines it fills and their words while it
     * waits and when it cannot be had.
     */
    public static function runsScript(string $url = '', string $jobId = ''): array
    {
        return [
            'every' => self::ELEMENTS['runs_every'],
            'none' => self::RUNS_NONE,
            'fields' => self::RUNS_ELEMENTS,
            'shows' => self::RUNS_SHOWS,
            'url' => $url,
            'jobId' => $jobId,
            // The words and selects of one phrase stay together (SCREENS-4 V9).
            'groups' => self::RUNS_GROUPS,
            'send' => array_merge(self::RUNS_ELEMENTS, [self::ELEMENTS['keep_mode']], array_values(self::KEEP_ELEMENTS)),
            'lines' => ['next' => 'relical-next-runs', 'never' => 'relical-never-runs', 'result' => 'relical-keep-result'],
            // The line under Keep is empty while a Keep field carries a field error (SCREENS-4 V7).
            'keep' => self::keepFields(),
            'keepRow' => 'relical-job-keep',
            'waiting' => self::NEXT_RUNS_WAITING,
            'failed' => self::NEXT_RUNS_FAILED,
            'resultFailed' => self::RESULT_FAILED,
            'unreachable' => self::NEXT_RUNS_UNREACHABLE,
        ];
    }

    // ----- Next runs and the result line (SCREENS-3 6e, 6g) -----

    /**
     * "Time zone: UTC, the server's.": the zone of the page's zone line
     * ("Server time: {zone}", DestinationsView::zoneLine) without its
     * "Server time: " (6e line 1).
     */
    public static function runsZone(string $zoneLine): string
    {
        $prefix = 'Server time: ';

        return sprintf(self::RUNS_ZONE, str_starts_with($zoneLine, $prefix) ? substr($zoneLine, strlen($prefix)) : $zoneLine);
    }

    /**
     * A time in the list form of "Dates and times" (SCREENS-3): "today
     * 01:00", another day of this year "Fri 13 Nov 01:00", another year
     * "Fri 1 Jan 2027 01:00". $t is shown in its own offset, the wall
     * time the core wrote, and "today" and "this year" are worked out
     * against $now in that same offset: never PHP's zone, never the
     * browser's.
     */
    public static function listTime(DateTimeImmutable $t, DateTimeImmutable $now): string
    {
        $now = $now->setTimezone($t->getTimezone());
        if ($t->format('Y-m-d') === $now->format('Y-m-d')) {
            return 'today ' . $t->format('H:i');
        }

        return $t->format($t->format('Y') === $now->format('Y') ? 'D j M H:i' : 'D j M Y H:i');
    }

    /**
     * A recorded time (UTC, as the records and the report write it) in
     * the list form (listTime()) in the server's zone $zone: the time of
     * a list cell or a tile (SCREENS-4 V5). "" when it cannot be read.
     */
    public static function listTimeOf(string $utc, DateTimeZone $zone, DateTimeImmutable $now): string
    {
        try {
            return self::listTime((new DateTimeImmutable($utc))->setTimezone($zone), $now);
        } catch (Throwable $e) {
            return '';
        }
    }

    /** {runs} of the result line (6g): "daily runs", "hourly runs", "runs every 6 hours", "weekly runs", "monthly runs". */
    public static function runsWords(array $runs): string
    {
        return match ($runs['every'] ?? '') {
            'hours' => (int) $runs['hours'] === 1 ? 'hourly runs' : sprintf('runs every %d hours', (int) $runs['hours']),
            'weekly' => 'weekly runs',
            'monthly' => 'monthly runs',
            default => 'daily runs',
        };
    }

    /**
     * {age} of the result line (6g), from whole hours: under 2 days "{h}
     * hours old" ("1 hour old"); 2 to 60 days "{d} days old"; then
     * "about {m} months old" with m the days over 30.4 rounded, or "about
     * a year old" from 12. Hours and days are whole, rounded down.
     */
    public static function age(int $hours): string
    {
        if ($hours < 48) {
            return $hours === 1 ? '1 hour old' : sprintf('%d hours old', $hours);
        }
        $days = intdiv($hours, 24);
        if ($days <= 60) {
            return sprintf('%d days old', $days);
        }
        $months = (int) round($days / 30.4);

        return $months >= 12 ? 'about a year old' : sprintf('about %d months old', $months);
    }

    /**
     * The result line under Keep (6g), from the Keep as the page holds it
     * and the core's numbers: Keep every backup's line; a box that is not
     * a whole number from 0 to 999; every count 0; Run now only; the
     * numbers ("After a year of ..."), with the day sentence for Hourly
     * without an hours line but with days; or, without numbers, that they
     * could not be worked out. The page never counts backups itself.
     *
     * @param ?array<string, mixed>      $keep the six counts (an int each, null for a box that is no whole number from 0 to 999) and everything; null when neither radio is chosen
     * @param ?array<string, int|string> $runs null for "Only when I press Run now"
     */
    public static function resultLine(?array $keep, ?array $runs, ?int $kept, ?int $oldestHours): string
    {
        if ($keep === null) {
            return self::KEEP_MODE_NONE;
        }
        if (($keep['everything'] ?? false) === true) {
            return self::KEEP_EVERYTHING_LINE;
        }
        $counts = [];
        foreach (BackupJobRules::KEEP_KEYS as $tier) {
            $count = array_key_exists($tier, $keep) ? $keep[$tier] : 0;
            if (!is_int($count) || $count < 0 || $count > BackupJobRules::KEEP_MAX) {
                return self::RESULT_BAD_BOX;
            }
            $counts[$tier] = $count;
        }
        if (array_sum($counts) === 0) {
            return BackupJobRules::KEEP_ZERO;
        }
        if ($runs === null) {
            return self::RESULT_RUN_NOW;
        }
        if ($kept === null || $kept < 1 || ($kept > 1 && $oldestHours === null)) {
            return self::RESULT_FAILED;
        }
        $line = $kept === 1
            ? sprintf(self::RESULT_ONE, self::runsWords($runs))
            : sprintf(self::RESULT_MANY, self::runsWords($runs), $kept, self::age((int) $oldestHours));
        if (($runs['every'] ?? '') === 'hours' && $counts['hourly'] === 0 && $counts['daily'] > 0) {
            $line .= self::RESULT_DAY;
        }

        return $line;
    }

    /**
     * The Next runs line and the result line for the values a form holds
     * (as it opens, after a refused post, or as jobs/next-runs posts
     * them), from one call of the core's `relical next-runs` through
     * cli.php ($cli): `next-runs --runs <the Runs as JSON>`, and `--keep
     * <the Keep as JSON>` when the Keep is a table the core takes (contract
     * 0.4.0, "The next runs of a schedule"). The core works out every time
     * and count in the server's zone; the year of the result line ends at
     * the first slot after now, on Add a job and on a saved job's page
     * alike. $savedKeep is the saved job's Keep on its page (its Keep is
     * no field there), null on Add a job. With "Only when I press Run
     * now" nothing is asked. While the job is off ($off, a saved job whose
     * record is not enabled) the Next runs line says they are its runs
     * once it is turned on (SCREENS-4 C17).
     *
     * @param callable(string): mixed $value the form's value of an element name
     * @param ?array<string, mixed>   $savedKeep
     * @param callable(list<string>): array{code: int, data: ?array<mixed>, stdout: string, stderr: string, timed_out: bool} $cli runs cli.php as root
     * @return array{ok: bool, slots: list<string>, kept: ?int, oldest_hours: ?int, next_runs: string, never: bool, result: string, message: string}
     */
    public static function forecast(callable $value, ?array $savedKeep, callable $cli, DateTimeImmutable $now, bool $off = false): array
    {
        $errors = [];
        $runs = self::formRuns($value, $errors);
        $keep = $savedKeep !== null ? self::savedCounts($savedKeep) : self::formKeep($value);
        $out = ['ok' => true, 'slots' => [], 'kept' => null, 'oldest_hours' => null, 'next_runs' => '', 'never' => false, 'result' => '', 'message' => ''];
        if ($errors !== []) {
            return self::forecastFailed($out, lcfirst(rtrim((string) reset($errors), '.')), $keep, BackupJobRules::DEFAULT_RUNS);
        }
        if ($runs === null) {
            return array_merge($out, ['never' => true, 'result' => self::resultLine($keep, null, null, null)]);
        }
        $args = ['next-runs', '--runs', (string) json_encode($runs, JSON_UNESCAPED_SLASHES)];
        $keepJson = self::keepArgument($keep);
        if ($keepJson !== null) {
            array_push($args, '--keep', $keepJson);
        }
        $answer = self::nextRunsAnswer($cli($args), $keepJson !== null);
        if (is_string($answer)) {
            return self::forecastFailed($out, $answer, $keep, $runs);
        }
        $slots = array_map(static fn (DateTimeImmutable $slot): string => self::listTime($slot, $now), $answer['slots']);

        return array_merge($out, [
            'slots' => $slots,
            'kept' => $answer['kept'],
            'oldest_hours' => $answer['oldest_hours'],
            'next_runs' => sprintf($off ? self::NEXT_RUNS_OFF : self::NEXT_RUNS, implode(' · ', $slots)),
            'result' => self::resultLine($keep, $runs, $answer['kept'], $answer['oldest_hours']),
        ]);
    }

    /**
     * jobs/next-runs (POST only): the answer the page's script shows,
     * as JSON. Nothing is read or run unless Plesk's form, with its
     * forgery token, is valid ($formValid). With `job_id` (a saved job's
     * page) the saved Keep is read through jobs.php get ($record, null when
     * the job cannot be read), and the record says whether the job is off
     * (forecast()'s $off). `seq` comes back as posted, so the page
     * uses only the answer to its latest request.
     *
     * @param callable(string): mixed            $value  the posted value of a field
     * @param callable(string): ?array<string, mixed> $record the saved job of an id
     * @param callable(list<string>): array{code: int, data: ?array<mixed>, stdout: string, stderr: string, timed_out: bool} $cli
     * @return array<string, mixed>
     */
    public static function nextRuns(bool $formValid, callable $value, callable $record, callable $cli, DateTimeImmutable $now): array
    {
        $seq = $value('seq');
        $seq = is_string($seq) && preg_match('/^[0-9]{1,9}$/D', $seq) === 1 ? (int) $seq : 0;
        $out = ['ok' => true, 'slots' => [], 'kept' => null, 'oldest_hours' => null, 'next_runs' => '', 'never' => false, 'result' => '', 'message' => ''];
        if (!$formValid) {
            $forecast = self::forecastFailed($out, self::NEXT_RUNS_REFUSED, null, null);
        } else {
            $savedKeep = null;
            $off = false;
            $id = $value(self::RUN_ELEMENT);
            $reason = '';
            if (is_string($id) && $id !== '') {
                try {
                    $saved = $record(BackupJobRules::id($id));
                } catch (InvalidArgumentException $e) {
                    $saved = null;
                }
                if (is_array($saved) && is_array($saved['keep'] ?? null)) {
                    $savedKeep = $saved['keep'];
                    $off = ($saved['enabled'] ?? true) === false;
                } else {
                    $reason = 'the job could not be read';
                }
            }
            $forecast = $reason !== '' ? self::forecastFailed($out, $reason, null, null) : self::forecast($value, $savedKeep, $cli, $now, $off);
        }
        if (!$forecast['ok']) {
            return ['ok' => false, 'seq' => $seq, 'message' => $forecast['message'], 'next_runs' => $forecast['next_runs'], 'never' => $forecast['never'], 'result' => $forecast['result']];
        }

        return ['ok' => true, 'seq' => $seq] + array_diff_key($forecast, ['ok' => true, 'message' => true]);
    }

    /**
     * jobs/coverage (POST only): the live count, list or picker items of
     * Add a job, as JSON (SCREENS-4 3b, 3c). Nothing runs unless Plesk's
     * form, with its forgery token, is valid ($formValid). The posted
     * `op`, `kind` and `picker` and the four lists of COVERAGE_LISTS
     * become coverage.php's arguments, one GUID an argument
     * (Command::coverageArgs()); a post no page sends (a list that is not
     * lower-case GUIDs joined by ",", an operation, kind or picker the
     * script does not take) is refused and runs nothing, never filtered.
     * $run runs coverage.php as root (the controller gives it
     * Overview::TIMEOUT). `seq` comes back as posted, so the page uses
     * only the answer to its latest request.
     *
     * Answers {ok: true, seq, ...coverage.php's answer} or {ok: false,
     * seq, reason}: `reason` NEXT_RUNS_REFUSED for a refused token, else
     * the error with "refused: " and its end stop taken off and its first
     * letter small; the page composes the sentence.
     *
     * @param callable(string): mixed $value the posted value of a field
     * @param callable(list<string>): array{code: int, data: ?array<mixed>, stdout: string, stderr: string, timed_out: bool} $run
     * @return array<string, mixed>
     */
    public static function coverage(bool $formValid, callable $value, callable $run): array
    {
        $seq = $value('seq');
        $seq = is_string($seq) && preg_match('/^[0-9]{1,9}$/D', $seq) === 1 ? (int) $seq : 0;
        if (!$formValid) {
            return ['ok' => false, 'seq' => $seq, 'reason' => self::NEXT_RUNS_REFUSED];
        }
        try {
            $args = self::coverageArgs($value);
        } catch (InvalidArgumentException $e) {
            return ['ok' => false, 'seq' => $seq, 'reason' => self::coverageReason($e->getMessage())];
        }
        $result = $run($args);
        if ($result['code'] === 0 && !$result['timed_out']) {
            $data = $result['data'];
            if (!is_array($data) || array_key_exists('error', $data)) {
                return ['ok' => false, 'seq' => $seq, 'reason' => 'the answer of coverage.php could not be read'];
            }

            return ['ok' => true, 'seq' => $seq] + $data;
        }

        return ['ok' => false, 'seq' => $seq, 'reason' => self::coverageReason(RootScripts::error($result))];
    }

    /**
     * coverage.php's arguments from the post.
     *
     * @param callable(string): mixed $value
     * @return list<string>
     * @throws InvalidArgumentException naming what was refused
     */
    private static function coverageArgs(callable $value): array
    {
        $text = static function (string $element) use ($value): ?string {
            $v = $value($element);

            return is_string($v) && $v !== '' ? $v : null;
        };
        $op = $text(self::COVERAGE_OP);
        $args = $op === null ? [] : [$op];
        if ($op === 'choices') {
            $picker = $text(self::COVERAGE_PICKER);
            if ($picker !== null) {
                $args[] = $picker;
            }
        }
        if ($op !== null && ($op !== 'choices' || end($args) === 'except')) {
            $kind = $text(self::COVERAGE_KIND);
            if ($kind !== null) {
                $args[] = $kind;
            }
        }
        foreach (self::COVERAGE_LISTS as $element => $flag) {
            $list = $value($element);
            if ($list === null || $list === '') {
                continue;
            }
            $guids = is_string($list) ? explode(',', $list) : [];
            if ($guids === [] || array_filter($guids, static fn (string $g): bool => !CoreRules::validGuid($g)) !== []) {
                throw new InvalidArgumentException(sprintf('%s must be GUIDs in lower case joined by ","', $element));
            }
            foreach ($guids as $guid) {
                array_push($args, $flag, $guid);
            }
        }
        Command::coverageArgs($args);

        return $args;
    }

    /** An error as the reason of 3b: without "refused: " and its end stop, its first letter small. */
    private static function coverageReason(string $error): string
    {
        $error = trim($error);
        if (str_starts_with($error, 'refused: ')) {
            $error = substr($error, strlen('refused: '));
        }

        return lcfirst(rtrim($error, '.'));
    }

    /**
     * Both lines when the next runs cannot be had: Next runs with the
     * reason, and the result line as far as the page can say it without
     * the core (a Keep it refuses, Keep every backup), else that the
     * number could not be worked out.
     *
     * @param array<string, mixed>       $out
     * @param ?array<string, mixed>      $keep
     * @param ?array<string, int|string> $runs
     */
    private static function forecastFailed(array $out, string $reason, ?array $keep, ?array $runs): array
    {
        $result = $keep === null ? self::RESULT_FAILED : self::resultLine($keep, $runs, null, null);

        return array_merge($out, ['ok' => false, 'message' => $reason, 'next_runs' => sprintf(self::NEXT_RUNS_FAILED, $reason), 'result' => $result]);
    }

    /** The Keep fields of Add a job: the two radios and the six boxes. */
    public static function keepFields(): array
    {
        return array_merge([self::ELEMENTS['keep_mode']], array_values(self::KEEP_ELEMENTS));
    }

    /**
     * A refusal is said once (SCREENS-4 V7): Add a job drawn after a
     * refused save has an empty line under Keep while a Keep field carries
     * a field error ($refused), since that error says what the line would.
     * After the next change of a Keep field the error goes and the page's
     * script writes the line again.
     *
     * @param array<string, mixed>   $forecast forecast()'s lines
     * @param callable(string): bool $refused  whether the form's element of that name carries a field error
     * @return array<string, mixed>
     */
    public static function keepSaidOnce(array $forecast, callable $refused): array
    {
        foreach (self::keepFields() as $element) {
            if ($refused($element)) {
                $forecast['result'] = '';
                break;
            }
        }

        return $forecast;
    }

    /**
     * next-runs' answer: its three slots (each with the offset of its own
     * slots_local, as the core wrote it) and, with --keep, kept and
     * oldest_hours; or why it could not be had.
     *
     * @param array{code: int, data: ?array<mixed>, stdout: string, stderr: string, timed_out: bool} $result
     * @return array{slots: list<DateTimeImmutable>, kept: ?int, oldest_hours: ?int}|string
     */
    private static function nextRunsAnswer(array $result, bool $withKeep): array|string
    {
        if ($result['code'] !== 0 || $result['timed_out']) {
            $error = RootScripts::error($result);

            return rtrim(str_starts_with($error, 'refused: ') ? substr($error, strlen('refused: ')) : $error, '.');
        }
        $data = $result['data'];
        $local = is_array($data) ? ($data['slots_local'] ?? null) : null;
        if (!is_array($local) || count($local) !== 3 || !array_is_list($local)) {
            return 'the answer of next-runs could not be read';
        }
        $slots = [];
        foreach ($local as $slot) {
            if (!is_string($slot) || preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(Z|[+-]\d{2}:\d{2})$/D', $slot) !== 1) {
                return 'the answer of next-runs could not be read';
            }
            try {
                $slots[] = new DateTimeImmutable($slot);
            } catch (Throwable $e) {
                return 'the answer of next-runs could not be read';
            }
        }
        $kept = $data['kept'] ?? null;
        $oldest = $data['oldest_hours'] ?? null;
        if ($withKeep && (!is_int($kept) || !is_int($oldest) || $kept < 1 || $oldest < 0)) {
            return 'the answer of next-runs could not be read';
        }

        return ['slots' => $slots, 'kept' => $withKeep ? $kept : null, 'oldest_hours' => $withKeep ? $oldest : null];
    }

    /**
     * The Keep as the form holds it, for the result line: the six counts
     * (keepCounts(): an unposted hours, years or newest box is 0; a box
     * that is no whole number from 0 to 999 is null) and everything, or
     * null when neither radio is chosen.
     *
     * @param callable(string): mixed $value
     * @return ?array<string, mixed>
     */
    private static function formKeep(callable $value): ?array
    {
        $mode = $value(self::ELEMENTS['keep_mode']);
        if ($mode === 'everything') {
            return array_fill_keys(BackupJobRules::KEEP_KEYS, 0) + ['everything' => true];
        }
        if ($mode !== 'table') {
            return null;
        }
        $keep = [];
        foreach (self::keepCounts($value) as $tier => $count) {
            $keep[$tier] = is_int($count) ? $count : (preg_match('/^[0-9]{1,3}$/D', $count) === 1 ? (int) $count : null);
        }

        return $keep + ['everything' => false];
    }

    /**
     * A saved Keep (a record's, a Keep written before years included) as
     * formKeep() gives it.
     *
     * @param array<string, mixed> $keep
     * @return array<string, mixed>
     */
    private static function savedCounts(array $keep): array
    {
        $out = [];
        foreach (BackupJobRules::KEEP_KEYS as $tier) {
            $out[$tier] = is_int($keep[$tier] ?? 0) ? (int) ($keep[$tier] ?? 0) : null;
        }

        return $out + ['everything' => ($keep['everything'] ?? false) === true];
    }

    /**
     * next-runs' --keep: the six counts and everything false as one JSON
     * object (Command::keepJson), only for a Keep table the core takes:
     * every count a whole number from 0 to 999 and one above 0. Keep every
     * backup, and a Keep the form refuses, ask for no numbers.
     *
     * @param ?array<string, mixed> $keep
     */
    private static function keepArgument(?array $keep): ?string
    {
        if ($keep === null || ($keep['everything'] ?? false) === true) {
            return null;
        }
        $counts = [];
        foreach (BackupJobRules::KEEP_KEYS as $tier) {
            $count = $keep[$tier] ?? null;
            if (!is_int($count) || $count < 0 || $count > BackupJobRules::KEEP_MAX) {
                return null;
            }
            $counts[$tier] = $count;
        }
        if (array_sum($counts) === 0) {
            return null;
        }

        return (string) json_encode($counts + ['everything' => false]);
    }

    // ----- messages -----

    /** After Save, on Add job and on the job page (SCREENS-4 section 9, J1). */
    public static function saved(string $name): string
    {
        return sprintf('Job %s saved.', $name);
    }

    /** J15 (SCREENS-4 section 9): a switched-on job saved while no subscription has Relical switched on. */
    public static function noneSwitchedOn(string $name): string
    {
        return sprintf(self::NONE_SWITCHED_ON, $name);
    }

    /** Under Add job's title after Duplicate (CONTENT C15, without its Start from sentence). */
    public static function filledFrom(string $name): string
    {
        return sprintf('Filled from the job %1$s. Saved, the new job backs up again on its own; it does not copy what %1$s has already stored.', $name);
    }

    /** After Turn off (SCREENS-3 section 10, J8). */
    public static function turnedOff(string $name): string
    {
        return sprintf('%s is off: it makes no new backups. What it stored stays restorable; nothing is deleted.', $name);
    }

    /** After Turn on. */
    public static function turnedOn(string $name): string
    {
        return sprintf('%s is on.', $name);
    }

    public static function notSwitched(string $name, bool $on, string $why): string
    {
        return sprintf('%s could not be turned %s: %s.', $name, $on ? 'on' : 'off', rtrim($why, '.'));
    }

    /** After Run now (SCREENS-3 section 10, J4). */
    public static function started(string $name): string
    {
        return sprintf('%s started. This page shows when it has finished.', $name);
    }

    /**
     * After Add a job stored a job (SCREENS-3 6j): with Save and run now
     * the stored job is started as Run now starts one (runNow(), with the
     * record id jobs.php gave back), else nothing starts. The job stays
     * stored either way; the answer says J1, J2 or J3.
     *
     * @param array{stored: bool, errors: array<string, string>, level: string, message: string, id: string, name: string} $outcome saveNew()'s answer, stored
     * @param callable(): array{known: bool, running: bool, jobs: list<string>, message: string} $locks
     * @param callable(): ?string $start starts the job; null when started, else why not
     * @return array{started: bool, level: string, message: string}
     */
    public static function afterAdd(array $outcome, bool $runNow, callable $locks, callable $start): array
    {
        $run = self::addedGoesToJob($runNow, $outcome)
            ? self::runNow(true, $outcome['id'], $outcome['name'], $locks, $start)
            : null;
        // saveNew() gives the level `warning` only with J15.
        $said = self::added($outcome['name'], $run, ($outcome['level'] ?? '') === 'warning');

        return ['started' => $run !== null && $run['started'], 'level' => $said['level'], 'message' => $said['message']];
    }

    /**
     * Where Add a job's answer leads (SCREENS-3 6j): to the stored job's
     * page after Save and run now, else (plain Save, or nothing stored) to
     * the Jobs list or back to the form.
     *
     * @param array{stored: bool, id: string} $outcome
     */
    public static function addedGoesToJob(bool $runNow, array $outcome): bool
    {
        return $runNow && $outcome['stored'] && $outcome['id'] !== '';
    }

    /**
     * The names of the jobs there are, for the name a blank Add a job opens
     * with (6b); none when the list could not be read.
     *
     * @param list<array<string, mixed>>|string $records
     * @return list<string>
     */
    public static function namesOf(array|string $records): array
    {
        $names = [];
        foreach (is_array($records) ? $records : [] as $record) {
            if (is_array($record) && is_string($record['name'] ?? null)) {
                $names[] = $record['name'];
            }
        }

        return $names;
    }

    /**
     * What a job added on Add a job says and at what level (SCREENS-3
     * section 10, SCREENS-4 section 9): J1 after Save ($run null), or J15
     * (warning) for a switched-on job while no subscription has Relical
     * switched on ($noneSwitchedOn); J2 after Save and run now when the
     * run started, J3 when it did not.
     *
     * @param ?array{level: string, message: string, started: bool} $run runNow()'s decision, null after plain Save
     * @return array{level: string, message: string}
     */
    public static function added(string $name, ?array $run, bool $noneSwitchedOn = false): array
    {
        if ($run === null) {
            return $noneSwitchedOn
                ? ['level' => 'warning', 'message' => self::noneSwitchedOn($name)]
                : ['level' => 'info', 'message' => self::saved($name)];
        }

        return [
            'level' => $run['started'] ? 'info' : 'error',
            // J2 and J3 begin with J1, whose full stop ends its sentence.
            'message' => self::saved($name) . ' ' . $run['message'],
        ];
    }

    public static function alreadyRunning(string $name): string
    {
        return sprintf('%s is running already. Press Run now again when it has finished.', $name);
    }

    public static function notStarted(string $name, string $why): string
    {
        return sprintf('%s could not be started: %s.', $name, rtrim($why, '.'));
    }

    // ----- reading the core and the root scripts -----

    /**
     * destinations.php list's answer (RootScripts::run): the destination
     * names by id, sorted naturally, or why they could not be read in the
     * built words of the Destinations tab. A read that failed is never
     * "no destination": only a read that succeeded with an empty list is.
     *
     * @param array{code: int, data: ?array<mixed>, stdout: string, stderr: string, timed_out: bool} $result
     * @return array{names: array<string, string>, error: string}
     */
    public static function destinationRead(array $result): array
    {
        if ($result['code'] !== 0 || $result['timed_out'] || !is_array($result['data']['destinations'] ?? null)) {
            return ['names' => [], 'error' => 'The destinations could not be read: ' . RootScripts::error($result)];
        }
        $names = [];
        foreach ($result['data']['destinations'] as $record) {
            if (is_array($record) && is_string($record['id'] ?? null) && is_string($record['name'] ?? null)) {
                $names[$record['id']] = $record['name'];
            }
        }
        uasort($names, 'strnatcasecmp');

        return ['names' => $names, 'error' => ''];
    }

    /**
     * The `jobs` of the core's report (contract 0.4.0 "Reading a job" and
     * "The report: on or off and the next run"), keyed by job id. A report
     * that cannot be read is no error of the page: `available` false and
     * the message say so.
     *
     * @return array{available: bool, message: string, jobs: array<string, array{ok: bool, failed: int, last_run: ?string, last_success: ?string, warning: string, rows: list<array<string, mixed>>, enabled: ?bool, next_run_local: ?string}>}
     */
    public static function results(int $code, string $stdout, bool $timedOut): array
    {
        $none = static fn (string $message): array => ['available' => false, 'message' => $message, 'jobs' => []];
        if ($timedOut) {
            return $none('The results of the job runs could not be read: the report did not finish in time.');
        }
        try {
            $data = json_decode($stdout, true, 32, JSON_THROW_ON_ERROR);
        } catch (Throwable $e) {
            $data = null;
        }
        if (!is_array($data)) {
            return $none(sprintf('The results of the job runs could not be read (exit %d).', $code));
        }
        if (is_string($data['error'] ?? null)) {
            return $none('The results of the job runs could not be read: ' . $data['error']);
        }
        $jobs = [];
        foreach (is_array($data['jobs'] ?? null) ? $data['jobs'] : [] as $entry) {
            if (!is_array($entry) || !is_string($entry['job'] ?? null)) {
                continue;
            }
            $jobs[$entry['job']] = [
                'ok' => ($entry['ok'] ?? false) === true,
                'failed' => is_int($entry['failed'] ?? null) ? max(0, $entry['failed']) : 0,
                'last_run' => is_string($entry['last_run'] ?? null) && $entry['last_run'] !== '' ? $entry['last_run'] : null,
                'last_success' => is_string($entry['last_success'] ?? null) && $entry['last_success'] !== '' ? $entry['last_success'] : null,
                'warning' => is_string($entry['warning'] ?? null) ? $entry['warning'] : '',
                'rows' => array_values(array_filter(is_array($entry['rows'] ?? null) ? $entry['rows'] : [], 'is_array')),
                'enabled' => is_bool($entry['enabled'] ?? null) ? $entry['enabled'] : null,
                'next_run_local' => is_string($entry['next_run_local'] ?? null) && $entry['next_run_local'] !== '' ? $entry['next_run_local'] : null,
            ];
        }

        return ['available' => true, 'message' => '', 'jobs' => $jobs];
    }

    /**
     * running.php's answer: whether a run holds relical.lock and which
     * jobs' locks are held.
     *
     * @param ?array<mixed> $data
     * @return array{known: bool, running: bool, jobs: list<string>, message: string}
     */
    public static function locks(?array $data, string $error): array
    {
        if (!is_array($data) || !is_bool($data['running'] ?? null)) {
            return ['known' => false, 'running' => false, 'jobs' => [], 'message' => 'Whether a run is in progress could not be read: ' . $error];
        }
        $jobs = array_values(array_filter(is_array($data['jobs'] ?? null) ? $data['jobs'] : [], static fn ($id): bool => is_string($id) && preg_match(BackupJobRules::ID, $id) === 1));

        return ['known' => true, 'running' => $data['running'], 'jobs' => $jobs, 'message' => ''];
    }

    /**
     * 'job' while job $id's own lock is held (it runs, or waits for a free
     * place under Jobs at once), else null. relical.lock is not asked: a
     * job's run no longer takes it (contract 0.4.0 "The repository lock"),
     * so the nightly 0.3.0 run holding it neither makes a job Running nor
     * holds back its Run now.
     */
    public static function busy(string $id, array $locks): ?string
    {
        return in_array($id, $locks['jobs'], true) ? 'job' : null;
    }

    /**
     * Run now's decision for job $id. Nothing is read or started unless Plesk's form,
     * with its forgery token, is valid ($formValid). Then the locks
     * (running.php, through $locks) are read: while this job's own lock is
     * held, or when they cannot be read, nothing starts;
     * else $start starts the run and answers null, or why it did not
     * start. The answer is the message for the page (level '' when there
     * is none) and whether the run was started.
     *
     * @param callable(): array{known: bool, running: bool, jobs: list<string>, message: string} $locks
     * @param callable(): ?string $start
     * @return array{level: string, message: string, started: bool}
     */
    public static function runNow(bool $formValid, string $id, string $name, callable $locks, callable $start): array
    {
        if (!$formValid) {
            return ['level' => '', 'message' => '', 'started' => false];
        }
        $held = $locks();
        if (!$held['known']) {
            return ['level' => 'error', 'message' => self::notStarted($name, $held['message']), 'started' => false];
        }
        if (self::busy($id, $held) !== null) {
            return ['level' => 'warning', 'message' => self::alreadyRunning($name), 'started' => false];
        }
        $why = $start();
        if ($why !== null) {
            return ['level' => 'error', 'message' => self::notStarted($name, $why), 'started' => false];
        }

        return ['level' => 'info', 'message' => self::started($name), 'started' => true];
    }

    /**
     * A pill's word and its colour class.
     *
     * @return array{word: string, class: string}
     */
    public static function pill(string $word): array
    {
        return ['word' => $word, 'class' => 'relical-pill-' . (self::PILLS[$word] ?? 'off')];
    }

    // ----- internals -----

    /**
     * @param array<string, string> $options
     * @param array<string, mixed> $attributes
     * @return array{name: string, type: string, label: string, value: mixed, required: bool, options: array<string, string>, description: string, attributes: array<string, mixed>}
     */
    private static function field(string $name, string $type, string $label, mixed $value, bool $required, array $options = [], string $description = '', array $attributes = []): array
    {
        return [
            'name' => $name, 'type' => $type, 'label' => $label, 'value' => $value, 'required' => $required,
            'options' => $options, 'description' => $description, 'attributes' => $attributes,
        ];
    }

    /**
     * The Next run cell of the Jobs list (SCREENS-3 8c): the pill Off for
     * a job that is off; else the report's `next_run_local` in the list's
     * time form (listTime(), in the wall time the core wrote it, "today"
     * and "this year" against $now), or "–" when the job runs only by Run
     * now or the report cannot say.
     *
     * @param array<string, mixed> $record
     * @return array{word: string, class: string, text: string}
     */
    private static function nextRunCell(array $record, array $results, DateTimeImmutable $now): array
    {
        if (($record['enabled'] ?? true) === false) {
            return self::pill(self::STATUS_OFF) + ['text' => ''];
        }
        $none = ['word' => '', 'class' => '', 'text' => self::NO_NEXT_RUN];
        $result = $results['jobs'][(string) $record['id']] ?? null;
        $local = is_array($result) ? ($result['next_run_local'] ?? null) : null;
        if (($record['runs'] ?? null) === null || self::nextRun($local) === '') {
            return $none;
        }

        return ['word' => '', 'class' => '', 'text' => self::listTime(new DateTimeImmutable((string) $local), $now)];
    }

    /**
     * The job page's Next run fact (SCREENS-3 7a, built): Status On with
     * the next run (the report's `next_run_local` as nextRun() writes it,
     * "" when there is none: Run now only, or the report cannot say), or
     * Off.
     *
     * @param array<string, mixed> $record
     * @return array{word: string, class: string, next: string}
     */
    private static function onOff(array $record, array $results): array
    {
        if (($record['enabled'] ?? true) === false) {
            return self::pill(self::STATUS_OFF) + ['next' => ''];
        }
        $result = $results['jobs'][(string) $record['id']] ?? null;
        $next = ($record['runs'] ?? null) !== null && is_array($result) ? self::nextRun($result['next_run_local'] ?? null) : '';

        return self::pill(self::STATUS_ON) + ['next' => $next];
    }

    /**
     * jobs.php's answer to add or set: stored ("Job (name) saved"), refused
     * under its fields, or refused or failed as a whole (under Name, and as
     * a message).
     *
     * The stored record's id and name come back with it, so Add a job can
     * start the job it has just stored and go to its page (6j).
     *
     * @param array{code: int, data: ?array<mixed>, stdout: string, stderr: string, timed_out: bool} $result
     * @param array<string, mixed> $keep the posted Keep counts
     * @return array{stored: bool, errors: array<string, string>, level: string, message: string, id: string, name: string}
     */
    private static function answer(array $result, array $keep): array
    {
        $data = $result['data'];
        if ($result['code'] !== 0 || !is_array($data)) {
            $error = RootScripts::error($result);

            return self::refused(DestinationsView::refusal($error) . (str_ends_with($error, '.') ? '' : '.'));
        }
        if (($data['ok'] ?? false) !== true) {
            $errors = is_array($data['errors'] ?? null) ? array_filter($data['errors'], 'is_string') : [];

            return [
                'stored' => false,
                'errors' => $errors !== [] ? self::errorElements($errors, $keep) : [self::ELEMENTS['name'] => (string) ($data['message'] ?? 'Not saved.')],
                'level' => '',
                'message' => '',
                'id' => '',
                'name' => '',
            ];
        }
        $name = (string) ($data['record']['name'] ?? '');

        return [
            'stored' => true,
            'errors' => [],
            'level' => 'info',
            'message' => self::saved($name),
            'id' => (string) ($data['record']['id'] ?? ''),
            'name' => $name,
        ];
    }

    /** @return array{stored: bool, errors: array<string, string>, level: string, message: string, id: string, name: string} */
    private static function refused(string $message): array
    {
        return ['stored' => false, 'errors' => [self::ELEMENTS['name'] => $message], 'level' => 'error', 'message' => $message, 'id' => '', 'name' => ''];
    }

    /**
     * The Last run of job $id: Running while its own lock is held (busy()),
     * else the report's result: OK, Warning or Failed with its time and
     * reason. With no result to show, no pill and `none` says why
     * (SCREENS-4 X1): the job's list ($members) is known and holds no
     * subscription, or else nothing was backed up yet; in the Jobs list's
     * words with $now, in the Status fact's without. When the report
     * cannot be read nothing is said but its message. The time is in the
     * list form against $now for the Jobs list (SCREENS-4 V5), in the fact
     * form on a job's page ($now null).
     *
     * @param ?array{count: int} $members the job's list (JobMembersView), null when unknown
     * @return array{word: string, class: string, time: string, reason: string, none: string}
     */
    private static function lastRun(string $id, array $results, array $locks, DateTimeZone $zone, ?DateTimeImmutable $now = null, ?array $members = null): array
    {
        if (self::busy($id, $locks) !== null) {
            return self::pill('Running') + ['time' => '', 'reason' => '', 'none' => ''];
        }
        $result = $results['jobs'][$id] ?? null;
        if (!$results['available']) {
            return ['word' => '', 'class' => '', 'time' => '', 'reason' => $results['message'], 'none' => ''];
        }
        if (!is_array($result) || $result['last_run'] === null) {
            $empty = $members !== null && (int) $members['count'] === 0;
            $none = $now === null
                ? ($empty ? self::STATUS_NO_SUBSCRIPTION : self::STATUS_NOT_YET)
                : ($empty ? self::LAST_RUN_NO_SUBSCRIPTION : self::LAST_RUN_NOT_YET);

            return ['word' => '', 'class' => '', 'time' => '', 'reason' => '', 'none' => $none];
        }
        $time = $now === null ? DestinationsView::time($result['last_run'], $zone) : self::listTimeOf($result['last_run'], $zone, $now);
        if (!$result['ok']) {
            return self::pill('Failed') + ['time' => $time, 'reason' => self::failure($result), 'none' => ''];
        }
        if ($result['warning'] !== '') {
            return self::pill('Warning') + ['time' => $time, 'reason' => $result['warning'], 'none' => ''];
        }

        return self::pill('OK') + ['time' => $time, 'reason' => '', 'none' => ''];
    }

    /** The first failed row's reason (failureReason()), else the report's warning. */
    private static function failure(array $result): string
    {
        foreach ($result['rows'] as $row) {
            if (($row['ok'] ?? true) === false) {
                return self::failureReason($row);
            }
        }

        return $result['warning'];
    }

    /**
     * SCREENS-4 5d: what the page says, after "{subscription}: ", in place
     * of the core's refusal of a subscription whose repository belongs to
     * an earlier subscription of the same name (rule 7).
     */
    public const RECREATED_SENTENCE = 'This repository belongs to an earlier subscription of the same name.';

    /**
     * The two fragments of the core's messages that mark that refusal: a
     * repository recorded as another id's (core keys.CheckOwner), and a key
     * without an owner file under inventory_command (core checkOwner). The
     * contract (0.4.0.md, "A re-created subscription in a job") holds them;
     * they change only together with the core.
     */
    public const RECREATED_OTHER_ID = 'belongs to subscription id';
    public const RECREATED_NO_OWNER = 'but no owner file, so it may belong to an earlier subscription of the same name';

    /**
     * The reason of one failed result row: "{subscription}: " and
     * RECREATED_SENTENCE when the core refused a re-created subscription,
     * else "example.test db:example_wp: <error>" (the subscription and the
     * unit, each when given, then the error or "failed").
     *
     * @param array<string, mixed> $row
     */
    public static function failureReason(array $row): string
    {
        $subscription = is_string($row['subscription'] ?? null) ? $row['subscription'] : '';
        $error = is_string($row['error'] ?? null) && $row['error'] !== '' ? $row['error'] : 'failed';
        if (str_contains($error, self::RECREATED_OTHER_ID) || str_contains($error, self::RECREATED_NO_OWNER)) {
            return $subscription !== '' ? $subscription . ': ' . self::RECREATED_SENTENCE : self::RECREATED_SENTENCE;
        }
        $what = trim(sprintf('%s %s', $subscription, is_string($row['unit'] ?? null) ? $row['unit'] : ''));

        return $what !== '' ? $what . ': ' . $error : $error;
    }

    /** @param array<string, string> $destinations */
    private static function destinationName(array $record, array $destinations): string
    {
        $id = (string) ($record['destination'] ?? '');

        return $destinations[$id] ?? $id;
    }
}
