<?php

declare(strict_types=1);

namespace Noiz\Relical;

/**
 * Builds the inventory the core reads from `inventory_command` (the
 * "Inventory contract" in the phase 2 plan, and 4.2 of the 0.3.0
 * contract).
 *
 * Pure: it takes plain arrays describing the webspaces, as PleskSource
 * gathers them, and returns the inventory array. The core refuses the whole
 * inventory if one entry breaks its rules, so this class applies the same
 * rules (CoreRules) first: whatever would be refused is left out and listed
 * in `skipped` as {name, reason}, and everything else still backs up.
 *
 * A webspace is described as:
 *
 *     [
 *         'id' => 17,                        // Plesk domain id of the webspace
 *         'name' => 'example.test',          // the punycode (ASCII) name
 *         'renamed_from' => '',              // optional, see trackRenames()
 *         'sys_user' => 'exampleuser',       // '' when the webspace has no hosting
 *         'uid' => 10001, 'gid' => 1004,     // null when the system user is unknown
 *         'home' => '/var/www/vhosts/example.test',
 *         'web_error' => '',                 // optional: why Plesk could not report a hosted webspace's system user or home
 *         'mail_domains' => ['example.test', 'shop.example.test'],  // punycode, the domains whose mail service is on
 *         'databases' => [['type' => 'mysql', 'name' => 'example_wp', 'local' => true]],
 *         'plan_items' => ['relical-mail'],
 *         // Email archiving (read only when build() is given ArchiveSettings):
 *         'guid' => '6f1c2d3e-...',          // the webspace GUID (the main domain's)
 *         'status' => 0,                     // webspace gen_info/status; null when unknown
 *         'owner' => ['id' => '5', 'login' => 'cust1', 'type' => 'customer'],  // null when unknown
 *         'owner_error' => '',               // why the owner is unknown
 *         'domains' => [                     // every domain of the webspace, the main one first
 *             ['id' => 17, 'name' => 'example.test', 'guid' => '6f1c2d3e-...',
 *              'status' => 0, 'main' => true, 'mail' => true],  // site gen_info/status (null: unknown); mail service on (null: unknown)
 *         ],
 *         // Only when PleskSource::webspaces() was asked for the fact (task S4-E1);
 *         // build() reads none of these, so they never reach the inventory JSON:
 *         'switch' => true,                  // FACT_SWITCH: Backup with Relical, Plesk's effective value; null when unread
 *         'switch_error' => '',              //   why it is unread
 *         'locked' => false,                 //   subscriptions/subscription/locked
 *         'plan_guids' => ['7d1e...', '8c30...'],  // FACT_PLANS: every plan GUID, main and add-on, as Plesk gave them
 *         'main_plan' => ['guid' => '7d1e...', 'name' => 'Default Domain', 'reseller' => null],  // null: none or unread
 *         'main_plan_error' => '',           //   why it is unread ('' with main_plan null: no service plan)
 *         'owner_guid' => 'c92832c0-...',    // FACT_OWNERS: the customer's or reseller's GUID; null for the administrator or unread
 *         'reseller' => ['id' => '9', 'login' => 'res1', 'guid' => '370f...'],  // the reseller it belongs to; null for none or unread
 *         'owner_facts_error' => '',         //   why one of the two is unread
 *     ]
 *
 * `local` says whether the database lives on this server's own database
 * server (the only one the MySQL option file can reach); a missing `local`
 * counts as remote.
 *
 * Email archiving (design 4.6, 8.1 step 6): every domain is resolved by
 * EffectiveSettings, and the subscription's `archive` object lists the
 * domains that resolve on, built only from its final, de-duplicated
 * `mail_domains`. A subscription is emitted when its features are not
 * empty or its `archive` object lists a domain. A domain that resolves on
 * but cannot be archived (no mail service, a mail domain left out, a record
 * that cannot be read) gets its own skipped line {name, reason, id, guids},
 * except a domain whose mail Plesk switched off with a suspension, which is
 * kept in `mail_domains` and archived frozen by the panel (amendment A13),
 * so it is neither archived nor held by mistake, and the subscription's
 * other domains stay valid. Every live domain of the panel that is in no
 * `archive` object is listed in `domains_off` with the sources that
 * switched it off; one whose state could not be resolved is listed there
 * with `[]` and is always named by a skipped line's `guids`, which the
 * core reads first. Scope `all` never switches archiving on.
 */
final class Inventory
{
    public const VERSION = 2;

    /**
     * Applied when a subscription lists no excludes of its own; the same as
     * the core's DefaultFileExcludes. restored-* are the copies file and
     * database restores leave in the home directory, not backed up again.
     *
     * @var list<string>
     */
    public const DEFAULT_FILE_EXCLUDES = ['logs/**', 'statistics/logs/**', 'tmp/**', '.cagefs/**', 'restored-*'];

    /** An inventory slower than this gets a skipped line saying how long it took (design 8.1 step 5). */
    public const SLOW_SECONDS = 30;
    /** An inventory slower than this fails as a whole, so the core reports it instead of killing it at 60 s. */
    public const MAX_SECONDS = 50;

