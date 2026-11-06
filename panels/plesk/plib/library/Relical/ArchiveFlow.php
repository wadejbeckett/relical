<?php

declare(strict_types=1);

namespace Noiz\Relical;

use RuntimeException;

/**
 * What each customer email archive screen may do for a viewer, decided
 * before the screen runs any root script, and which domains the screens
 * offer. Pure; ArchiveController calls gate() as the first statement of
 * every action (RestoreFlowTest pins that for every controller).
 */
final class ArchiveFlow
{
    public const PROCEED = 'proceed';
    /** "Permission denied": no root script runs. */
    public const DENY = 'deny';

    /** What an action needs: the archive pages, or the settings as well. */
    public const NEEDS_ARCHIVE = 'archive';
    public const NEEDS_SETTINGS = 'settings';

    /** Each action of ArchiveController and what it needs. */
    public const ACTIONS = [
        'index' => self::NEEDS_ARCHIVE,
        'settings' => self::NEEDS_SETTINGS,
        'removal' => self::NEEDS_SETTINGS,
        'restore' => self::NEEDS_ARCHIVE,
        'status' => self::NEEDS_ARCHIVE,
    ];

    /** The archive states (usage.json, contract 4.5) that show the "Email archive" button. */
    public const BUTTON_STATES = ['active', 'frozen'];

    public static function gate(ArchiveAccess $access, string $action): string
    {
        if (!array_key_exists($action, self::ACTIONS) || !$access->allowed()) {
            return self::DENY;
        }
        if (self::ACTIONS[$action] === self::NEEDS_SETTINGS && !$access->maySettings()) {
            return self::DENY;
        }

        return self::PROCEED;
    }

    /**
     * The subscription's archived domains from archive-read.php `domains`.
     *
     * @param mixed $data the decoded answer
     * @return list<array{id: string, name: string, guid: string, archive: ?string, state: string}>
     * @throws RuntimeException when the answer is not that of `domains` for this subscription
     */
    public static function domains($data, string $subscriptionId, string $subscription): array
    {
        if (!is_array($data) || !is_array($data['domains'] ?? null)) {
            throw new RuntimeException(is_array($data) && is_string($data['error'] ?? null) ? $data['error'] : 'the archived domains could not be read');
        }
        if (($data['subscription']['id'] ?? null) !== $subscriptionId || ($data['subscription']['name'] ?? null) !== $subscription) {
            throw new RuntimeException('the archived domains of another subscription were answered');
        }

        return ArchiveRead::subscriptionDomains(['domains' => array_map(
            static fn ($d): mixed => is_array($d) ? [
                'domain' => ['id' => $d['id'] ?? null, 'name' => $d['name'] ?? null, 'guid' => $d['guid'] ?? null],
                'subscription' => ['id' => $subscriptionId, 'name' => $subscription],
                'archive' => ['id' => $d['archive'] ?? null, 'state' => $d['state'] ?? null],
            ] : null,
            $data['domains']
        )], $subscriptionId, $subscription);
    }

    /**
     * Whether the "Email archive" button shows: the viewer may use the
     * archive pages and a domain of the subscription has an archive that
     * is active or frozen. Hiding the button is not the security boundary;
     * every action gates again.
     *
     * @param list<array{state: string}> $domains from domains()
     */
    public static function buttonVisible(ArchiveAccess $access, array $domains): bool
    {
        if (!$access->allowed()) {
            return false;
        }
        foreach ($domains as $domain) {
            if (in_array($domain['state'] ?? null, self::BUTTON_STATES, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the client's settings are closed: the administrator froze
     * the subscription, or the core lists an archive of it frozen (by the
     * administrator, the control interface or the panel's suspension).
     * Frozen means frozen (plan 5.9 item 8), for customers and
     * administrators alike; subscription-settings.php refuses the writes
     * as root as well.
     *
     * @param array{admin: array{frozen: bool}} $doc     the subscription's settings
     * @param list<array{state: string}>        $domains from domains()
     */
    public static function settingsFrozen(array $doc, array $domains): bool
    {
        if (($doc['admin']['frozen'] ?? null) === true) {
            return true;
        }
        foreach ($domains as $domain) {
            if (($domain['state'] ?? null) === 'frozen') {
                return true;
            }
        }

        return false;
    }

    /**
     * The archived domains with the administrator's freeze applied at
     * once: while the subscription's settings say admin.frozen, every one
     * reads as frozen (one sentence on the overview, no restore), before
     * the next archive run brings the core's recorded state up to date.
     * restore-run.php refuses every freeze as root as well
     * (ArchiveRequest::frozenCheck()).
     *
     * @template T of array{state: string}
     * @param list<T>                           $domains from domains()
     * @param array{admin: array{frozen: bool}} $doc     the subscription's settings
     * @return list<T>
     */
    public static function withAdminFreeze(array $domains, array $doc): array
    {
        if (($doc['admin']['frozen'] ?? null) !== true) {
            return $domains;
        }

        foreach ($domains as $n => $domain) {
            $domains[$n]['state'] = 'frozen';
        }

        return $domains;
    }

    /**
     * The domains a restore can be started for: archived and active (a
     * frozen archive offers no restore, design 6.1).
     *
     * @param list<array{name: string, state: string}> $domains
     * @return list<string>
     */
    public static function restorable(array $domains): array
    {
        $out = [];
        foreach ($domains as $domain) {
            if (($domain['state'] ?? null) === 'active') {
                $out[] = $domain['name'];
            }
        }

        return $out;
    }
}
