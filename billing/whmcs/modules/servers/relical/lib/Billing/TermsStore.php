<?php

// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace WHMCS\Module\Server\Relical\Billing;

use Illuminate\Database\Connection;
use WHMCS\Module\Server\Relical\Support\Settings;
use WHMCS\Module\Server\Relical\Whmcs\CurrencyRow;
use WHMCS\Module\Server\Relical\Whmcs\Repository;

/**
 * Freezes the settings into terms (plan 4.1 mod_relical_terms, D3.2).
 *
 * sync() prices the settings as they are saved when it runs, in every WHMCS
 * currency, and writes a new terms row whenever the result differs from the
 * latest row: a change of the block price, the prices per currency, the
 * recovery fee, the block size, the floor, or a WHMCS rate that a converted
 * price uses. WHMCS offers no documented hook for an addon module's settings
 * save, so hooks.php syncs on the load of the addon modules page that WHMCS
 * shows again after a save, which freezes a save within seconds of it; the
 * cron, the invoice hooks and the administrator page sync as well (W14,
 * W16, W17), so a change made any other way takes effect at the next of
 * them. Earlier rows are never changed: a slot keeps the terms in force when
 * it began.
 *
 * The settings and the rates are read after the lock on the latest row is
 * taken, never by the caller beforehand: a caller that read them earlier
 * could otherwise write older terms over a newer row.
 *
 * Prices per currency:
 * - the default currency: archive_block_price and recovery_fee;
 * - another currency: its own line of archive_prices_other where it gives a
 *   price, else the default currency's price at WHMCS's rate, rounded up to
 *   the cent (Convert), with the rate recorded;
 * - a currency with no block price of its own and no usable rate is not
 *   priced at all (absent from the row) and reported, so a client in it is
 *   never billed at a made-up price.
 * A price that is not set stays null in every currency, never 0; an invalid
 * block size or floor leaves every block price null (Settings).
 */
final class TermsStore
{
    private const TABLE = 'mod_relical_terms';

    private readonly \Closure $clock;

    /**
     * @param (\Closure(): \DateTimeImmutable)|null $clock
     */
    public function __construct(
        private readonly Connection $db,
        private readonly Repository $whmcs,
        ?\Closure $clock = null,
    ) {
        $this->clock = $clock ?? static fn (): \DateTimeImmutable => new \DateTimeImmutable('now');
    }

    /**
     * The terms the saved settings give now: the latest row when it already
     * says the same, else a new row written now. $savedBy names who or what
     * synced (for example admin:3 or cron).
     *
     * An unchanged setting costs one read of the settings, the currencies
     * and the latest row, without a lock; only a difference takes the lock,
     * and is then decided again from what is saved once the lock is held.
     */
    public function sync(string $savedBy): TermsRow
    {
        $latest = $this->latest();
        if ($latest !== null && self::same($latest, $this->terms())) {
            return $latest;
        }

        /** @var TermsRow */
        return $this->db->transaction(function () use ($savedBy): TermsRow {
            $row = $this->db->table(self::TABLE)->orderByDesc('id')->lockForUpdate()->first();
            $latest = $row === null ? null : self::row((array) $row);
            $terms = $this->terms();
            if ($latest !== null && self::same($latest, $terms)) {
                return $latest;
            }
            ['block_bytes' => $blockBytes, 'floor_blocks' => $floor, 'prices' => $prices] = $terms;

            $effective = ($this->clock)();
            if ($latest !== null && $latest->effectiveFrom > $effective) {
                $effective = $latest->effectiveFrom;
            }
            $id = (int) $this->db->table(self::TABLE)->insertGetId([
                'effective_from' => $effective->format('Y-m-d H:i:s'),
                'block_bytes' => $blockBytes,
                'floor_blocks' => $floor,
                'prices' => self::encode($prices),
                'saved_by' => mb_substr($savedBy, 0, 64),
            ]);

            return new TermsRow($id, self::second($effective), $blockBytes, $floor, $prices, $savedBy);
        });
    }

    /**
     * What keeps a currency from being priced as the settings intend, in
     * words for the administrator; empty when every currency is priced.
     *
     * @return list<string>
     */
    public function currencyProblems(Settings $settings): array
    {
        return $this->price($settings)[1];
    }

    public function latest(): ?TermsRow
    {
        $row = $this->db->table(self::TABLE)->orderByDesc('id')->first();

        return $row === null ? null : self::row((array) $row);
    }

    /**
     * Every terms row, oldest first.
     *
     * @return list<TermsRow>
     */
    public function all(): array
    {
        $out = [];
        foreach ($this->db->table(self::TABLE)->orderBy('id')->get() as $row) {
            $out[] = self::row((array) $row);
        }

        return $out;
    }

    /**
     * The terms of the settings and the rates as saved at this moment.
     *
     * @return array{block_bytes: int, floor_blocks: int, prices: array<string, array{block_cents: int|null, recovery_cents: int|null, source: string, rate: string|null, recovery_source: string|null}>}
     */
    private function terms(): array
    {
        $settings = Settings::load($this->whmcs);

        return [
            'block_bytes' => $settings->blockBytes(),
            'floor_blocks' => $settings->floorBlocks(),
            'prices' => $this->price($settings)[0],
        ];
    }

