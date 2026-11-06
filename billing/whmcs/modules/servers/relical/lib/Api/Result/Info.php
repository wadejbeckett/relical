<?php

// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace WHMCS\Module\Server\Relical\Api\Result;

/** The answer to info (contract 7b.2): what the Relical for Plesk server offers. */
final class Info
{
    /**
     * @param list<string> $operations
     * @param list<string> $functions
     */
    private function __construct(
        public readonly int $apiVersion,
        public readonly string $extensionVersion,
        public readonly string $serverId,
        public readonly array $operations,
        public readonly array $functions,
        public readonly string $planItem,
    ) {
    }

    /** @param array<array-key, mixed> $answer */
    public static function fromAnswer(array $answer): self
    {
        $object = Reader::of($answer, 'the answer to info');

        return new self(
            $object->count('api_version'),
            $object->string('extension_version'),
            $object->string('server_id'),
            $object->strings('operations'),
            $object->strings('functions'),
            $object->string('plan_item'),
        );
    }

    /**
     * The operations of $required that the server does not offer.
     *
     * @param list<string> $required
     * @return list<string>
     */
    public function missingOperations(array $required): array
    {
        return array_values(array_diff($required, $this->operations));
    }
}
