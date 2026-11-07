<?php

declare(strict_types=1);

namespace Noiz\Relical;

use InvalidArgumentException;
use RuntimeException;

/**
 * What archive-read.php asks the core for the archive screens (design 8.4):
 *
 *     status <subscription> <domain>         archive-status --domain D
 *     points <subscription> <domain> <mbx>   archive-points --domain D --from MBX
 *     list                                   archive-list --held (administrators)
 *     held-status <archive id>               archive-status --archive A (administrators: a held
 *                                            archive, or one whose binding is duplicated)
 *     domains <subscription id> <subscription>
 *                                            usage (the archived domains of one subscription)
 *     usage                                  usage (administrators: the whole document)
 *
 * The answers are cached for RestoreStore::CACHE_TTL seconds, like the
 * restore screens' reads, in the root-only restores directory, and cleared
 * after archive jobs (ArchiveJob) and restores. A cached answer belongs to
 * one subscription: status and points are stored under the subscription
 * the screens name, and only after the core's own answer has shown that
 * the domain's archive is recorded under that subscription (status names
 * it; points is checked against the status of the same domain and its
 * archive id). A domain that moves to another subscription is therefore
 * never answered from the cache of the one it left, and one subscription's
 * entries never serve another's. The held list is server-wide and stored
 * under `_server`, and so is `held-status` (the archives page's status of
 * one archive by its id, which may have no live subscription), keyed by
 * the archive id and cached only when the core answered for that archive.
 * `usage` answers the administrator's archives page with the whole usage
 * document, the same cached copy `domains` reads.
 *
 * `domains` answers which domains of one subscription have an archive
 * that is `active` or `frozen` (or `blocked` by a duplicated binding), for
 * the customer screens and their button: the core's usage document
 * (contract 4.5, stored facts only, no inventory) is cached under
 * `_server` as the core printed it, and only the entries whose
 * subscription has both the id and the name asked for are answered, with
 * nothing but each domain's id, name and GUID, its archive id and its
 * state. Nothing of another subscription leaves this script.
 *
 * Only one read per subscription (and one of the held list) runs at a time
 * (another request meanwhile gets BUSY at once), and the reads share the
 * server's RestoreStore::READ_SLOTS with the restore screens.
 */
final class ArchiveRead
{
    /** Below the screens' wait for a root script (60 s). */
    public const TIMEOUT = 50.0;

    public const BUSY = 'The archive of this subscription is being read for another page. Try again in a moment.';
    public const SERVER_BUSY = 'The server is busy reading archives and backups for other pages. Try again in a moment.';

    /** The states of usage.json's `domains[]` (contract 4.5) that `domains` answers. */
    public const DOMAIN_STATES = ['active', 'frozen', 'blocked'];

    /**
     * @param list<string> $args archive-read.php's arguments
     * @return array{kind: string, subscription: string, domain: string, mbx: string, id: string}
     * @throws InvalidArgumentException naming what was refused
     */
    public static function parseArgs(array $args): array
    {
        $args = array_values(array_map('strval', $args));
        $kind = $args[0] ?? '';
        $count = count($args);
        if (($kind === 'list' || $kind === 'usage') && $count === 1) {
            return ['kind' => $kind, 'subscription' => Paths::SERVER_REPO, 'domain' => '', 'mbx' => '', 'id' => ''];
        }
        if ($kind === 'held-status' && $count === 2) {
            return ['kind' => 'held-status', 'subscription' => Paths::SERVER_REPO, 'domain' => '', 'mbx' => '', 'id' => Command::archiveId($args[1])];
        }
        if ($kind === 'status' && $count === 3) {
            return ['kind' => 'status', 'subscription' => Command::domain($args[1]), 'domain' => Command::domain($args[2]), 'mbx' => '', 'id' => ''];
        }
        if ($kind === 'points' && $count === 4) {
            return ['kind' => 'points', 'subscription' => Command::domain($args[1]), 'domain' => Command::domain($args[2]), 'mbx' => Command::mailboxNumber($args[3]), 'id' => ''];
        }
        if ($kind === 'domains' && $count === 3) {
            return ['kind' => 'domains', 'subscription' => Command::domain($args[2]), 'domain' => '', 'mbx' => '', 'id' => SubscriptionSettings::id($args[1])];
        }

        throw new InvalidArgumentException('archive-read.php takes "status <subscription> <domain>", "points <subscription> <domain> <mailbox number>", "domains <subscription id> <subscription>", "held-status <archive id>", "usage" or "list"');
    }