    /**
     * Backup jobs (contract 0.4.0, "Jobs per subscription in the
     * inventory" and "Which subscriptions a job takes: the inventory and
     * the restore pages"): each subscription a job takes lists it in
     * `jobs`, as `{"id", "retention": null}` by id (the job's own Keep
     * table; withSettings() puts KEEP_EVERYTHING there while the
     * subscription's settings cannot be read). A job that covers the whole
     * server takes every subscription that passes the checks below; any
     * other job takes the subscriptions whose webspace GUID its list in
     * $lists holds (InventoryJobs::lists(): JobMembers' lists, with the
     * hour rule). A subscription a job takes is listed even when the
     * 0.3.0 scope leaves it out or it has no hosting; one no job takes and
     * outside the 0.3.0 scope is not listed, as without jobs. Its files
     * failure line is wanted by its own jobs only when one of them ticks
     * Website files.
     *
     * A subscription whose copies a job holds ($copies, the core's
     * jobs-copied.json, by name) although that job no longer takes it is
     * listed with `left_jobs` naming those jobs, so the copies stay
     * readable (rule 5): beside its other keys when it is listed anyway,
     * else with its full entry, `features` [] and `jobs` []. A job it left
     * is never in its `jobs`, so the job neither backs it up nor thins its
     * copies. Without jobs no subscription has `jobs` or `left_jobs`, and
     * the inventory is 0.3.0's.
     *
     * When the 0.3.0 scope does not apply ($withSettings false: no 0.3.0
     * settings, and a destination or job record exists; see
     * ConfigWriter::usesSettingsScope()) it covers nothing: every subscription's `features` and the server's are `[]`,
     * so the 0.3.0 timers, enabled on every install, back up nothing; only
     * the jobs back up. Nothing archives either: every domain is off with
     * no source (allOff()), whatever its record says.
     *
     * @param list<array<string, mixed>> $webspaces
     * @param list<string>               $filesRoots   the core's roots.files
     * @param ?ArchiveSettings           $archive      null: the 0.2.x inventory, without email archiving
     * @param list<array<string, mixed>> $jobs         BackupJobStore::all()
     * @param bool                       $withSettings whether the 0.3.0 scope applies (ConfigWriter::usesSettingsScope())
     * @param array<string, list<string>> $lists       job id => the webspace GUIDs its list holds (JobMembers::lists()); a server job needs none
     * @param array<string, array<string, string>> $copies job id => subscription name => time (jobs-copied.json)
     * @return array<string, mixed> version, subscriptions, server, skipped and, with $archive, domains_off
     */
    public static function build(array $webspaces, string $scope, array $filesRoots = [Paths::FILES_ROOT], ?ArchiveSettings $archive = null, array $jobs = [], bool $withSettings = true, array $lists = [], array $copies = []): array
    {
        $entries = self::jobEntries($jobs);
        $subscriptions = [];
        $skipped = [];
        $names = [];
        $ids = [];
        $mailOwner = [];
        $dbOwner = [];
        /** @var array<int, array<string, mixed>> $states subscription index => resolve() */
        $states = [];
        /** @var array<string, array{name: string, off_by: list<string>}> $live GUID => its name and off_by, every live domain in the order met */
        $live = [];

        if ($archive !== null && $archive->domainsError !== null) {
            // No record can be read, so no domain's state is known: no
            // archive object and no domains_off. The entry names no domain,
            // so the core blocks every hold while it stands.
            $skipped[] = self::failure('', sprintf('email archiving: not run for any subscription: the domain records cannot be read: %s', $archive->domainsError));
        }

        foreach ($webspaces as $webspace) {
            $name = (string) ($webspace['name'] ?? '');
            $id = (string) ($webspace['id'] ?? '');
            $refuse = static function (string $reason) use (&$skipped, &$live, $webspace, $archive): void {
                $skipped = array_merge($skipped, self::about(self::skip((string) ($webspace['name'] ?? ''), $reason), $webspace, $archive, $live));
            };

            if ($name === Paths::SERVER_REPO) {
                $refuse('the name is reserved for the Plesk configuration');
                continue;
            }
            if (!CoreRules::validDomain($name)) {
                $refuse('the subscription name is not a lower-case (punycode) domain name');
                continue;
            }
            if (isset($names[$name])) {
                $refuse('the subscription is listed twice');
                continue;
            }
            if (!CoreRules::validId($id)) {
                $refuse(sprintf('the Plesk id "%s" is not valid', $id));
                continue;
            }
            if (isset($ids[$id])) {
                $refuse(sprintf('the Plesk id %s is also used by %s', $id, $ids[$id]));
                continue;
            }

            // Without 0.3.0 settings nothing archives: every domain is off
            // with no source, whatever its record says, so no mail is
            // archived to a job's destination and none is removed.
            $state = $archive === null ? null : ($withSettings ? self::resolve($webspace, $scope, $archive) : self::allOff($webspace));
            self::offDomains($state, $live);
            // A domain that resolves on, or one whose state cannot be known,
            // keeps the subscription in the archive pass: the first is
            // archived, the second gets its line there.
            $anyOn = $state !== null && self::needsArchivePass($state);

            $features = $withSettings ? Coverage::features($scope, self::stringList($webspace['plan_items'] ?? [])) : [];
            $covering = self::jobsCovering($entries, $lists, $copies, $webspace);
            if ($features === [] && !$anyOn && $covering['jobs'] === [] && $covering['left'] === []) {
                // Not covered and nothing archived: nothing to back up,
                // nothing to report.
                continue;
            }

            // Website files are backed up from home, so they need a valid
            // system user, ids and home. Databases do not: the core dumps
            // them with the administrator's credentials, and only their
            // restore (into home) needs a webspace. So a subscription
            // without web hosting is backed up for mail and for the
            // databases Plesk still lists for it (Plesk keeps them when
            // hosting is switched off). A website problem never touches
            // the email archive.
            $sysUser = (string) ($webspace['sys_user'] ?? '');
            $uid = $webspace['uid'] ?? null;
            $gid = $webspace['gid'] ?? null;
            $home = (string) ($webspace['home'] ?? '');
            $rawDatabases = is_array($webspace['databases'] ?? null) ? $webspace['databases'] : [];
            $webError = (string) ($webspace['web_error'] ?? '');
            $webProblem = $webError !== '' ? $webError : self::webProblem($name, $sysUser, $uid, $gid, $home, $filesRoots);

            if ($webProblem !== null) {
                $noted = false;
                // The files are wanted by the 0.3.0 scope, or by a job
                // that takes this subscription and ticks Website files
                // ($covering: its own jobs). A job it left wants nothing.
                // A subscription only a Databases job takes gets
                // no files failure, so the 0.3.0 run never reports one for
                // a subscription it does not back up.
                $wants030 = in_array(Coverage::FEATURE_FILES, $features, true);
                $wantsFiles = $wants030 || in_array(Coverage::FEATURE_FILES, $covering['sources'], true);
                if ($wantsFiles && ($sysUser !== '' || $webError !== '')) {
                    // No hosting at all is normal (a mail-only customer); a
                    // hosted webspace whose files cannot be backed up is a
                    // failure, so it is not quietly left out every night.
                    // When only a job wants the files the line is marked
                    // jobs_only: the job's run reports it, and the 0.3.0
                    // runs, which do not back up these files, leave it out
                    // as 0.3.0 did.
                    $line = self::failure($name, 'website files: not backed up: ' . $webProblem);
                    if (!$wants030) {
                        $line['jobs_only'] = true;
                    }
                    $skipped[] = $line;
                    $noted = true;
                }
                $features = array_values(array_diff($features, [Coverage::FEATURE_FILES]));
                if ($rawDatabases === []) {
                    $features = array_values(array_diff($features, [Coverage::FEATURE_DB]));
                }
                if ($features === [] && !$anyOn && $covering['jobs'] === [] && $covering['left'] === []) {
                    if (!$noted) {
                        // Every domain's state is known here (nothing is
                        // on), so the line names none of them.
                        $skipped[] = self::skip($name, 'nothing to back up: ' . $webProblem);
                    }
                    continue;
                }
                $sysUser = '';
                $uid = 0;
                $gid = 0;
                $home = '';
            }

            $databases = [];
            $seen = [];
            foreach ($rawDatabases as $database) {
                $type = strtolower((string) ($database['type'] ?? ''));
                $dbName = (string) ($database['name'] ?? '');
                $label = 'database ' . $dbName;
                if ($type !== 'mysql') {
                    $skipped[] = self::skip($name, sprintf('%s: %s databases are not supported', $label, $type === '' ? 'untyped' : $type));
                    continue;
                }
                if (!CoreRules::validDbName($dbName)) {
                    $skipped[] = self::skip($name, $label . ': the name has characters Relical does not accept');
                    continue;
                }
                if (CoreRules::reservedDb($dbName)) {
                    $skipped[] = self::skip($name, $label . ': the name is reserved for a server or panel database');
                    continue;
                }
                if (($database['local'] ?? false) !== true) {
                    $skipped[] = self::skip($name, $label . ': it is on a remote database server');
                    continue;
                }
                if (isset($seen[$dbName])) {
                    continue;
                }
                if (isset($dbOwner[$dbName])) {
                    $skipped[] = self::skip($name, sprintf('%s: the database is already listed by %s', $label, $dbOwner[$dbName]));
                    continue;
                }
                $seen[$dbName] = true;
                $databases[] = ['type' => 'mysql', 'name' => $dbName];
            }

            $names[$name] = true;
            $ids[$id] = $name;
            foreach ($databases as $database) {
                $dbOwner[$database['name']] = $name;
            }
            if ($state !== null) {
                $states[count($subscriptions)] = $state;
            }
            $subscriptions[] = [
                'id' => $id,
                'name' => $name,
                'renamed_from' => (string) ($webspace['renamed_from'] ?? ''),
                'sys_user' => $sysUser,
                'uid' => $uid,
                'gid' => $gid,
                'home' => $home,
                'features' => $features,
                'mail_domains' => self::mailDomains($name, array_merge(self::stringList($webspace['mail_domains'] ?? []), self::suspendedMailDomains($state))),
                'files' => $home === '' ? [] : [$home],
                'file_excludes' => self::DEFAULT_FILE_EXCLUDES,
                'databases' => $databases,
                'destination' => '',
                'retention' => null,
            ];
            if ($jobs !== []) {
                $subscriptions[count($subscriptions) - 1]['jobs'] = $covering['jobs'];
            }
            if ($covering['left'] !== []) {
                $subscriptions[count($subscriptions) - 1]['left_jobs'] = $covering['left'];
            }
        }

        // Mail domains, once every subscription's name is known. The core
        // refuses both subscriptions when one lists the other's name as a
        // mail domain, and both when two list the same mail domain, so such
        // a mail domain is dropped (the first listing of a shared one stays)
        // and the subscriptions back up without it.
        foreach ($subscriptions as $i => $subscription) {
            $name = $subscription['name'];
            $mailDomains = [];
            foreach ($subscription['mail_domains'] as $domain) {
                if (!CoreRules::validDomain($domain)) {
                    $skipped[] = self::skip($domain, sprintf('mail of %s: the domain name is not lower-case punycode', $name));
                    continue;
                }
                if ($domain !== $name && isset($names[$domain])) {
                    $skipped[] = self::skip($domain, sprintf('mail of %s: the domain is the name of another subscription', $name));
                    continue;
                }
                if (isset($mailOwner[$domain])) {
                    $skipped[] = self::skip($domain, sprintf('mail of %s: the domain is already listed by %s', $name, $mailOwner[$domain]));
                    continue;
                }
                $mailOwner[$domain] = $name;
                $mailDomains[] = $domain;
            }
            $subscriptions[$i]['mail_domains'] = $mailDomains;
        }

        // The core refuses a renamed_from that is not a domain, is the
        // subscription's own name or still names a subscription, and refuses
        // both subscriptions when two give the same one: such a hint is
        // dropped, never allowed to stop the run.
        $hintedBy = [];
        foreach ($subscriptions as $i => $subscription) {
            $from = $subscription['renamed_from'];
            if ($from !== '' && (!CoreRules::validDomain($from) || $from === $subscription['name'] || isset($names[$from]))) {
                $subscriptions[$i]['renamed_from'] = '';
            } elseif ($from !== '') {
                $hintedBy[$from][] = $i;
            }
        }
        foreach ($hintedBy as $from => $indexes) {
            if (count($indexes) < 2) {
                continue;
            }
            foreach ($indexes as $i) {
                $others = array_values(array_diff(array_map(static fn (int $j): string => $subscriptions[$j]['name'], $indexes), [$subscriptions[$i]['name']]));
                $skipped[] = self::skip($subscriptions[$i]['name'], sprintf('renamed_from %s: the old name is also given by %s, so neither hint is kept', $from, implode(', ', $others)));
                $subscriptions[$i]['renamed_from'] = '';
            }
        }

        $archived = [];
        if ($archive !== null) {
            foreach ($subscriptions as $i => $subscription) {
                $state = $states[$i];
                [$extra, $lines] = self::archiveOf($subscription, $state, $archive->effective);
                $subscriptions[$i] += $extra;
                $skipped = array_merge($skipped, $lines);
                foreach ($extra['archive']['domains'] ?? [] as $domain) {
                    $archived[$domain['guid']] = true;
                }
            }
            // An archive-only subscription none of whose domains could be
            // archived after all has nothing to do; its lines stay.
            $subscriptions = array_values(array_filter($subscriptions, static fn (array $s): bool => $s['features'] !== [] || $s['archive'] !== null || ($s['jobs'] ?? []) !== [] || ($s['left_jobs'] ?? []) !== []));
        }

        $inventory = [
            'version' => self::VERSION,
            'subscriptions' => $subscriptions,
            'server' => [
                'features' => $withSettings ? ['panel-config'] : [],
                'config_command' => Paths::panelConfigCommand(),
                'subscription_config_command' => Paths::subscriptionConfigCommand(),
                'config_ext' => 'tar',
            ],
            'skipped' => $skipped,
        ];
        if ($archive !== null && $archive->domainsError === null) {
            $inventory['domains_off'] = self::domainsOff($live, $archived);
        }

        return $inventory;
    }

