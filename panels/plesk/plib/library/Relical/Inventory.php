<?php

declare(strict_types=1);

namespace Noiz\Relical;

/**
 * Builds the inventory the core reads from `inventory_command` (the
 * "Inventory contract" in the phase 2 plan).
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
 *         'mail_domains' => ['example.test', 'shop.example.test'],  // punycode
 *         'databases' => [['type' => 'mysql', 'name' => 'example_wp', 'local' => true]],
 *         'plan_items' => ['relical-mail'],
 *     ]
 *
 * `local` says whether the database lives on this server's own database
 * server (the only one the MySQL option file can reach); a missing `local`
 * counts as remote.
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

    /**
     * @param list<array<string, mixed>> $webspaces
     * @param list<string>               $filesRoots the core's roots.files
     * @return array{version: int, subscriptions: list<array<string, mixed>>, server: array<string, mixed>, skipped: list<array{name: string, reason: string}>}
     */
    public static function build(array $webspaces, string $scope, array $filesRoots = [Paths::FILES_ROOT]): array
    {
        $subscriptions = [];
        $skipped = [];
        $names = [];
        $ids = [];
        $mailOwner = [];
        $dbOwner = [];

        foreach ($webspaces as $webspace) {
            $name = (string) ($webspace['name'] ?? '');
            $id = (string) ($webspace['id'] ?? '');

            if ($name === Paths::SERVER_REPO) {
                $skipped[] = self::skip($name, 'the name is reserved for the Plesk configuration');
                continue;
            }
            if (!CoreRules::validDomain($name)) {
                $skipped[] = self::skip($name, 'the subscription name is not a lower-case (punycode) domain name');
                continue;
            }
            if (isset($names[$name])) {
                $skipped[] = self::skip($name, 'the subscription is listed twice');
                continue;
            }
            if (!CoreRules::validId($id)) {
                $skipped[] = self::skip($name, sprintf('the Plesk id "%s" is not valid', $id));
                continue;
            }
            if (isset($ids[$id])) {
                $skipped[] = self::skip($name, sprintf('the Plesk id %s is also used by %s', $id, $ids[$id]));
                continue;
            }

            $features = Coverage::features($scope, self::stringList($webspace['plan_items'] ?? []));
            if ($features === []) {
                continue; // not covered: nothing to back up, nothing to report
            }

            // Website files are backed up from home, so they need a valid
            // system user, ids and home. Databases do not: the core dumps
            // them with the administrator's credentials, and only their
            // restore (into home) needs a webspace. So a subscription
            // without web hosting is backed up for mail and for the
            // databases Plesk still lists for it (Plesk keeps them when
            // hosting is switched off).
            $sysUser = (string) ($webspace['sys_user'] ?? '');
            $uid = $webspace['uid'] ?? null;
            $gid = $webspace['gid'] ?? null;
            $home = (string) ($webspace['home'] ?? '');
            $rawDatabases = is_array($webspace['databases'] ?? null) ? $webspace['databases'] : [];
            $webError = (string) ($webspace['web_error'] ?? '');
            $webProblem = $webError !== '' ? $webError : self::webProblem($name, $sysUser, $uid, $gid, $home, $filesRoots);

            if ($webProblem !== null) {
                $noted = false;
                if (in_array(Coverage::FEATURE_FILES, $features, true) && ($sysUser !== '' || $webError !== '')) {
                    // No hosting at all is normal (a mail-only customer); a
                    // hosted webspace whose files cannot be backed up is a
                    // failure, so it is not quietly left out every night.
                    $skipped[] = self::failure($name, 'website files: not backed up: ' . $webProblem);
                    $noted = true;
                }
                $features = array_values(array_diff($features, [Coverage::FEATURE_FILES]));
                if ($rawDatabases === []) {
                    $features = array_values(array_diff($features, [Coverage::FEATURE_DB]));
                }
                if ($features === []) {
                    if (!$noted) {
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
            $subscriptions[] = [
                'id' => $id,
                'name' => $name,
                'renamed_from' => (string) ($webspace['renamed_from'] ?? ''),
                'sys_user' => $sysUser,
                'uid' => $uid,
                'gid' => $gid,
                'home' => $home,
                'features' => $features,
                'mail_domains' => self::mailDomains($name, self::stringList($webspace['mail_domains'] ?? [])),
                'files' => $home === '' ? [] : [$home],
                'file_excludes' => self::DEFAULT_FILE_EXCLUDES,
                'databases' => $databases,
                'destination' => '',
                'retention' => null,
            ];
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

        return [
            'version' => self::VERSION,
            'subscriptions' => $subscriptions,
            'server' => [
                'features' => ['panel-config'],
                'config_command' => Paths::panelConfigCommand(),
                'config_ext' => 'tar',
            ],
            'skipped' => $skipped,
        ];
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
     * The retention a subscription's backups keep while its settings file
     * cannot be read: every snapshot, so a file that is broken never makes
     * the core forget snapshots its administrator or client chose to keep.
     */
    public const KEEP_EVERYTHING = ['daily' => 10000, 'weekly' => 10000, 'monthly' => 10000, 'last' => 10000];

    /**
     * Puts each subscription's backup retention from its settings file
     * (design 4.6, through EffectiveSettings: the client's backup copies,
     * else the administrator's override, else null for the server's).
     * A subscription whose file cannot be read keeps every snapshot and
     * gets a failure entry, so the run fails and the administrator is told;
     * its backups still run.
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