    /**
     * @param array{block_bytes: int, floor_blocks: int, prices: array<string, array{block_cents: int|null, recovery_cents: int|null, source: string, rate: string|null, recovery_source: string|null}>} $terms
     */
    private static function same(TermsRow $row, array $terms): bool
    {
        return $row->blockBytes === $terms['block_bytes']
            && $row->floorBlocks === $terms['floor_blocks']
            && self::encode($row->entries()) === self::encode($terms['prices']);
    }

    /**
     * @return array{array<string, array{block_cents: int|null, recovery_cents: int|null, source: string, rate: string|null, recovery_source: string|null}>, list<string>}
     */
    private function price(Settings $settings): array
    {
        $currencies = $this->whmcs->currencies();
        $default = null;
        foreach ($currencies as $currency) {
            if ($currency->isDefault) {
                $default = $currency;
                break;
            }
        }
        $problems = [];
        if ($default === null) {
            $problems[] = 'WHMCS has no default currency, so no price is converted at a rate; '
                . 'only the currencies listed in "Prices in other currencies" are priced.';
        }

        $defaultBlock = $settings->storageTermsValid() ? $settings->blockPriceCents() : null;
        $defaultRecovery = $settings->recoveryFeeCents();
        $otherBlock = $settings->otherBlockPrices();
        $otherRecovery = $settings->otherRecoveryFees();

        $known = array_map(static fn (CurrencyRow $c): string => $c->code, $currencies);
        foreach (array_keys($otherBlock + $otherRecovery) as $code) {
            $code = (string) $code;
            if ($default !== null && $code === $default->code) {
                $problems[] = 'Prices in other currencies lists ' . $code . ', the default currency, whose prices are '
                    . 'the block price and the recovery fee; the line is not used.';
            } elseif (!in_array($code, $known, true)) {
                $problems[] = 'Prices in other currencies lists ' . $code . ', which is not a WHMCS currency; the line is not used.';
            }
        }

        $prices = [];
        foreach ($currencies as $currency) {
            $code = $currency->code;
            if (preg_match(Settings::CURRENCY_CODE, $code) !== 1) {
                $problems[] = 'The WHMCS currency code "' . $code . '" is not upper-case letters and digits; '
                    . 'storage is not priced in it.';
                continue;
            }
            if ($currency === $default) {
                $prices[$code] = [
                    'block_cents' => $defaultBlock,
                    'recovery_cents' => $defaultRecovery,
                    'source' => TermsRow::SOURCE_SETTING,
                    'rate' => null,
                    'recovery_source' => $defaultRecovery === null ? null : TermsRow::SOURCE_SETTING,
                ];
                continue;
            }

            $rate = $default === null ? null : self::usableRate($currency->rate);
            $rateUsed = false;

            if (array_key_exists($code, $otherBlock)) {
                $block = $settings->storageTermsValid() ? $otherBlock[$code] : null;
                $source = TermsRow::SOURCE_SETTING;
            } elseif ($rate !== null) {
                $block = self::convert($defaultBlock, $rate, $code, 'block price', $problems);
                $source = TermsRow::SOURCE_RATE;
                $rateUsed = true;
            } else {
                $problems[] = 'The currency ' . $code . ' has neither a block price in "Prices in other currencies" '
                    . 'nor a WHMCS exchange rate above zero; a client billed in ' . $code . ' cannot be given the add-on '
                    . 'until one is set.';
                continue;
            }

            if (array_key_exists($code, $otherRecovery)) {
                $recovery = $otherRecovery[$code];
                $recoverySource = $recovery === null ? null : TermsRow::SOURCE_SETTING;
            } elseif ($rate !== null) {
                $recovery = self::convert($defaultRecovery, $rate, $code, 'recovery fee', $problems);
                $recoverySource = $recovery === null ? null : TermsRow::SOURCE_RATE;
                $rateUsed = true;
            } else {
                $recovery = null;
                $recoverySource = null;
                if ($defaultRecovery !== null) {
                    $problems[] = 'The currency ' . $code . ' has no recovery fee in "Prices in other currencies" '
                        . 'and no WHMCS exchange rate above zero; no recovery fee can be raised in it until one is set.';
                }
            }

            $prices[$code] = [
                'block_cents' => $block,
                'recovery_cents' => $recovery,
                'source' => $source,
                'rate' => $rateUsed ? $rate : null,
                'recovery_source' => $recoverySource,
            ];
        }
        ksort($prices, SORT_STRING);

        return [$prices, $problems];
    }

    /**
     * The rate as WHMCS keeps it when it can convert a price, else null
     * (zero, negative, or not an exact decimal).
     */
    private static function usableRate(string $rate): ?string
    {
        try {
            Convert::cents(1, $rate);
        } catch (\InvalidArgumentException | \OverflowException) {
            return null;
        }

        return $rate;
    }

