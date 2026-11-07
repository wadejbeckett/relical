<?php

// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace WHMCS\Module\Server\Relical\Support;

use WHMCS\Module\Server\Relical\Api\Credentials;
use WHMCS\Module\Server\Relical\Api\Exception\InvalidRequestException;
use WHMCS\Module\Server\Relical\Whmcs\CapsuleRepository;
use WHMCS\Module\Server\Relical\Whmcs\Repository;
use WHMCS\Module\Server\Relical\Whmcs\ServerRow;
use WHMCS\Module\Server\Relical\Whmcs\ServiceRow;

/**
 * Finds the Relical for WHMCS server record and its Plesk secret key for an
 * addon (plan D5 "Which server record"), in this order:
 *
 * 1. the addon's own server, when it is a record of type relical: with the
 *    key WHMCS passed as serverpassword when the module call carries the
 *    server parameters for that record, else with the record's Password
 *    field opened by WHMCS's DecryptPassword (a module call for an addon
 *    may lack the server parameters, plan 5.3 item 1);
 * 2. else the one enabled Relical record whose host name (its address when
 *    it has none) is that of the parent service's server, compared without
 *    case;
 * 3. else nothing: a ServerResolutionException naming the host, never a
 *    guess. Two enabled candidates are refused, not chosen between.
 *
 * The parent service's server is read for its host name only. It is
 * usually the WHMCS Plesk module's own record, which may hold a reseller
 * login; its password is never decrypted or sent, and server parameters
 * WHMCS passes for a record of another type are ignored.
 *
 * The certificate pin of the host comes from the tls_pins setting. The
 * port is the record's, or 8443 when it has none. No message carries a
 * password, encrypted or not.
 */
final class ServerResolver
{
    /** @var \Closure(ServerRow): string */
    private readonly \Closure $decrypt;

    /**
     * @param array<string, string> $tlsPins pins by lower-case host (Settings::tlsPins())
     * @param (\Closure(string): string)|null $decrypt opens an encrypted
     *        tblservers.password; WHMCS's DecryptPassword by default
     */
    public function __construct(
        private readonly Repository $whmcs,
        private readonly array $tlsPins,
        ?\Closure $decrypt = null,
    ) {
        $open = $decrypt ?? self::decryptPassword(...);
        $this->decrypt = static function (ServerRow $server) use ($open): string {
            try {
                return $open($server->encryptedPassword);
            } catch (ServerResolutionException $e) {
                throw new ServerResolutionException(sprintf(
                    'WHMCS could not decrypt the Password field of server record #%d: %s',
                    $server->id,
                    $e->getMessage()
                ));
            }
        };
    }

    /** The resolver on WHMCS's own database and the addon module's settings. */
    public static function fromWhmcs(): self
    {
        $whmcs = CapsuleRepository::fromWhmcs();

        return new self($whmcs, Settings::load($whmcs)->tlsPins());
    }

    /**
     * The server for a module call made for an addon ($params of
     * relical_CreateAccount and the other functions).
     *
     * @param array<string, mixed> $params
     */
    public function forAddonCall(array $params): ResolvedServer
    {
        $addonId = self::positiveInt($params['addonId'] ?? null);
        if ($addonId === null) {
            throw new ServerResolutionException('The module call carries no addon id.');
        }
        $serverId = self::positiveInt($params['serverid'] ?? null);
        $password = $params['serverpassword'] ?? null;
        if ($serverId !== null && is_string($password) && $password !== '') {
            $server = $this->whmcs->server($serverId);
            if ($server !== null && $server->type === Module::SERVER_MODULE) {
                return new ResolvedServer($server->id, $this->credentials($server, $password), ResolvedServer::FROM_PARAMS);
            }
        }

        return $this->forAddon($addonId);
    }

    /** The server of an addon from WHMCS's tables alone (hooks, cron). */
    public function forAddon(int $addonId): ResolvedServer
    {
        $addon = $this->whmcs->addon($addonId);
        if ($addon === null) {
            throw new ServerResolutionException(sprintf('Addon #%d does not exist in WHMCS.', $addonId));
        }
        if ($addon->serverId > 0) {
            $own = $this->whmcs->server($addon->serverId);
            if ($own !== null && $own->type === Module::SERVER_MODULE) {
                return $this->resolved($own, ResolvedServer::FROM_ADDON_SERVER);
            }
        }

        $service = $this->whmcs->service($addon->serviceId);
        if ($service === null) {
            throw new ServerResolutionException(sprintf(
                'The hosting service #%d of addon #%d does not exist in WHMCS.',
                $addon->serviceId,
                $addonId
            ));
        }

        return $this->byHost($service, sprintf(' of addon #%d', $addonId));
    }