    /**
     * Adds the problems PleskSource met (PleskSource::notes()) to
     * `skipped`, and every domain GUID they name that no archive object
     * lists to `domains_off` with `[]`: those domains are live, and the
     * note's `guids` tell the core that their state is unknown.
     *
     * @param array<string, mixed>        $inventory from build()
     * @param list<array<string, mixed>> $notes
     * @param array<string, string>       $names GUID => domain name, for the entries added to `domains_off` (an entry without one has no `name`)
     * @return array<string, mixed>
     */
    public static function withNotes(array $inventory, array $notes, array $names = []): array
    {
        $inventory['skipped'] = array_merge($inventory['skipped'], $notes);
        if (!isset($inventory['domains_off'])) {
            return $inventory;
        }
        $known = [];
        foreach ($inventory['subscriptions'] as $subscription) {
            foreach ($subscription['archive']['domains'] ?? [] as $domain) {
                $known[$domain['guid']] = true;
            }
        }
        foreach ($inventory['domains_off'] as $off) {
            $known[$off['guid']] = true;
        }
        foreach ($notes as $note) {
            foreach ($note['guids'] ?? [] as $guid) {
                if (is_string($guid) && CoreRules::validGuid($guid) && !isset($known[$guid])) {
                    $inventory['domains_off'][] = isset($names[$guid]) && is_string($names[$guid]) && $names[$guid] !== ''
                        ? ['guid' => $guid, 'name' => $names[$guid], 'off_by' => []]
                        : ['guid' => $guid, 'off_by' => []];
                    $known[$guid] = true;
                }
            }
        }

        return $inventory;
    }

