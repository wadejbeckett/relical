<?php

declare(strict_types=1);

namespace Relical\Whmcs\Tests\Support;

use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\Connection;
use Illuminate\Database\Events\QueryExecuted;

/**
 * Runs a test's work once, right after the first statement on a connection
 * that the test's matcher picks: what another request does between two
 * statements of the code under test. The work runs disarmed, so its own
 * statements do not trigger it again.
 */
final class AfterQuery implements Dispatcher
{
    private bool $armed = true;

    /**
     * @param \Closure(QueryExecuted): bool $matches
     * @param \Closure(): void $work
     */
    private function __construct(private readonly \Closure $matches, private readonly \Closure $work)
    {
    }

    /**
     * @param \Closure(QueryExecuted): bool $matches
     * @param \Closure(): void $work
     */
    public static function on(Connection $db, \Closure $matches, \Closure $work): self
    {
        $after = new self($matches, $work);
        $db->setEventDispatcher($after);

        return $after;
    }

    public function fired(): bool
    {
        return !$this->armed;
    }

    /**
     * @param \Closure|string|array<mixed> $events
     * @param \Closure|string|array<mixed>|null $listener
     */
    public function listen($events, $listener = null): void
    {
    }

    public function hasListeners($eventName): bool
    {
        return true;
    }

    public function subscribe($subscriber): void
    {
    }

    public function until($event, $payload = []): mixed
    {
        return null;
    }

    /** @return array<mixed>|null */
    public function dispatch($event, $payload = [], $halt = false): ?array
    {
        if ($this->armed && $event instanceof QueryExecuted && ($this->matches)($event)) {
            $this->armed = false;
            ($this->work)();
        }

        return null;
    }

    /** @param array<mixed> $payload */
    public function push($event, $payload = []): void
    {
    }

    public function flush($event): void
    {
    }

    public function forget($event): void
    {
    }

    public function forgetPushed(): void
    {
    }
}