    /**
     * The server of a hosting service for an addon it does not have yet
     * (the client page's order, plan D2.3): step 2 alone, the one enabled
     * Relical record of the host of the service's own server.
     */
    public function forService(ServiceRow $service): ResolvedServer
    {
        return $this->byHost($service, '');
    }

    private function byHost(ServiceRow $service, string $of): ResolvedServer
    {
        $parent = $service->serverId > 0 ? $this->whmcs->server($service->serverId) : null;
        $host = $parent === null ? '' : self::hostOf($parent);
        if ($host === '') {
            throw new ServerResolutionException(sprintf(
                'The hosting service #%d%s has no server with a host name, so its Relical for WHMCS server record cannot be found.',
                $service->id,
                $of
            ));
        }

        $enabled = [];
        $disabled = [];
        foreach ($this->whmcs->relicalServers() as $candidate) {
            if (self::hostOf($candidate) !== $host) {
                continue;
            }
            if ($candidate->disabled) {
                $disabled[] = '#' . $candidate->id;
            } else {
                $enabled[] = $candidate;
            }
        }
        if (count($enabled) > 1) {
            throw new ServerResolutionException(sprintf(
                'More than one Relical for WHMCS server record for %s (%s): assign the addon its server, or keep one record for the host.',
                $host,
                implode(', ', array_map(static fn (ServerRow $s): string => '#' . $s->id, $enabled))
            ));
        }
        if ($enabled === []) {
            if ($disabled !== []) {
                throw new ServerResolutionException(sprintf(
                    'The Relical for WHMCS server record for %s (%s) is disabled.',
                    $host,
                    implode(', ', $disabled)
                ));
            }
            throw new ServerResolutionException('No Relical for WHMCS server record for ' . $host);
        }

        return $this->resolved($enabled[0], ResolvedServer::FROM_HOST);
    }

    /** A Relical for WHMCS server record named by its id, key decrypted. */
    public function forServer(int $serverId): ResolvedServer
    {
        $server = $this->whmcs->server($serverId);
        if ($server === null) {
            throw new ServerResolutionException(sprintf('Server record #%d does not exist in WHMCS.', $serverId));
        }
        if ($server->type !== Module::SERVER_MODULE) {
            throw new ServerResolutionException(sprintf('Server record #%d is not a Relical for WHMCS server record.', $serverId));
        }

        return $this->resolved($server, ResolvedServer::FROM_RECORD);
    }

    private function resolved(ServerRow $server, string $source): ResolvedServer
    {
        return new ResolvedServer($server->id, $this->credentials($server, ($this->decrypt)($server)), $source);
    }

    private function credentials(ServerRow $server, #[\SensitiveParameter] string $key): Credentials
    {
        if ($key === '') {
            throw new ServerResolutionException(sprintf(
                'The Relical for WHMCS server record #%d (%s) has no Plesk secret key in its Password field.',
                $server->id,
                $server->name
            ));
        }
        $host = self::hostOf($server);
        try {
            return Credentials::create(
                $host,
                $key,
                $this->tlsPins[$host] ?? null,
                $server->port !== null && $server->port > 0 ? $server->port : Credentials::DEFAULT_PORT
            );
        } catch (InvalidRequestException $e) {
            throw new ServerResolutionException(sprintf(
                'The Relical for WHMCS server record #%d (%s) cannot be used: %s.',
                $server->id,
                $server->name,
                $e->getMessage()
            ));
        }
    }

    /** The record's host name, else its address, lower case. */
    private static function hostOf(ServerRow $server): string
    {
        $host = trim($server->hostname);

        return strtolower($host !== '' ? $host : trim($server->ipAddress));
    }

    private static function positiveInt(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value > 0 ? $value : null;
        }
        if (is_string($value) && preg_match('/^[1-9][0-9]{0,9}$/D', $value) === 1) {
            return (int) $value;
        }

        return null;
    }

    /**
     * WHMCS's DecryptPassword (https://developers.whmcs.com/api-reference/decryptpassword/):
     * password2 the encrypted string; the answer carries password.
     */
    private static function decryptPassword(string $encrypted): string
    {
        if (!function_exists('localAPI')) {
            throw new ServerResolutionException('the WHMCS API is not available');
        }
        $answer = localAPI('DecryptPassword', ['password2' => $encrypted]);
        if (($answer['result'] ?? null) !== 'success' || !is_string($answer['password'] ?? null)) {
            $message = $answer['message'] ?? null;
            throw new ServerResolutionException(is_string($message) && $message !== '' ? $message : 'DecryptPassword gave no password');
        }

        return $answer['password'];
    }
}
