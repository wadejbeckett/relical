<?php

// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace WHMCS\Module\Server\Relical\Support;

/**
 * Runs the body of a WHMCS hook so that a fault in this module can never stop
 * WHMCS's invoice run, its cron, or another client's page (plan D4). Anything
 * the body throws is caught, written to the activity log in one line, recorded
 * as a difference in reconciliation group 14 ("errors caught in hooks"), and
 * the hook answers with its fallback. Nothing is ever rethrown, not even when
 * the log or the recorder fails as well.
 */
final class HookGuard
{
    /** D4 group 14: errors caught in hooks since the last mail. */
    public const DIFFERENCE_GROUP = 14;

    public const DIFFERENCE_KIND = 'hook-error';

    /** The longest fault description kept, in characters. */
    public const MAX_MESSAGE_CHARS = 500;

    /** @var \Closure(string): void */
    private \Closure $log;

    /**
     * @param (\Closure(string): void)|null $log where the one-line messages go;
     *        WHMCS's logActivity() when null
     */
    public function __construct(private readonly DifferenceRecorder $recorder, ?\Closure $log = null)
    {
        $this->log = $log ?? static function (string $message): void {
            logActivity($message);
        };
    }

    /**
     * The guard of a hook in a running WHMCS: faults are recorded in
     * mod_relical_differences and logged with logActivity(). Building it
     * touches nothing, so a hook builds it before anything can fail.
     */
    public static function forWhmcs(): self
    {
        return new self(new DifferenceTable());
    }

    /**
     * Runs $body once and returns its answer, or $fallback when it threw.
     *
     * @template T
     * @param callable(): T $body
     * @param T $fallback
     * @return T
     */
    public function run(string $hook, callable $body, mixed $fallback = null, ?int $addonId = null): mixed
    {
        try {
            return $body();
        } catch (\Throwable $fault) {
            $this->report($hook, $fault, $addonId);

            return $fallback;
        }
    }

    private function report(string $hook, \Throwable $fault, ?int $addonId): void
    {
        $description = self::describe($fault);
        $this->log(sprintf(
            '%s: the %s hook stopped on an error and WHMCS went on: %s',
            Module::DISPLAY_NAME,
            $hook,
            $description
        ));

        try {
            $this->recorder->record(
                self::DIFFERENCE_GROUP,
                self::DIFFERENCE_KIND,
                sprintf('%s: %s', $hook, $description),
                $addonId
            );
        } catch (\Throwable $recordFault) {
            $this->log(sprintf(
                '%s: the error in the %s hook could not be recorded as a difference: %s',
                Module::DISPLAY_NAME,
                $hook,
                self::describe($recordFault)
            ));
        }
    }

    private function log(string $message): void
    {
        try {
            ($this->log)($message);
        } catch (\Throwable) {
            // The activity log itself failed: the difference is still
            // recorded, and nothing may reach WHMCS from here.
        }
    }

    /** "Class: message (File.php:12)", on one line and bounded. */
    private static function describe(\Throwable $fault): string
    {
        return sprintf(
            '%s: %s (%s:%d)',
            $fault::class,
            self::bounded($fault->getMessage()),
            basename($fault->getFile()),
            $fault->getLine()
        );
    }

    private static function bounded(string $text): string
    {
        $text = trim((string) preg_replace('/[\r\n\t\v\f]+/', ' ', $text));
        if (preg_match('//u', $text) !== 1) {
            // Not valid UTF-8: keep the ASCII and mark the rest.
            $text = (string) preg_replace('/[\x80-\xFF]/', '?', $text);
        }
        if (preg_match('/^.{' . self::MAX_MESSAGE_CHARS . '}(?=.)/su', $text, $cut) === 1) {
            return $cut[0] . '…';
        }

        return $text;
    }
}
