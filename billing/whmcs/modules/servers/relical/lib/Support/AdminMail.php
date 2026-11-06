<?php

// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace WHMCS\Module\Server\Relical\Support;

/**
 * A mail to WHMCS's administrators through SendAdminEmail
 * (https://developers.whmcs.com/api-reference/sendadminemail/:
 * customsubject, custommessage, type system, account or support), sent as
 * the alert type of the settings (plan D4, D5). Telling the administrator
 * never decides an outcome: a mail WHMCS refuses, or an API that is not
 * there, is written to the activity log and send() answers false.
 */
final class AdminMail
{
    /** @var \Closure(string, array<string, mixed>): array<string, mixed> */
    private readonly \Closure $api;

    /** @var \Closure(string): void */
    private readonly \Closure $log;

    /**
     * @param string $type one of Settings::ALERT_TYPES
     * @param (\Closure(string, array<string, mixed>): array<string, mixed>)|null $api WHMCS's localAPI() by default
     * @param (\Closure(string): void)|null $log logActivity() by default
     */
    public function __construct(private readonly string $type, ?\Closure $api = null, ?\Closure $log = null)
    {
        $this->api = $api ?? static function (string $command, array $values): array {
            if (!function_exists('localAPI')) {
                throw new \RuntimeException('the WHMCS API is not available');
            }

            return localAPI($command, $values);
        };
        $this->log = $log ?? static function (string $message): void {
            if (function_exists('logActivity')) {
                logActivity($message);
            }
        };
    }

    /** Sends one mail; the message is plain text, shown with its line breaks. */
    public function send(string $subject, string $message): bool
    {
        try {
            $answer = ($this->api)('SendAdminEmail', [
                'customsubject' => $subject,
                'custommessage' => nl2br(htmlspecialchars($message, ENT_QUOTES | ENT_HTML5, 'UTF-8')),
                'type' => $this->type,
            ]);
            if (($answer['result'] ?? null) === 'success') {
                return true;
            }
            $why = is_string($answer['message'] ?? null) ? $answer['message'] : 'no reason given';
        } catch (\Throwable $e) {
            $why = $e->getMessage();
        }
        try {
            ($this->log)(sprintf('%s: the administrator could not be mailed "%s": %s', Module::DISPLAY_NAME, $subject, $why));
        } catch (\Throwable) {
            // Neither the mail nor the log: nothing may stop the caller.
        }

        return false;
    }
}