    /**
     * The inventory's own timing (design 8.1 step 5): over MAX_SECONDS it
     * fails as a whole (the caller exits 1, so the core reports a clear
     * error instead of killing the command at its 60 s limit); over
     * SLOW_SECONDS it says so in a skipped line.
     *
     * @param array<string, mixed> $inventory
     * @return array<string, mixed>
     * @throws \RuntimeException over MAX_SECONDS
     */
    public static function timed(array $inventory, float $seconds): array
    {
        $taken = (int) ceil($seconds);
        if ($seconds > self::MAX_SECONDS) {
            throw new \RuntimeException(sprintf('reading Plesk took %d s, more than the %d s the inventory may take', $taken, self::MAX_SECONDS));
        }
        if ($seconds > self::SLOW_SECONDS) {
            $inventory['skipped'][] = self::skip('_inventory', sprintf('took %d s', $taken));
        }

        return $inventory;
    }

    /**
     * How each domain of a webspace resolves (EffectiveSettings::domain(),
     * design 4.6), before the subscription's mail domains are final.
     *
     * @return array{
     *   webspace: array<string, mixed>, problem: ?string,
     *   domains: list<array{domain: array<string, mixed>, record: ?array<string, mixed>, res: ?array<string, mixed>, unread: ?string}>,
     *   unusable: list<array<string, mixed>>, on: list<int>, doc: ?array<string, mixed>, facts: array<string, mixed>
     * }
     *   problem: why no domain of the subscription can be resolved (null:
     *   each domain has its res, or its unread reason); unusable: domains
     *   without a usable GUID; on: the indexes in domains that resolve on
     */
    private static function resolve(array $webspace, string $scope, ArchiveSettings $archive): array
    {
        $id = (string) ($webspace['id'] ?? '');
        $planItem = Coverage::archivesByPlan($scope, self::stringList($webspace['plan_items'] ?? []));
        $domains = [];
        $unusable = [];
        foreach (is_array($webspace['domains'] ?? null) ? $webspace['domains'] : [] as $domain) {
            if (!is_array($domain)) {
                continue;
            }
            $guid = (string) ($domain['guid'] ?? '');
            if (!CoreRules::validGuid($guid)) {
                $unusable[] = $domain;
                continue;
            }
            $domains[] = ['domain' => $domain, 'record' => $archive->domains[$guid] ?? null, 'res' => null, 'unread' => $archive->domainsUnread[$guid] ?? null];
        }
        $out = ['webspace' => $webspace, 'problem' => null, 'domains' => $domains, 'unusable' => $unusable, 'on' => [], 'doc' => null, 'facts' => []];
        if ($archive->domainsError !== null) {
            $out['problem'] = '';

            return $out;
        }

        // What could switch a domain on: the plan item (row 6) or a record
        // (rows 2 and 5). Without either every domain is off whoever owns
        // it and whatever the subscription's settings say.
        $canBeOn = $planItem;
        foreach ($domains as $d) {
            if ($d['record'] !== null || $d['unread'] !== null) {
                $canBeOn = true;
            }
        }

        $owner = self::owner($webspace['owner'] ?? null);
        $settingsWhy = $archive->subscriptionsError ?? $archive->subscriptionsUnread[$id] ?? null;
        if ($canBeOn && $settingsWhy !== null) {
            $out['problem'] = sprintf('the email archiving and backup settings of %s cannot be read: %s', (string) ($webspace['name'] ?? ''), $settingsWhy);

            return $out;
        }
        if ($canBeOn && $owner === null) {
            $why = trim((string) ($webspace['owner_error'] ?? ''));
            $out['problem'] = 'Plesk did not report the owner of the subscription' . ($why === '' ? '' : ' (' . $why . ')');

            return $out;
        }

        $doc = $settingsWhy === null ? ($archive->subscriptions[$id] ?? SubscriptionSettings::blank($id)) : SubscriptionSettings::blank($id);
        $facts = ['account_id' => $owner['id'] ?? '', 'plan_item' => $planItem, 'panel_suspended' => false];
        foreach ($out['domains'] as $k => $d) {
            if ($d['unread'] !== null) {
                continue;
            }
            $res = $archive->effective->domain($doc, $d['record'], $facts + ['main' => ($d['domain']['main'] ?? false) === true]);
            $out['domains'][$k]['res'] = $res;
            if ($res['on']) {
                $out['on'][] = $k;
            }
        }
        $out['doc'] = $doc;
        $out['facts'] = $facts;

        return $out;
    }

