<?php

declare(strict_types=1);

namespace Noiz\Relical;

use InvalidArgumentException;
use RuntimeException;

/**
 * The usage document the core writes to /var/lib/relical/usage.json
 * (contract 4.5): every archived domain with its archive's state and sizes,
 * every subscription of the last validated inventory with its backup, and
 * every held archive. The extension adds nothing to it: usage.php prints
 * it and the control interface's `usage` answers it, both filtered here,
 * and the control interface's archive answers read a domain's archive from
 * it (domainArchive(), heldArchive()).
 *
 * The core writes the document atomically; this class reads it as it is,
 * checks the keys it relies on and their types, and keeps every other key,
 * so an additive key of a later core passes through to the caller. A
 * document that does not fit is refused as a whole, never used in part.
 */
final class UsageDocument
{
    public const FORMAT = 'relical-usage';
    public const VERSION = 1;

    /** The archive states of `domains[]` (4.5): `blocked` while two archives carry the domain's binding. */
    public const DOMAIN_STATES = ['active', 'frozen', 'blocked'];

    private const ID = '/^[1-9][0-9]{0,9}$/D';
    private const GUID = '/^[0-9a-f][0-9a-f-]{7,63}$/D';
    private const ARCHIVE_ID = '/^a[0-9a-f]{16}$/D';
    private const TIME = '/^[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2}Z$/D';
    /** Larger than any document a server writes (4.5, 3.7: about 400 bytes per domain). */
    private const MAX_BYTES = 64 * 1024 * 1024;

    /** @var array<string, mixed> */
    private array $doc;

    /** @param array<string, mixed> $doc as decode() returns it */
    private function __construct(array $doc)
    {
        $this->doc = $doc;
    }

    /**
     * Reads the document; null when the core has not written one yet.
     *
     * @throws RuntimeException when it cannot be read or does not fit 4.5
     */
    public static function load(string $path): ?self
    {
        if (is_link($path)) {
            throw new RuntimeException(sprintf('%s is a symbolic link', $path));
        }
        if (!file_exists($path)) {
            return null;
        }
        if (!is_file($path) || filesize($path) > self::MAX_BYTES) {
            throw new RuntimeException(sprintf('%s is not a usage document', $path));
        }
        $json = @file_get_contents($path);
        if ($json === false) {
            throw new RuntimeException(sprintf('could not read %s', $path));
        }
        try {
            return self::decode($json);
        } catch (InvalidArgumentException $e) {
            throw new RuntimeException(sprintf('%s does not fit the usage document: %s', $path, $e->getMessage()));
        }
    }

    /** @throws InvalidArgumentException naming what does not fit */
    public static function decode(string $json): self
    {
        $doc = json_decode($json, true, 64);
        if (!is_array($doc) || array_is_list($doc)) {
            throw new InvalidArgumentException('the usage document is not a JSON object');
        }
        if (($doc['format'] ?? null) !== self::FORMAT || ($doc['version'] ?? null) !== self::VERSION) {
            throw new InvalidArgumentException(sprintf('the usage document must be format %s version %d', self::FORMAT, self::VERSION));
        }
        foreach (['generated', 'server_id'] as $key) {
            if (!is_string($doc[$key] ?? null)) {
                throw new InvalidArgumentException(sprintf('the usage document has no %s', $key));
            }
        }
        foreach (['domains', 'subscriptions', 'held_archives'] as $key) {
            if (!is_array($doc[$key] ?? null) || !array_is_list($doc[$key])) {
                throw new InvalidArgumentException(sprintf('the usage document\'s %s is not a list', $key));
            }
        }
        foreach ($doc['domains'] as $i => $entry) {
            self::domainEntry($entry, sprintf('domains[%d]', $i));
        }
        foreach ($doc['subscriptions'] as $i => $entry) {
            $where = sprintf('subscriptions[%d]', $i);
            self::object($entry, $where);
            self::idName($entry, $where);
        }
        foreach ($doc['held_archives'] as $i => $entry) {
            self::heldEntry($entry, sprintf('held_archives[%d]', $i));
        }

        return new self($doc);
    }

    /** @return array<string, mixed> the whole document */
    public function document(): array
    {
        return $this->doc;
    }

    /**
     * The document for one subscription, or one domain of it (contract
     * 7b.2 `usage`): `domains` keeps that subscription's entries (with a
     * domain, that domain's only), `subscriptions` that subscription's
     * entry, `held_archives` the archives whose last subscription it was.
     * A domain is named by its id, its name or both, matched together.
     *
     * @return array<string, mixed>
     */
    public function filtered(?string $subscriptionId, ?string $domainId = null, ?string $domainName = null): array
    {
        $doc = $this->doc;
        if ($subscriptionId === null) {
            return $doc;
        }
        $doc['domains'] = array_values(array_filter(
            $doc['domains'],
            static fn (array $d): bool => $d['subscription']['id'] === $subscriptionId
                && ($domainId === null || $d['domain']['id'] === $domainId)
                && ($domainName === null || $d['domain']['name'] === $domainName)
        ));
        $doc['subscriptions'] = array_values(array_filter($doc['subscriptions'], static fn (array $s): bool => $s['id'] === $subscriptionId));
        $doc['held_archives'] = array_values(array_filter($doc['held_archives'], static fn (array $h): bool => $h['last_subscription']['id'] === $subscriptionId));

        return $doc;
    }

