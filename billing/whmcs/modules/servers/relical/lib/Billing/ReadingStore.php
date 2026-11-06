<?php

// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace WHMCS\Module\Server\Relical\Billing;

use Illuminate\Database\Connection;

/**
 * The readings of mod_relical_readings (plan 4.1, D3.1): one row per addon
 * and local day, keyed (addon_id, day). Times are stored as 'Y-m-d H:i:s'
 * in the WHMCS installation's time zone, like every other time of the
 * module's tables.
 *
 * - keep() writes a reading on its own day, and only when it outranks the
 *   row already there (Reading::outranks: the day's highest measured
 *   figure wins), so a second, lower reading of the same day changes
 *   nothing.
 * - A carried row repeats the figure in force on its day: the last row of
 *   an earlier day that is not itself carried. When keep() places a figure
 *   on a day before some carried rows (a figure Plesk measured during an
 *   outage, learned later), the carried rows after that day, up to the next
 *   row that is not carried, are brought to carry it; an assumption on the
 *   same owner's storage after it is replaced the same way (the assumption
 *   stands only before the first measured figure). An assumption whose
 *   day follows such a figure is refused. No row of a day
 *   before the one a figure was measured on is ever changed: a later figure
 *   is not backfilled over a gap.
 * - carryTo() writes a carried row on a day that has none, when an earlier
 *   figure exists; before the first reading nothing is written.
 *
 * Callers that run beside the charge planner write inside a transaction
 * that holds the addon's binding row lock (plan D3.2), as UsageReader does.
 */
final class ReadingStore
{
    private const TABLE = 'mod_relical_readings';

    private const TIME = 'Y-m-d H:i:s';

    public function __construct(
        private readonly Connection $db,
        private readonly \DateTimeZone $zone,
    ) {
    }

    /** Every reading of the addon, one per day. */
    public function series(int $addonId): ReadingSeries
    {
        $readings = [];
        foreach ($this->db->table(self::TABLE)->where('addon_id', $addonId)->orderBy('day')->get() as $row) {
            $readings[] = $this->reading((array) $row);
        }

        return ReadingSeries::of($readings);
    }

    public function onDay(int $addonId, string $day): ?Reading
    {
        $row = $this->db->table(self::TABLE)
            ->where('addon_id', $addonId)
            ->where('day', Day::check($day))
            ->first();

        return $row === null ? null : $this->reading((array) $row);
    }

    /**
     * Keeps $reading as the addon's row of its day when the day has none or
     * it outranks the row there; then brings the carried rows that follow
     * to carry the day's figure. True when the row was written.
     */
    public function keep(int $addonId, Reading $reading): bool
    {
        if ($reading->source() === Reading::SOURCE_ASSUMED && $this->measuredBefore($addonId, $reading)) {
            return false;
        }
        $current = $this->onDay($addonId, $reading->day());
        if ($current !== null && !$reading->outranks($current)) {
            return false;
        }
        $this->write($addonId, $reading, $current !== null);
        if ($reading->source() !== Reading::SOURCE_CARRIED) {
            $this->carryForward($addonId, $reading);
        }

        return true;
    }

    /**
     * Writes a carried row on $day when the day has no row and an earlier
     * day has one; returns it, or null when nothing was written.
     */
    public function carryTo(int $addonId, string $day, \DateTimeImmutable $readAt): ?Reading
    {
        if ($this->onDay($addonId, $day) !== null) {
            return null;
        }
        $row = $this->db->table(self::TABLE)
            ->where('addon_id', $addonId)
            ->where('day', '<', Day::check($day))
            ->where('source', '<>', Reading::SOURCE_CARRIED)
            ->orderByDesc('day')
            ->first();
        if ($row === null) {
            return null;
        }
        $carried = Reading::carried($this->reading((array) $row), $day, $readAt);
        $this->write($addonId, $carried, false);

        return $carried;
    }

