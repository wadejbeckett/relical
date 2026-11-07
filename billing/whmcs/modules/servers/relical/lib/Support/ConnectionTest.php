<?php

// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace WHMCS\Module\Server\Relical\Support;

use WHMCS\Module\Server\Relical\Api\ControlClient;
use WHMCS\Module\Server\Relical\Api\Credentials;
use WHMCS\Module\Server\Relical\Api\Exception\InvalidRequestException;
use WHMCS\Module\Server\Relical\Api\Exception\PermissionDeniedException;
use WHMCS\Module\Server\Relical\Api\Exception\PleskErrorException;

/**
 * Test Connection on a Relical for WHMCS server record (plan D5, W9).
 *
 * WHMCS runs it with the values on the server form, which may not be
 * saved yet, so it reads them from $params only: the host name (the
 * address when the record has none), the port (8443 when empty) and the
 * Plesk secret key in the Password field. It calls info and passes only a
 * server that speaks control API version 1 and offers every operation the
 * module calls; the extension's version is written to the activity log,
 * since WHMCS shows no text on success. Plesk's refusals of a wrong key
 * are explained in words an administrator can act on. The key never
 * reaches a message.
 */
final class ConnectionTest
{
    public const API_VERSION = 1;

    private const CREATE_KEY = 'plesk bin secret_key --create -ip-address <the address of this WHMCS server>';

    private function __construct()
    {
    }

    /**
     * @param array<string, mixed> $params the module parameters of the server form
     * @param array<string, string> $tlsPins pins by lower-case host (Settings::tlsPins())
     * @return array{success: bool, error: string}
     */
    public static function run(array $params, array $tlsPins): array
    {
        $host = self::text($params['serverhostname'] ?? null);
        if ($host === '') {
            $host = self::text($params['serverip'] ?? null);
        }
        if ($host === '') {
            return self::failed('The server record has no host name or IP address of the Plesk server.');
        }
        $key = $params['serverpassword'] ?? null;
        if (!is_string($key) || $key === '') {
            return self::failed('The Password field is empty: it must hold a Plesk secret key of the Plesk administrator, created with ' . self::CREATE_KEY . '.');
        }
        $port = self::text($params['serverport'] ?? null);
        if ($port !== '' && preg_match('/^[1-9][0-9]{0,4}$/D', $port) !== 1) {
            return self::failed('The port "' . $port . '" is not a port number.');
        }

        try {
            $credentials = Credentials::create(
                $host,
                $key,
                $tlsPins[strtolower($host)] ?? null,
                $port === '' ? Credentials::DEFAULT_PORT : (int) $port
            );
        } catch (InvalidRequestException $e) {
            return self::failed('The server record cannot be used: ' . $e->getMessage() . '.');
        }

        $result = self::check($credentials);

        return ['success' => $result['success'], 'error' => $result['error']];
    }

    /**
     * Test Connection for a server record already saved (the module page's
     * Servers tab, plan D6): info on $credentials with the same checks as
     * run(), the version written to the activity log on success. The answer
     * names the extension's version whenever Plesk answered info; the key
     * never reaches the error.
     *
     * @return array{success: bool, error: string, version: ?string}
     */
    public static function check(Credentials $credentials): array
    {
        try {
            $info = ControlClient::forServer($credentials)->info();
        } catch (\Throwable $e) {
            return self::failed($credentials->mask(self::explain($e, $credentials->serverKey()))) + ['version' => null];
        }

        if ($info->apiVersion !== self::API_VERSION) {
            return self::failed(sprintf(
                'Relical for Plesk %s on %s speaks control API version %d; this version of %s needs version %d.',
                $info->extensionVersion,
                $credentials->serverKey(),
                $info->apiVersion,
                Module::DISPLAY_NAME,
                self::API_VERSION
            )) + ['version' => $info->extensionVersion];
        }
        $missing = $info->missingOperations(ControlClient::OPERATIONS);
        if ($missing !== []) {
            return self::failed(sprintf(
                'Relical for Plesk %s on %s does not offer %s, which %s needs: update Relical for Plesk.',
                $info->extensionVersion,
                $credentials->serverKey(),
                implode(', ', $missing),
                Module::DISPLAY_NAME
            )) + ['version' => $info->extensionVersion];
        }

        if (function_exists('logActivity')) {
            logActivity(sprintf(
                '%s: Test Connection to %s passed: Relical for Plesk %s, control API version %d.',
                Module::DISPLAY_NAME,
                $credentials->serverKey(),
                $info->extensionVersion,
                $info->apiVersion
            ));
        }

        return ['success' => true, 'error' => '', 'version' => $info->extensionVersion];
    }

    /** What went wrong with a call, in words an administrator can act on. */
    public static function explain(\Throwable $e, string $server): string
    {
        if ($e instanceof PermissionDeniedException) {
            return sprintf(
                'Plesk on %s refused the key with error %d: the key must belong to a Plesk administrator. Create one as the administrator with %s and put it in the Password field.',
                $server,
                $e->pleskCode(),
                self::CREATE_KEY
            );
        }
        if ($e instanceof PleskErrorException && $e->pleskCode() === 11003) {
            return sprintf(
                'Plesk on %s refused the key with error 11003: the key is bound to another address. A Plesk secret key works only from the address it was created for; create one for this WHMCS server with %s and put it in the Password field.',
                $server,
                self::CREATE_KEY
            );
        }
        if ($e instanceof PleskErrorException && $e->pleskCode() === 1001) {
            return sprintf(
                'Plesk on %s does not know this key (error 1001): the Password field must hold the whole secret key, created on that Plesk server with %s.',
                $server,
                self::CREATE_KEY
            );
        }

        return $e->getMessage();
    }

    /** @return array{success: bool, error: string} */
    private static function failed(string $error): array
    {
        return ['success' => false, 'error' => $error];
    }

    private static function text(mixed $value): string
    {
        if (is_int($value)) {
            return (string) $value;
        }

        return is_string($value) ? trim($value) : '';
    }
}