    /**
     * @param list<string> $problems
     */
    private static function convert(?int $cents, string $rate, string $code, string $what, array &$problems): ?int
    {
        if ($cents === null) {
            return null;
        }
        try {
            return Convert::cents($cents, $rate);
        } catch (\OverflowException) {
            $problems[] = 'The ' . $what . ' converted to ' . $code . ' at ' . $rate . ' is too large; it is not set in ' . $code . '.';

            return null;
        }
    }

    /**
     * @param array<string, array{block_cents: int|null, recovery_cents: int|null, source: string, rate: string|null, recovery_source: string|null}> $prices
     */
    private static function encode(array $prices): string
    {
        ksort($prices, SORT_STRING);
        $canonical = [];
        foreach ($prices as $code => $p) {
            $canonical[$code] = [
                'block_cents' => $p['block_cents'],
                'recovery_cents' => $p['recovery_cents'],
                'source' => $p['source'],
                'rate' => $p['rate'],
                'recovery_source' => $p['recovery_source'],
            ];
        }

        return json_encode((object) $canonical, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    }

    /**
     * @param array<mixed> $r
     */
    private static function row(array $r): TermsRow
    {
        $effective = \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', is_string($r['effective_from'] ?? null) ? $r['effective_from'] : '');
        if ($effective === false) {
            throw new \UnexpectedValueException('mod_relical_terms.effective_from cannot be read: ' . var_export($r['effective_from'] ?? null, true));
        }
        $blockBytes = self::positiveInt($r['block_bytes'] ?? null, 'block_bytes', 1);
        $floor = self::positiveInt($r['floor_blocks'] ?? null, 'floor_blocks', 0);
        $savedBy = $r['saved_by'] ?? null;

        return new TermsRow(
            self::positiveInt($r['id'] ?? null, 'id', 1),
            $effective,
            $blockBytes,
            $floor,
            self::storedPrices($r),
            is_string($savedBy) ? $savedBy : null,
        );
    }

    /**
     * The prices column, refused (never guessed) unless every entry has the
     * shape this class writes.
     *
     * @param array<mixed> $r
     * @return array<string, array{block_cents: int|null, recovery_cents: int|null, source: string, rate: string|null, recovery_source: string|null}>
     */
    private static function storedPrices(array $r): array
    {
        $fail = static fn (string $why): \UnexpectedValueException => new \UnexpectedValueException(
            'mod_relical_terms.prices of terms ' . var_export($r['id'] ?? null, true) . ' cannot be read: ' . $why
        );
        try {
            $decoded = json_decode(is_string($r['prices'] ?? null) ? $r['prices'] : '', true, 4, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw $fail($e->getMessage());
        }
        if (!is_array($decoded)) {
            throw $fail('not an object');
        }
        $sources = [TermsRow::SOURCE_SETTING, TermsRow::SOURCE_RATE];
        $prices = [];
        foreach ($decoded as $code => $p) {
            $code = (string) $code;
            if (preg_match(Settings::CURRENCY_CODE, $code) !== 1 || !is_array($p)
                || array_keys($p) !== ['block_cents', 'recovery_cents', 'source', 'rate', 'recovery_source']) {
                throw $fail('the entry for ' . $code . ' has not the shape of terms');
            }
            foreach (['block_cents', 'recovery_cents'] as $key) {
                if ($p[$key] !== null && (!is_int($p[$key]) || $p[$key] < 1)) {
                    throw $fail($code . ' ' . $key . ' is neither a positive whole number of cents nor null');
                }
            }
            if (!in_array($p['source'], $sources, true)
                || ($p['recovery_source'] !== null && !in_array($p['recovery_source'], $sources, true))) {
                throw $fail('the source of ' . $code . ' is unknown');
            }
            if ($p['rate'] !== null && (!is_string($p['rate']) || self::usableRate($p['rate']) === null)) {
                throw $fail('the rate of ' . $code . ' is not a decimal above zero');
            }
            if ($p['source'] === TermsRow::SOURCE_RATE && $p['rate'] === null) {
                throw $fail('the converted price of ' . $code . ' records no rate');
            }
            $prices[$code] = [
                'block_cents' => $p['block_cents'],
                'recovery_cents' => $p['recovery_cents'],
                'source' => $p['source'],
                'rate' => $p['rate'],
                'recovery_source' => $p['recovery_source'],
            ];
        }

        return $prices;
    }

    private static function positiveInt(mixed $value, string $column, int $min): int
    {
        if (is_string($value) && preg_match('/^[0-9]{1,18}$/D', $value) === 1) {
            $value = (int) $value;
        }
        if (!is_int($value) || $value < $min) {
            throw new \UnexpectedValueException('mod_relical_terms.' . $column . ' cannot be read: ' . var_export($value, true));
        }

        return $value;
    }

    /** The moment as stored: to the second. */
    private static function second(\DateTimeImmutable $moment): \DateTimeImmutable
    {
        return $moment->setTime((int) $moment->format('H'), (int) $moment->format('i'), (int) $moment->format('s'));
    }
}
