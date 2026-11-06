<?php

// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace WHMCS\Module\Server\Relical\Api\Result;

use WHMCS\Module\Server\Relical\Api\Exception\MalformedResponseException;

/**
 * The answer to usage (contract 4.5 and 7b.2): the usage document, filtered
 * to a subscription or a domain when the call named one. A document of
 * another format or version is refused whole, so a reading the module cannot
 * be sure of is never billed (plan D3).
 */
final class Usage
{
    public const FORMAT = 'relical-usage';

    public const VERSION = 1;

    /**
     * @param list<UsageArchive> $domains
     * @param list<HeldArchive> $heldArchives
     * @param list<array<array-key, mixed>> $subscriptions
     */
    private function __construct(
        public readonly string $generated,
        public readonly string $serverId,
        public readonly string $relical,
        public readonly array $domains,
        public readonly array $heldArchives,
        public readonly array $subscriptions,
    ) {
    }

    /** @param array<array-key, mixed> $answer */
    public static function fromAnswer(array $answer): self
    {
        $document = Reader::of($answer, 'the answer to usage');
        if ($document->string('format') !== self::FORMAT || $document->count('version') !== self::VERSION) {
            throw new MalformedResponseException('the answer to usage is not a ' . self::FORMAT . ' document of version ' . self::VERSION);
        }

        return new self(
            $document->time('generated'),
            $document->string('server_id'),
            $document->string('relical'),
            array_map(UsageArchive::read(...), $document->objects('domains')),
            array_map(HeldArchive::read(...), $document->objects('held_archives')),
            array_map(static fn (Reader $entry): array => $entry->raw(), $document->objects('subscriptions')),
        );
    }

    /** The entry of the domain with this GUID, or null. */
    public function domainByGuid(string $guid): ?UsageArchive
    {
        foreach ($this->domains as $entry) {
            if ($entry->domain->guid === $guid) {
                return $entry;
            }
        }

        return null;
    }

    /**
     * The held archives whose last domain had this GUID.
     *
     * @return list<HeldArchive>
     */
    public function heldForGuid(string $guid): array
    {
        return array_values(array_filter(
            $this->heldArchives,
            static fn (HeldArchive $held): bool => $held->lastDomain->guid === $guid
        ));
    }

    /**
     * What the module log keeps of a usage answer by default (plan D5): no
     * domain, subscription or login, only when it was written, how many
     * entries it holds and their total sizes.
     *
     * @return array{generated: string, server_id: string, domains: int, blocked: int, held_archives: int, stored_bytes: int, archived_bytes: int, bytes_at_provider: int}
     */
    public function summary(): array
    {
        $stored = 0;
        $archived = 0;
        $atProvider = 0;
        $blocked = 0;
        foreach ($this->domains as $entry) {
            $stored += $entry->storedBytes;
            $archived += $entry->archivedBytes;
            $atProvider += $entry->bytesAtProvider;
            $blocked += $entry->state === 'blocked' ? 1 : 0;
        }

        return [
            'generated' => $this->generated,
            'server_id' => $this->serverId,
            'domains' => count($this->domains),
            'blocked' => $blocked,
            'held_archives' => count($this->heldArchives),
            'stored_bytes' => $stored,
            'archived_bytes' => $archived,
            'bytes_at_provider' => $atProvider,
        ];
    }
}