    /**
     * Whether Plesk shows the domain without mail service because it
     * suspended it: `subscription --webspace-off` also switches the
     * subscription's mail off (pinned file, R10; amendment A13). That is
     * so while the webspace or the domain's own site is not at status 0
     * (a status Plesk did not report counts, as in A3). Such a domain
     * whose archiving is on stays in the archive, frozen by the panel, so
     * a suspension shows as a freeze (contract 4.6) rather than as a
     * domain without mail.
     *
     * @param array<string, mixed> $webspace
     * @param array<string, mixed> $domain
     */
    private static function mailOffBySuspension(array $webspace, array $domain): bool
    {
        return ($domain['mail'] ?? null) === false
            && (($webspace['status'] ?? null) !== 0 || ($domain['status'] ?? null) !== 0);
    }

    /**
     * The names of the domains that resolve on and whose mail Plesk
     * switched off with a suspension (mailOffBySuspension()). They are
     * added to the subscription's `mail_domains`, from which its
     * `archive.domains` are built (contract 4.2); the mail backup finds
     * their mailboxes where Plesk keeps them.
     *
     * @param ?array<string, mixed> $state resolve()
     * @return list<string>
     */
    private static function suspendedMailDomains(?array $state): array
    {
        if ($state === null || $state['problem'] !== null) {
            return [];
        }
        $names = [];
        foreach ($state['on'] as $k) {
            $domain = $state['domains'][$k]['domain'];
            if (self::mailOffBySuspension($state['webspace'], $domain)) {
                $names[] = (string) ($domain['name'] ?? '');
            }
        }

        return $names;
    }

    /**
     * The state of a webspace while nothing archives (no 0.3.0 settings):
     * as resolve() gives it for a webspace none of whose domains is on,
     * with each live domain off and no source named (`off_by` []), so no
     * archive of one of its domains can be purged on its strength. A
     * domain without a usable GUID keeps its line, which blocks every hold.
     *
     * @param array<string, mixed> $webspace
     * @return array<string, mixed>
     */
    private static function allOff(array $webspace): array
    {
        $domains = [];
        $unusable = [];
        foreach (is_array($webspace['domains'] ?? null) ? $webspace['domains'] : [] as $domain) {
            if (!is_array($domain)) {
                continue;
            }
            if (!CoreRules::validGuid((string) ($domain['guid'] ?? ''))) {
                $unusable[] = $domain;
                continue;
            }
            $domains[] = ['domain' => $domain, 'record' => null, 'res' => null, 'unread' => null];
        }

        return ['webspace' => $webspace, 'problem' => null, 'domains' => $domains, 'unusable' => $unusable, 'on' => [], 'doc' => null, 'facts' => []];
    }

    /** @param array<string, mixed> $state resolve() */
    private static function needsArchivePass(array $state): bool
    {
        if ($state['on'] !== [] || $state['unusable'] !== [] || ($state['problem'] !== null && $state['problem'] !== '')) {
            return true;
        }
        foreach ($state['domains'] as $d) {
            if ($d['unread'] !== null) {
                return true;
            }
        }

        return false;
    }

    /**
     * The archiving keys of one listed subscription (panel_status, owner,
     * archive) and the skipped lines of the domains that resolve on but
     * are not archived.
     *
     * @param array<string, mixed> $subscription with its final mail_domains
     * @param array<string, mixed> $state        resolve()
     * @return array{0: array{panel_status: string, owner: ?array<string, string>, archive: ?array<string, mixed>}, 1: list<array<string, mixed>>}
     */
    private static function archiveOf(array $subscription, array $state, EffectiveSettings $effective): array
    {
        $webspace = $state['webspace'];
        $id = $subscription['id'];
        $lines = [];
        $main = null;
        foreach (is_array($webspace['domains'] ?? null) ? $webspace['domains'] : [] as $domain) {
            if (is_array($domain) && ($domain['main'] ?? false) === true) {
                $main = $domain;
            }
        }
        // A3: Plesk can suspend the main domain alone, and the webspace
        // status then stays 0. A status Plesk did not report counts as
        // suspended: that can only pause archiving.
        $suspended = ($webspace['status'] ?? null) !== 0 || ($main['status'] ?? null) !== 0;
        $extra = ['panel_status' => 'active', 'owner' => self::owner($webspace['owner'] ?? null), 'archive' => null];

        foreach ($state['unusable'] as $domain) {
            $lines[] = self::unusable($domain, $subscription['name']);
        }
        if ($state['problem'] !== null) {
            $guids = self::guidsOf($state);
            if ($state['problem'] !== '' && $guids === []) {
                // No GUID to name: a line with the listed subscription's
                // name or id would tell the core it is only about that
                // subscription's archive object, so it names neither.
                $lines[] = self::failure('', sprintf('email archiving: not run for %s: %s', $subscription['name'], $state['problem']));
            } elseif ($state['problem'] !== '') {
                $lines[] = self::withIds(self::failure($subscription['name'], 'email archiving: not run: ' . $state['problem']), $id, $guids);
            }
            $extra['panel_status'] = $suspended ? 'suspended' : 'active';

            return [$extra, $lines];
        }

        $archived = [];
        foreach ($state['domains'] as $k => $d) {
            $domain = $d['domain'];
            $name = (string) ($domain['name'] ?? '');
            $guid = (string) $domain['guid'];
            if ($d['unread'] !== null) {
                $lines[] = self::withIds(self::failure($name, sprintf('email archiving: the state of this domain of %s is unknown: its record cannot be read: %s', $subscription['name'], $d['unread'])), $id, [$guid]);
                continue;
            }
            if (!in_array($k, $state['on'], true)) {
                continue;
            }
            $why = null;
            $failure = false;
            $mailUsable = ($domain['mail'] ?? null) === true || self::mailOffBySuspension($webspace, $domain);
            if (($domain['mail'] ?? null) === false && !$mailUsable) {
                $why = 'archiving is on but the domain has no mail service';
            } elseif (!$mailUsable) {
                $why = 'archiving is on but Plesk did not report whether the domain has mail service';
                $failure = true;
            } elseif (!CoreRules::archiveDomainName($name, $subscription['mail_domains'])) {
                $why = sprintf('archiving is on but the domain is not one of the mail domains of %s', $subscription['name']);
            } elseif (!CoreRules::validPanelId((string) ($domain['id'] ?? ''))) {
                $why = sprintf('archiving is on but its Plesk id "%s" is not valid', (string) ($domain['id'] ?? ''));
                $failure = true;
            }
            if ($why !== null) {
                $entry = $failure ? self::failure($name, 'email archiving: not run: ' . $why) : self::skip($name, 'email archiving: not run: ' . $why);
                $lines[] = self::withIds($entry, $id, [$guid]);
                continue;
            }
            $archived[] = $k;
            if (($domain['status'] ?? null) !== 0) {
                $suspended = true;
            }
        }
        $extra['panel_status'] = $suspended ? 'suspended' : 'active';
        if ($archived === []) {
            return [$extra, $lines];
        }

        $doc = $state['doc'];
        $facts = ['panel_suspended' => $suspended] + $state['facts'];
        $domains = [];
        foreach ($archived as $k) {
            $domain = $state['domains'][$k]['domain'];
            $res = $effective->domain($doc, $state['domains'][$k]['record'], $facts + ['main' => ($domain['main'] ?? false) === true]);
            $domains[] = [
                'id' => (string) $domain['id'],
                'guid' => (string) $domain['guid'],
                'name' => (string) $domain['name'],
                'state' => $res['state'],
                'enabled_by' => $res['enabled_by'],
                'frozen_by' => $res['frozen_by'],
            ];
        }
        $values = $effective->archiveValues($doc);
        $extra['archive'] = [
            'mode' => $values['mode'],
            'age_days' => $values['age_days'],
            'keep_flagged' => $values['keep_flagged'],
            'interval_hours' => $values['interval_hours'],
            'destination' => '',
            'single_copy_ack' => $values['single_copy_ack'],
            'domains' => $domains,
        ];

        return [$extra, $lines];
    }