    /**
     * The core command line of a read (after `relical -config <file>`).
     *
     * @param array{kind: string, domain: string, mbx: string} $read
     * @return list<string>
     */
    public static function cliArgs(array $read): array
    {
        $cli = match ($read['kind']) {
            'list' => ['archive-list', '--held'],
            'domains', 'usage' => ['usage'],
            'held-status' => ['archive-status', '--archive', $read['id']],
            'status' => ['archive-status', '--domain', $read['domain']],
            default => ['archive-points', '--domain', $read['domain'], '--from', $read['mbx']],
        };

        return array_slice(Command::parse($cli)->argv(), 3);
    }

    /**
     * Answers one read: from the cache, or from the core (then cached when
     * the answer passed its checks).
     *
     * @param array{kind: string, subscription: string, domain: string, mbx: string, id: string} $read from parseArgs()
     * @param callable(list<string>, float): array{code: int, stdout: string, stderr: string, timed_out: bool} $core
     * @return array{code: int, stdout: string, stderr: string}
     * @throws RuntimeException BUSY or SERVER_BUSY, or a core that did not answer in time
     */
    public static function answer(RestoreStore $store, array $read, callable $core, int $now): array
    {
        $store->ensure();
        if ($read['kind'] === 'domains') {
            return self::domains($store, $read, $core, $now);
        }
        if ($read['kind'] === 'usage') {
            $usage = self::usageDocument($store, $core, $now);

            return is_string($usage) ? ['code' => 0, 'stdout' => $usage, 'stderr' => ''] : $usage;
        }
        $cached = $store->cached($read['subscription'], self::cacheKind($read), $now, self::cacheKey($read));
        if ($cached !== null) {
            return ['code' => 0, 'stdout' => $cached, 'stderr' => ''];
        }
        $lock = $store->archiveReadLock($read['subscription']);
        if ($lock === null) {
            throw new RuntimeException(self::BUSY);
        }
        $slot = null;
        try {
            $slot = $store->readSlot();
            if ($slot === null) {
                throw new RuntimeException(self::SERVER_BUSY);
            }
            if ($read['kind'] === 'list') {
                return self::fetch($store, $read, $core, $now, static fn (array $data): ?string => array_is_list($data) ? null : 'the held list is not a list');
            }
            if ($read['kind'] === 'held-status') {
                return self::fetch($store, $read, $core, $now, static fn (array $data): ?string => ($data['archive'] ?? null) === $read['id'] ? null : 'the core answered for another archive');
            }
            // Points are answered only for a domain whose status shows it
            // in this subscription (from the cache, or asked now).
            $status = array_merge($read, ['kind' => 'status', 'mbx' => '']);
            $statusAnswer = $store->cached($read['subscription'], 'archive-status', $now, $read['domain']);
            if ($statusAnswer === null) {
                $fetched = self::fetch($store, $status, $core, $now, static fn (array $data): ?string => self::statusRefusal($data, $read));
                if ($read['kind'] === 'status' || $fetched['code'] !== 0) {
                    return $fetched;
                }
                $statusAnswer = $fetched['stdout'];
            }
            $archive = (string) (json_decode($statusAnswer, true)['archive'] ?? '');

            return self::fetch($store, $read, $core, $now, static fn (array $data): ?string => self::pointsRefusal($data, $read, $archive));
        } finally {
            if ($slot !== null) {
                RestoreStore::unlock($slot);
            }
            RestoreStore::unlock($lock);
        }
    }

