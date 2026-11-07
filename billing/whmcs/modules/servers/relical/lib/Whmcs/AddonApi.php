<?php

// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace WHMCS\Module\Server\Relical\Whmcs;

/**
 * The one WHMCS API command that changes an addon's status, through
 * localAPI: UpdateClientAddon with `id` and `status`
 * (https://developers.whmcs.com/api-reference/updateclientaddon/). The
 * converger makes a Pending addon Active after its own create, and the
 * overdue fallback suspends, terminates and unsuspends (plan D4). The module
 * never writes tblhostingaddons itself.
 *
 * An answer whose result is not "success" throws \RuntimeException with
 * WHMCS's message; so does a missing localAPI.
 */
final class AddonApi
{
    /** The statuses the module sets (tblhostingaddons.status). */
    public const STATUSES = ['Active', 'Suspended', 'Terminated'];

    /** @var \Closure(string, array<string, mixed>): array<string, mixed> */
    private readonly \Closure $call;

    /**
     * @param (\Closure(string, array<string, mixed>): array<string, mixed>)|null $call localAPI() when null
     */
    public function __construct(?\Closure $call = null)
    {
        $this->call = $call ?? static function (string $command, array $values): array {
            if (!function_exists('localAPI')) {
                throw new \RuntimeException('the WHMCS API is not available');
            }

            return localAPI($command, $values);
        };
    }

    /** @throws \RuntimeException when WHMCS does not set it */
    public function setStatus(int $addonId, string $status): void
    {
        if ($addonId < 1) {
            throw new \InvalidArgumentException("an addon id is 1 or more, not $addonId");
        }
        if (!in_array($status, self::STATUSES, true)) {
            throw new \InvalidArgumentException('the module sets no addon status ' . json_encode($status));
        }
        $answer = ($this->call)('UpdateClientAddon', ['id' => $addonId, 'status' => $status]);
        if (($answer['result'] ?? null) !== 'success') {
            $why = is_string($answer['message'] ?? null) && $answer['message'] !== '' ? $answer['message'] : 'no reason given';
            throw new \RuntimeException(sprintf('WHMCS did not set add-on %d %s: %s', $addonId, $status, $why));
        }
    }
}