    /**
     * Adds the subscription's id and the GUIDs of its live domains to the
     * skipped line of a webspace build() leaves out, so none of those
     * domains is held or purged while it is left out, and adds a line
     * that blocks every hold for each domain without a usable GUID.
     *
     * @param array<string, mixed>        $entry
     * @param array<string, mixed>        $webspace
     * @param array<string, array{name: string, off_by: list<string>}> $live GUID => name and off_by, extended with its domains
     * @return list<array<string, mixed>> the entry, then the lines of the domains without a usable GUID
     */
    private static function about(array $entry, array $webspace, ?ArchiveSettings $archive, array &$live): array
    {
        if ($archive === null) {
            return [$entry];
        }
        $guids = [];
        $lines = [];
        foreach (is_array($webspace['domains'] ?? null) ? $webspace['domains'] : [] as $domain) {
            if (!is_array($domain)) {
                continue;
            }
            $guid = (string) ($domain['guid'] ?? '');
            if (CoreRules::validGuid($guid)) {
                $guids[] = $guid;
                $live[$guid] ??= ['name' => (string) ($domain['name'] ?? ''), 'off_by' => []];
            } else {
                $lines[] = self::unusable($domain, (string) ($webspace['name'] ?? ''));
            }
        }
        $id = (string) ($webspace['id'] ?? '');

        return array_merge([self::withIds($entry, CoreRules::validId($id) ? $id : '', $guids)], $lines);
    }

    /**
     * The line of a live domain without a usable GUID: its state cannot be
     * known, and the line names no GUID, no id and no name a subscription
     * could have (the main domain's name is its subscription's), so the
     * core blocks every hold while it stands.
     *
     * @param array<string, mixed> $domain
     * @return array<string, mixed>
     */
    private static function unusable(array $domain, string $subscription): array
    {
        return self::failure('', sprintf('email archiving: the state of the domain %s of %s is unknown: Plesk reported no usable GUID for it', (string) ($domain['name'] ?? ''), $subscription));
    }

    /**
     * Records the live domains of a resolved webspace for domains_off: the
     * sources that switched each off, or [] when its state is not known
     * (then a skipped line names it).
     *
     * @param ?array<string, mixed>        $state resolve(), null without archiving
     * @param array<string, list<string>> $live
     */
    private static function offDomains(?array $state, array &$live): void
    {
        if ($state === null) {
            return;
        }
        foreach ($state['domains'] as $d) {
            $guid = (string) $d['domain']['guid'];
            $live[$guid] ??= [
                'name' => (string) ($d['domain']['name'] ?? ''),
                'off_by' => ($state['problem'] === null && $d['res'] !== null && !$d['res']['on']) ? $d['res']['off_by'] : [],
            ];
        }
    }