    /**
     * The archived domains of one subscription, from the usage document
     * (cached server-wide as the core printed it).
     *
     * @param array{kind: string, subscription: string, domain: string, mbx: string, id: string} $read
     * @param callable(list<string>, float): array{code: int, stdout: string, stderr: string, timed_out: bool} $core
     * @return array{code: int, stdout: string, stderr: string}
     */
    private static function domains(RestoreStore $store, array $read, callable $core, int $now): array
    {
        $usage = self::usageDocument($store, $core, $now);
        if (!is_string($usage)) {
            return $usage;
        }
        $data = json_decode(trim($usage), true);
        $domains = self::subscriptionDomains(is_array($data) ? $data : [], $read['id'], $read['subscription']);

        return ['code' => 0, 'stdout' => json_encode(['subscription' => ['id' => $read['id'], 'name' => $read['subscription']], 'domains' => $domains], JSON_UNESCAPED_SLASHES) . "\n", 'stderr' => ''];
    }

    /**
     * The usage document as the core printed it, from the server's cache
     * or read now (and then cached), or the answer to give when it could
     * not be read: the core's own error, never the document.
     *
     * @param callable(list<string>, float): array{code: int, stdout: string, stderr: string, timed_out: bool} $core
     * @return string|array{code: int, stdout: string, stderr: string}
     */
    private static function usageDocument(RestoreStore $store, callable $core, int $now): string|array
    {
        $usage = $store->cached(Paths::SERVER_REPO, 'usage', $now);
        if ($usage !== null) {
            return $usage;
        }
        $lock = $store->archiveReadLock(Paths::SERVER_REPO);
        if ($lock === null) {
            throw new RuntimeException(self::BUSY);
        }
        $slot = null;
        try {
            $slot = $store->readSlot();
            if ($slot === null) {
                throw new RuntimeException(self::SERVER_BUSY);
            }
            $usageRead = ['kind' => 'domains', 'subscription' => Paths::SERVER_REPO, 'domain' => '', 'mbx' => '', 'id' => ''];
            $fetched = self::fetch($store, $usageRead, $core, $now, static fn (array $data): ?string => self::usageRefusal($data));
        } finally {
            if ($slot !== null) {
                RestoreStore::unlock($slot);
            }
            RestoreStore::unlock($lock);
        }
        if ($fetched['code'] !== 0) {
            // The core's own error names nothing of a subscription; it
            // is passed on, never the document.
            $error = json_decode(trim($fetched['stdout']), true);

            return ['code' => $fetched['code'], 'stdout' => json_encode(['error' => is_string($error['error'] ?? null) ? $error['error'] : 'the usage document could not be read'], JSON_UNESCAPED_SLASHES) . "\n", 'stderr' => ''];
        }

        return $fetched['stdout'];
    }

    /**
     * The entries of usage.json's `domains[]` whose subscription has this id
     * and this name, reduced to what the customer screens need; an entry
     * that does not fit the contract is left out.
     *
     * @param array<mixed> $usage the usage document (contract 4.5)
     * @return list<array{id: string, name: string, guid: string, archive: ?string, state: string}> sorted by name
     */
    public static function subscriptionDomains(array $usage, string $id, string $name): array
    {
        $out = [];
        foreach (is_array($usage['domains'] ?? null) ? $usage['domains'] : [] as $entry) {
            if (!is_array($entry) || ($entry['subscription']['id'] ?? null) !== $id || ($entry['subscription']['name'] ?? null) !== $name) {
                continue;
            }
            $domain = is_array($entry['domain'] ?? null) ? $entry['domain'] : [];
            $archive = is_array($entry['archive'] ?? null) ? $entry['archive'] : [];
            $state = $archive['state'] ?? null;
            $archiveId = $archive['id'] ?? null;
            if (!is_string($domain['name'] ?? null) || !CoreRules::validDomain($domain['name'])
                || !is_string($domain['id'] ?? null) || preg_match('/^[1-9][0-9]{0,9}$/D', $domain['id']) !== 1
                || !is_string($domain['guid'] ?? null) || preg_match('/^[0-9a-f][0-9a-f-]{7,63}$/D', $domain['guid']) !== 1
                || !in_array($state, self::DOMAIN_STATES, true)
                || ($state === 'blocked' ? $archiveId !== null : (!is_string($archiveId) || preg_match('/^a[0-9a-f]{16}$/D', $archiveId) !== 1))) {
                continue;
            }
            $out[$domain['name']] = ['id' => $domain['id'], 'name' => $domain['name'], 'guid' => $domain['guid'], 'archive' => $archiveId, 'state' => $state];
        }
        ksort($out, SORT_STRING);

        return array_values($out);
    }