    /**
     * The name the document knows for a subscription id (its entry in
     * `subscriptions`, else the last subscription of a held archive), or
     * null.
     */
    public function subscriptionName(string $id): ?string
    {
        foreach ($this->doc['subscriptions'] as $s) {
            if ($s['id'] === $id) {
                return $s['name'];
            }
        }
        foreach ($this->doc['held_archives'] as $h) {
            if ($h['last_subscription']['id'] === $id) {
                return $h['last_subscription']['name'];
            }
        }

        return null;
    }

    /** The id the document knows for a subscription name, as subscriptionName() looks. */
    public function subscriptionId(string $name): ?string
    {
        foreach ($this->doc['subscriptions'] as $s) {
            if ($s['name'] === $name) {
                return $s['id'];
            }
        }
        foreach ($this->doc['held_archives'] as $h) {
            if ($h['last_subscription']['name'] === $name) {
                return $h['last_subscription']['id'];
            }
        }

        return null;
    }

    /**
     * The `archive` object of the domain with this GUID in `domains[]`, or
     * null when no archive of it is active, frozen or blocked.
     *
     * @return ?array<string, mixed>
     */
    public function domainArchive(string $guid): ?array
    {
        foreach ($this->doc['domains'] as $d) {
            if ($d['domain']['guid'] === $guid) {
                return $d['archive'];
            }
        }

        return null;
    }

    /**
     * The held archive whose last domain has this GUID (the one held last
     * when there are several), or null. An archive held for an earlier
     * domain of the same name has another GUID and is not this domain's.
     *
     * @return ?array<string, mixed>
     */
    public function heldArchive(string $guid): ?array
    {
        $found = null;
        foreach ($this->doc['held_archives'] as $h) {
            if ($h['last_domain']['guid'] === $guid && ($found === null || strcmp($h['held_since'], $found['held_since']) > 0)) {
                $found = $h;
            }
        }

        return $found;
    }

    /** @param mixed $entry */
    private static function domainEntry($entry, string $where): void
    {
        self::object($entry, $where);
        foreach (['domain', 'subscription', 'archive'] as $key) {
            self::object($entry[$key] ?? null, $where . '.' . $key);
        }
        self::idName($entry['domain'], $where . '.domain');
        self::matching($entry['domain']['guid'] ?? null, self::GUID, $where . '.domain.guid');
        self::idName($entry['subscription'], $where . '.subscription');
        $archive = $entry['archive'];
        if (!in_array($archive['state'] ?? null, self::DOMAIN_STATES, true)) {
            throw new InvalidArgumentException(sprintf('%s.archive.state must be one of %s', $where, implode(', ', self::DOMAIN_STATES)));
        }
        if ($archive['state'] === 'blocked') {
            if (($archive['id'] ?? null) !== null) {
                throw new InvalidArgumentException(sprintf('%s.archive.id of a blocked domain must be null', $where));
            }
        } else {
            self::matching($archive['id'] ?? null, self::ARCHIVE_ID, $where . '.archive.id');
        }
        self::matching($archive['destination_owner'] ?? null, '/^(provider|client)$/D', $where . '.archive.destination_owner');
        foreach (['active_since', 'frozen_since', 'last_run', 'last_success'] as $key) {
            self::time($archive, $key, $where . '.archive');
        }
    }

    /** @param mixed $entry */
    private static function heldEntry($entry, string $where): void
    {
        self::object($entry, $where);
        self::matching($entry['archive'] ?? null, self::ARCHIVE_ID, $where . '.archive');
        foreach (['last_domain', 'last_subscription'] as $key) {
            self::object($entry[$key] ?? null, $where . '.' . $key);
            self::idName($entry[$key], $where . '.' . $key);
        }
        self::matching($entry['last_domain']['guid'] ?? null, self::GUID, $where . '.last_domain.guid');
        foreach (['held_since', 'purge_due'] as $key) {
            self::matching($entry[$key] ?? null, self::TIME, $where . '.' . $key);
        }
        self::matching($entry['destination_owner'] ?? null, '/^(provider|client)$/D', $where . '.destination_owner');
        foreach (['last_run', 'last_success'] as $key) {
            self::time($entry, $key, $where);
        }
    }

    /** @param mixed $value */
    private static function object($value, string $where): void
    {
        if (!is_array($value) || ($value !== [] && array_is_list($value))) {
            throw new InvalidArgumentException(sprintf('%s is not an object', $where));
        }
    }

    /** @param array<string, mixed> $value */
    private static function idName(array $value, string $where): void
    {
        self::matching($value['id'] ?? null, self::ID, $where . '.id');
        if (!is_string($value['name'] ?? null) || !CoreRules::validDomain($value['name'])) {
            throw new InvalidArgumentException(sprintf('%s.name is not a domain name', $where));
        }
    }

    /** @param array<string, mixed> $value */
    private static function time(array $value, string $key, string $where): void
    {
        if (!array_key_exists($key, $value)) {
            throw new InvalidArgumentException(sprintf('%s has no %s', $where, $key));
        }
        if ($value[$key] !== null) {
            self::matching($value[$key], self::TIME, $where . '.' . $key);
        }
    }

    /** @param mixed $value */
    private static function matching($value, string $pattern, string $where): void
    {
        if (!is_string($value) || preg_match($pattern, $value) !== 1) {
            throw new InvalidArgumentException(sprintf('%s is missing or malformed', $where));
        }
    }
}