    /**
     * The carried rows after $figure's day, up to the next row that is not
     * carried, now repeat $figure. A measured figure also replaces an
     * assumption of a later day on the same owner's storage: the assumption
     * stands only before the first measured figure, and one Plesk measured
     * before the addon's first day is that figure. An assumption of another
     * owner (the client's own destination named at archive-enable) is a
     * newer fact and is kept.
     */
    private function carryForward(int $addonId, Reading $figure): void
    {
        $later = $this->db->table(self::TABLE)
            ->where('addon_id', $addonId)
            ->where('day', '>', $figure->day())
            ->orderBy('day')
            ->get();
        foreach ($later as $row) {
            $old = $this->reading((array) $row);
            $superseded = $old->source() === Reading::SOURCE_ASSUMED
                && $figure->source() === Reading::SOURCE_READ
                && $old->owner() === $figure->owner();
            if ($old->source() !== Reading::SOURCE_CARRIED && !$superseded) {
                return;
            }
            $this->write($addonId, Reading::carried($figure, $old->day(), $old->readAt()), true);
        }
    }

    /**
     * Whether the figure in force before $assumption's day is one Plesk
     * measured on the same owner's storage: the assumption stands only
     * before the first measured figure, so it is then refused, whichever of
     * the two arrived first (carryForward() covers the other order).
     */
    private function measuredBefore(int $addonId, Reading $assumption): bool
    {
        $row = $this->db->table(self::TABLE)
            ->where('addon_id', $addonId)
            ->where('day', '<', $assumption->day())
            ->where('source', '<>', Reading::SOURCE_CARRIED)
            ->orderByDesc('day')
            ->first();
        if ($row === null) {
            return false;
        }
        $last = $this->reading((array) $row);

        return $last->source() === Reading::SOURCE_READ && $last->owner() === $assumption->owner();
    }

    private function write(int $addonId, Reading $reading, bool $exists): void
    {
        $values = [
            'billed_bytes' => $reading->billedBytes(),
            'destination_owner' => $reading->owner(),
            'measured_at' => $reading->measuredAt()->setTimezone($this->zone)->format(self::TIME),
            'read_at' => $reading->readAt()->setTimezone($this->zone)->format(self::TIME),
            'source' => $reading->source(),
        ];
        if ($exists) {
            $this->db->table(self::TABLE)
                ->where('addon_id', $addonId)
                ->where('day', $reading->day())
                ->update($values);

            return;
        }
        $this->db->table(self::TABLE)->insert(['addon_id' => $addonId, 'day' => $reading->day()] + $values);
    }

    /** @param array<string, mixed> $row */
    private function reading(array $row): Reading
    {
        return Reading::stored(
            substr(self::text($row['day'] ?? null), 0, 10),
            self::whole($row['billed_bytes'] ?? null),
            self::text($row['destination_owner'] ?? null),
            $this->time($row['measured_at'] ?? null),
            $this->time($row['read_at'] ?? null),
            self::text($row['source'] ?? null),
            $this->zone,
        );
    }

    private function time(mixed $value): \DateTimeImmutable
    {
        $text = self::text($value);
        $time = \DateTimeImmutable::createFromFormat('!' . self::TIME, $text, $this->zone);
        if ($time === false || $time->format(self::TIME) !== $text) {
            throw new \UnexpectedValueException('A reading time is not ' . self::TIME . ': "' . $text . '"');
        }

        return $time;
    }

    private static function text(mixed $value): string
    {
        if (!is_string($value)) {
            throw new \UnexpectedValueException('A reading column is not text');
        }

        return $value;
    }

    private static function whole(mixed $value): int
    {
        if (is_int($value)) {
            return $value;
        }
        if (is_string($value) && preg_match('/^[0-9]{1,19}$/D', $value) === 1) {
            return (int) $value;
        }
        throw new \UnexpectedValueException('A billed size is not a whole number of bytes');
    }
}