    /**
     * The entries of domains_off: each names its domain, so a restore
     * into a domain whose archiving is off can find its GUID (design 5.5
     * step 9).
     *
     * @param array<string, array{name: string, off_by: list<string>}> $live
     * @param array<string, true>         $archived
     * @return list<array{guid: string, name: string, off_by: list<string>}>
     */
    private static function domainsOff(array $live, array $archived): array
    {
        $out = [];
        foreach ($live as $guid => $domain) {
            if (!isset($archived[$guid])) {
                $out[] = ['guid' => (string) $guid, 'name' => $domain['name'], 'off_by' => $domain['off_by']];
            }
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $state
     * @return list<string> the usable GUIDs of every domain of the webspace
     */
    private static function guidsOf(array $state): array
    {
        return array_values(array_map(static fn (array $d): string => (string) $d['domain']['guid'], $state['domains']));
    }

    /**
     * The owner as the inventory carries it, or null when Plesk's answer
     * breaks the rules of 4.2.
     *
     * @param mixed $owner
     * @return ?array{id: string, login: string, type: string}
     */
    private static function owner($owner): ?array
    {
        if (!is_array($owner)) {
            return null;
        }
        $id = $owner['id'] ?? null;
        $login = $owner['login'] ?? null;
        $type = $owner['type'] ?? null;
        if (!is_string($id) || !is_string($login) || !is_string($type)
            || !CoreRules::validPanelId($id) || !CoreRules::validLogin($login) || !in_array($type, CoreRules::OWNER_TYPES, true)) {
            return null;
        }

        return ['id' => $id, 'login' => $login, 'type' => $type];
    }

    /**
     * @param array<string, mixed> $entry
     * @param list<string>         $guids
     * @return array<string, mixed>
     */
    private static function withIds(array $entry, string $id, array $guids): array
    {
        if ($id !== '') {
            $entry['id'] = $id;
        }
        if ($guids !== []) {
            $entry['guids'] = array_values(array_unique($guids));
        }

        return $entry;
    }

    /**
     * Carries `renamed_from` across runs. Plesk keeps a webspace's id when it
     * is renamed; the core names repositories by name, so a rename starts a
     * new repository and the hint lets `status` point at the old one. A hint
     * is cleared as soon as its old name belongs to a current webspace again
     * (a new subscription under the old name, or two names swapped).
     *
     * $known comes from a file on disk; anything malformed in it is ignored.
     *
     * @param mixed                      $known  id => {name, renamed_from}, as last stored
     * @param list<array<string, mixed>> $webspaces
     * @return array{0: list<array<string, mixed>>, 1: array<string, array{name: string, renamed_from: string}>}
     *         the webspaces with `renamed_from` set, and the map to store
     */
    public static function trackRenames($known, array $webspaces): array
    {
        $known = is_array($known) ? $known : [];
        $current = [];
        foreach ($webspaces as $webspace) {
            $current[(string) ($webspace['name'] ?? '')] = true;
        }

        $next = [];
        foreach ($webspaces as $i => $webspace) {
            $id = (string) ($webspace['id'] ?? '');
            $name = (string) ($webspace['name'] ?? '');
            $previous = $known[$id] ?? null;

            $renamedFrom = '';
            if (is_array($previous)) {
                $lastName = is_string($previous['name'] ?? null) ? $previous['name'] : '';
                $lastHint = is_string($previous['renamed_from'] ?? null) ? $previous['renamed_from'] : '';
                $renamedFrom = $lastName !== '' && $lastName !== $name ? $lastName : $lastHint;
            }
            if ($renamedFrom === $name || isset($current[$renamedFrom])) {
                $renamedFrom = '';
            }

            $webspaces[$i]['renamed_from'] = $renamedFrom;
            if ($id !== '') {
                $next[$id] = ['name' => $name, 'renamed_from' => $renamedFrom];
            }
        }

        return [array_values($webspaces), $next];
    }

    /**
     * Why website files cannot be backed up (and databases not restored),
     * or null when they can.
     *
     * @param mixed        $uid
     * @param mixed        $gid
     * @param list<string> $filesRoots
     */
    private static function webProblem(string $name, string $sysUser, $uid, $gid, string $home, array $filesRoots): ?string
    {
        if ($sysUser === '') {
            return 'the subscription has no system user (no web hosting)';
        }
        if (!CoreRules::validSysUser($sysUser)) {
            return sprintf('the system user "%s" is not a name Relical accepts', $sysUser);
        }
        if (!is_int($uid) || !is_int($gid) || $uid <= 0 || $gid <= 0) {
            return sprintf('the system user "%s" has no usable uid and gid', $sysUser);
        }
        if (!CoreRules::cleanAbs($home) || !CoreRules::webspaceOf($home, $name, $filesRoots)) {
            return sprintf('the home directory "%s" is not %s/%s', $home, implode(' or ', $filesRoots), $name);
        }

        return null;
    }

    /**
     * The webspace's own domain first, then the others, without duplicates.
     *
     * @param list<string> $domains
     * @return list<string>
     */
    private static function mailDomains(string $name, array $domains): array
    {
        $out = [];
        foreach ($domains as $domain) {
            if ($domain !== '' && !in_array($domain, $out, true)) {
                $out[] = $domain;
            }
        }
        if (in_array($name, $out, true)) {
            $out = array_values(array_diff($out, [$name]));
            array_unshift($out, $name);
        }

        return $out;
    }

    /**
     * @param mixed $value
     * @return list<string>
     */
    private static function stringList($value): array
    {
        return is_array($value) ? array_values(array_map('strval', $value)) : [];
    }

    /**
     * The jobs whose copies of one subscription may be restored, by id:
     * every job that covers the whole server with no Except, every job whose list holds
     * the subscription now (by the name the list keeps), and every job
     * whose copies of it jobs-copied.json names although its list no
     * longer holds it, marked `left` (rule 5: the backups of a job a
     * subscription left stay restorable). On or off alike: a job that is
     * off makes no new copies, and what it stored stays restorable. Each
     * with its name and data sources: what the administrator's restore
     * pages may read (restore-read.php `jobs`) and what restore-run.php
     * checks as root before a restore that names a job. The inventory
     * lists the same jobs in the subscription's `jobs` and `left_jobs`.
     *
     * $members null (the lists file cannot be read): a job is listed when
     * it covers the whole server with no Except or holds copies of the subscription,
     * none marked left. $copies null (the copies file cannot be read):
     * only the jobs that take it now.
     *
     * @param list<array<string, mixed>> $jobs BackupJobStore::all()
     * @param ?array<string, mixed>      $members JobMembers::read(), or null when it cannot be read
     * @param ?array<string, array<string, string>> $copies InventoryJobs::readCopies(), or null when it cannot be read
     * @return list<array{id: string, name: string, sources: list<string>, left: bool}> by id, as in the inventory
     * @throws InvalidArgumentException when $subscription is not a subscription name
     */
    public static function jobsOf(array $jobs, string $subscription, ?array $members, ?array $copies): array
    {
        Command::domain($subscription);
        $out = [];
        foreach (self::jobEntries($jobs) as $id => $entry) {
            $copied = isset($copies[$id][$subscription]);
            if (self::wholeServer($entry)) {
                $left = false;
            } elseif ($members === null) {
                if (!$copied) {
                    continue;
                }
                $left = false;
            } else {
                $listed = false;
                foreach ($members['jobs'][$id]['members'] ?? [] as $member) {
                    if ($member['name'] === $subscription) {
                        $listed = true;
                        break;
                    }
                }
                if (!$listed && !$copied) {
                    continue;
                }
                $left = !$listed;
            }
            $out[$id] = ['id' => $id, 'name' => $entry['name'], 'sources' => $entry['sources'], 'left' => $left];
        }

        return array_values($out);
    }

    /**
     * Whether a job's entry takes every subscription: the whole server, no Except.
     *
     * @param array<string, mixed> $entry
     */
    private static function wholeServer(array $entry): bool
    {
        return $entry['covers']['kind'] === 'server' && $entry['except'] === [];
    }

    /**
     * Each job record's configuration entry, by id in natural order.
     *
     * @param list<array<string, mixed>> $jobs BackupJobStore::all()
     * @return array<string, array<string, mixed>>
     */
    private static function jobEntries(array $jobs): array
    {
        $entries = [];
        foreach ($jobs as $job) {
            $entry = BackupJobRules::configEntry($job);
            $entries[$entry['id']] = $entry;
        }
        uksort($entries, static fn (string $a, string $b): int => strnatcmp($a, $b));

        return $entries;
    }

    /**
     * What the jobs give one subscription: the `jobs` entries of the jobs
     * that take it (a job that covers the whole server with no Except, or
     * one whose list holds its webspace GUID; a whole-server job with
     * Except also takes a webspace without a usable GUID), the data sources they tick together, and
     * the ids of the jobs it left whose copies of it jobs-copied.json
     * names (`left_jobs`). A job that is off is listed too: Run now runs
     * it once, and the core backs up only the subscriptions whose `jobs`
     * name it (the report's rows of a job come from the same lists). What
     * keeps an off job from running by itself is the core's due rule
     * (`enabled` in the configuration) and Run all jobs now, never the
     * inventory.
     *
     * @param array<string, array<string, mixed>>  $entries jobEntries()
     * @param array<string, list<string>>          $lists   job id => webspace GUIDs
     * @param array<string, array<string, string>> $copies  jobs-copied.json
     * @param array<string, mixed>                 $webspace
     * @return array{jobs: list<array{id: string, retention: null}>, sources: list<string>, left: list<string>}
     */
    private static function jobsCovering(array $entries, array $lists, array $copies, array $webspace): array
    {
        $guid = strtolower(trim((string) ($webspace['guid'] ?? '')));
        $usable = CoreRules::validGuid($guid);
        $name = (string) ($webspace['name'] ?? '');
        $jobs = [];
        $sources = [];
        $left = [];
        foreach ($entries as $id => $entry) {
            // A whole-server job without Except takes every subscription,
            // whatever its list holds; with Except, every one but those
            // its list no longer holds (a webspace without a usable GUID
            // cannot be excepted).
            $takes = self::wholeServer($entry)
                || ($entry['covers']['kind'] === 'server' && !$usable)
                || ($usable && in_array($guid, array_map('strtolower', $lists[$id] ?? []), true));
            if ($takes) {
                $jobs[] = ['id' => $id, 'retention' => null];
                $sources = array_merge($sources, $entry['sources']);
            } elseif (isset($copies[$id][$name])) {
                $left[] = $id;
            }
        }

        return ['jobs' => $jobs, 'sources' => array_values(array_unique($sources)), 'left' => $left];
    }

    /**
     * The retention a subscription's backups keep while its settings file
     * cannot be read: every snapshot, so a file that is broken never makes
     * the core forget snapshots its administrator or client chose to keep.
     */
    public const KEEP_EVERYTHING = ['daily' => 10000, 'weekly' => 10000, 'monthly' => 10000, 'last' => 10000];

    /**
     * Puts each subscription's backup retention from its settings file
     * (design 4.6, through EffectiveSettings: the client's backup copies,
     * else the administrator's override, else null for the server's).
     * A subscription whose file cannot be read keeps every snapshot, in
     * the 0.3.0 backups and in each job that covers it, and gets a failure
     * entry, so the run fails and the administrator is told; its backups
     * still run.
     *
     * @param array{subscriptions: list<array<string, mixed>>, skipped: list<array<string, mixed>>}&array<string, mixed> $inventory from build()
     * @param array<string, array<string, mixed>> $files      SettingsFiles::subscriptions()['files']
     * @param array<string, string>               $unreadable SettingsFiles::subscriptions()['unreadable']
     * @param ?string                             $dirError   why the directory could not be read, null when it could
     * @return array<string, mixed>
     */
    public static function withSettings(array $inventory, array $files, array $unreadable, ?string $dirError, EffectiveSettings $effective): array
    {
        foreach ($inventory['subscriptions'] as $i => $subscription) {
            $id = (string) $subscription['id'];
            $why = $dirError ?? $unreadable[$id] ?? null;
            if ($why !== null) {
                $inventory['subscriptions'][$i]['retention'] = self::KEEP_EVERYTHING;
                // Its jobs keep every copy too, whatever their Keep tables.
                foreach ($subscription['jobs'] ?? [] as $j => $job) {
                    $inventory['subscriptions'][$i]['jobs'][$j]['retention'] = self::KEEP_EVERYTHING;
                }
                $inventory['skipped'][] = self::failure($subscription['name'], sprintf(
                    'the email archiving and backup settings of %s cannot be read: %s; its backups keep every snapshot until they can',
                    $subscription['name'],
                    $why
                ));
                continue;
            }
            $inventory['subscriptions'][$i]['retention'] = $effective->retention($files[$id] ?? SubscriptionSettings::blank($id));
        }

        return $inventory;
    }

    /** @return array{name: string, reason: string} the core's Skip shape: informational */
    public static function skip(string $name, string $reason): array
    {
        return ['name' => $name, 'reason' => $reason];
    }

    /**
     * A skipped entry the core counts as a failure ("invalid": true): an
     * --all run gives it a failed result and exits 1 (so the systemd unit
     * fails and a notice is sent), and the report has a failed row for it.
     * For something that should be backed up and is not, such as a
     * webspace Plesk could not report.
     *
     * @return array{name: string, reason: string, invalid: true}
     */
    public static function failure(string $name, string $reason): array
    {
        return ['name' => $name, 'reason' => $reason, 'invalid' => true];
    }
}