    /** @param array<mixed> $data */
    private static function usageRefusal(array $data): ?string
    {
        if (($data['format'] ?? null) !== 'relical-usage' || ($data['version'] ?? null) !== 1 || !is_array($data['domains'] ?? null) || !array_is_list($data['domains'])) {
            return 'the core\'s answer is not a usage document';
        }

        return null;
    }

    /** @param array{kind: string} $read */
    private static function cacheKind(array $read): string
    {
        return in_array($read['kind'], ['domains', 'usage'], true) ? 'usage' : 'archive-' . $read['kind'];
    }

    /** @param array{kind: string, domain: string, mbx: string} $read */
    private static function cacheKey(array $read): string
    {
        return match ($read['kind']) {
            'list', 'domains', 'usage' => '',
            'held-status' => $read['id'],
            'status' => $read['domain'],
            default => $read['domain'] . "\0" . $read['mbx'],
        };
    }

    /**
     * Runs the read and caches its answer when the core succeeded and the
     * answer passed $refusal (null: accepted). A refused answer is replaced
     * by {"error": ...} with exit 1 and never cached.
     *
     * @param array{kind: string, subscription: string, domain: string, mbx: string} $read
     * @param callable(list<string>, float): array{code: int, stdout: string, stderr: string, timed_out: bool} $core
     * @param callable(array<mixed>): ?string $refusal
     * @return array{code: int, stdout: string, stderr: string}
     */
    private static function fetch(RestoreStore $store, array $read, callable $core, int $now, callable $refusal): array
    {
        $result = $core(self::cliArgs($read), self::TIMEOUT);
        if ($result['timed_out']) {
            throw new RuntimeException('the core did not answer within ' . (int) self::TIMEOUT . ' seconds');
        }
        if ($result['code'] !== 0) {
            return ['code' => $result['code'], 'stdout' => $result['stdout'], 'stderr' => $result['stderr']];
        }
        $data = json_decode(trim($result['stdout']), true);
        $why = is_array($data) ? $refusal($data) : 'the core\'s answer is not JSON';
        if ($why !== null) {
            return ['code' => 1, 'stdout' => json_encode(['error' => $why], JSON_UNESCAPED_SLASHES) . "\n", 'stderr' => $why . "\n"];
        }
        $store->cache($read['subscription'], self::cacheKind($read), $result['stdout'], $now, self::cacheKey($read));

        return ['code' => 0, 'stdout' => $result['stdout'], 'stderr' => $result['stderr']];
    }

    /**
     * @param array<mixed>                                    $data
     * @param array{subscription: string, domain: string} $read
     */
    private static function statusRefusal(array $data, array $read): ?string
    {
        if (!is_string($data['archive'] ?? null) || preg_match('/^a[0-9a-f]{16}$/D', $data['archive']) !== 1) {
            return 'the core\'s archive status names no archive';
        }
        if (($data['domain']['name'] ?? null) !== $read['domain']) {
            return sprintf('the core answered for another domain than %s', $read['domain']);
        }
        if (($data['subscription']['name'] ?? null) !== $read['subscription']) {
            return sprintf('the archive of %s is not recorded under subscription %s', $read['domain'], $read['subscription']);
        }

        return null;
    }

    /**
     * @param array<mixed>        $data
     * @param array{mbx: string} $read
     */
    private static function pointsRefusal(array $data, array $read, string $archive): ?string
    {
        if (($data['archive'] ?? null) !== $archive || $archive === '') {
            return 'the core answered for another archive';
        }
        if (($data['mbx'] ?? null) !== (int) $read['mbx']) {
            return 'the core answered for another mailbox';
        }

        return null;
    }
}
