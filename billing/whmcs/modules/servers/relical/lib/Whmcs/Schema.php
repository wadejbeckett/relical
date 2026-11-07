<?php

// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace WHMCS\Module\Server\Relical\Whmcs;

use Illuminate\Database\Connection;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\ColumnDefinition;

/**
 * The module's own tables (plan 4.1), built with WHMCS's Capsule schema
 * builder so that the same definitions run on MariaDB (WHMCS) and SQLite
 * (the tests). install() is idempotent: it creates a missing table and adds
 * a missing column to an existing one, and never drops or changes anything,
 * so activation, every upgrade and a repeated run all end in the same shape
 * with every row kept. A column added after 0.1.0 must be nullable or carry
 * a default, so that it can be added to a table that already holds rows.
 *
 * Every uniqueness the billing relies on is a primary or unique key, which
 * both databases enforce the same way: the GUID lock is a table keyed by
 * the GUID (MariaDB has no partial unique index, plan D2.7).
 */
final class Schema
{
    public const TABLES = [
        'mod_relical_bindings',
        'mod_relical_guid_locks',
        'mod_relical_readings',
        'mod_relical_terms',
        'mod_relical_slots',
        'mod_relical_charges',
        'mod_relical_rebills',
        'mod_relical_intents',
        'mod_relical_differences',
        'mod_relical_recoveries',
        'mod_relical_cache',
        'mod_relical_ends',
    ];

    /** Plesk GUIDs are 36 characters; room is left for another form. */
    private const GUID = 64;

    /** A key column must stay within MariaDB's index length in utf8mb4. */
    private const KEY_TEXT = 191;

    private function __construct()
    {
    }

    /**
     * Creates what is missing and reports each change in one sentence; an
     * empty list means the tables were already complete.
     *
     * @return list<string>
     */
    public static function install(Connection $db): array
    {
        $schema = $db->getSchemaBuilder();
        $done = [];
        foreach (self::definitions() as $table => $definition) {
            if (!$schema->hasTable($table)) {
                $schema->create($table, static function (Blueprint $blueprint) use ($definition): void {
                    $blueprint->engine = 'InnoDB';
                    foreach ($definition['columns'] as $column) {
                        $column($blueprint);
                    }
                    ($definition['keys'])($blueprint);
                });
                $done[] = "created $table";
                continue;
            }
            $present = $schema->getColumnListing($table);
            $missingKey = array_diff($definition['identity'], $present);
            if ($missingKey !== []) {
                // Not this module's table (its key columns are missing):
                // grafting columns onto it would mix another system's rows
                // with the billing records.
                throw new \RuntimeException(
                    "a table named $table exists without the columns " . implode(', ', $missingKey)
                    . ' of Relical for WHMCS; rename or remove it before activating'
                );
            }
            foreach ($definition['columns'] as $name => $column) {
                if (in_array($name, $present, true)) {
                    continue;
                }
                $schema->table($table, static function (Blueprint $blueprint) use ($column): void {
                    $column($blueprint);
                });
                $done[] = "added column $name to $table";
            }
        }
        return $done;
    }

    /**
     * Each table's columns in order, each a closure that adds the column to
     * a blueprint; the table's keys; and its identity, the key columns an
     * existing table must have to be taken for this module's own.
     *
     * @return array<string, array{columns: array<string, \Closure(Blueprint): ColumnDefinition>, keys: \Closure(Blueprint): void, identity: list<string>}>
     */
    private static function definitions(): array
    {
        return [
            'mod_relical_bindings' => [
                'identity' => ['addon_id'],
                'columns' => [
                    'addon_id' => static fn (Blueprint $t) => $t->unsignedInteger('addon_id'),
                    'service_id' => static fn (Blueprint $t) => $t->unsignedInteger('service_id'),
                    'client_id' => static fn (Blueprint $t) => $t->unsignedInteger('client_id'),
                    'server_id' => static fn (Blueprint $t) => $t->unsignedInteger('server_id'),
                    'subscription_id' => static fn (Blueprint $t) => $t->unsignedBigInteger('subscription_id')->nullable(),
                    'subscription_name' => static fn (Blueprint $t) => $t->string('subscription_name', 255),
                    'domain_id' => static fn (Blueprint $t) => $t->unsignedBigInteger('domain_id')->nullable(),
                    'domain_name' => static fn (Blueprint $t) => $t->string('domain_name', 255),
                    'domain_guid' => static fn (Blueprint $t) => $t->string('domain_guid', self::GUID),
                    'archive_id' => static fn (Blueprint $t) => $t->string('archive_id', 128)->nullable(),
                    'state' => static fn (Blueprint $t) => $t->string('state', 16),
                    'chosen_by' => static fn (Blueprint $t) => $t->string('chosen_by', 64)->nullable(),
                    'chosen_at' => static fn (Blueprint $t) => $t->dateTime('chosen_at')->nullable(),
                    'bound_at' => static fn (Blueprint $t) => $t->dateTime('bound_at')->nullable(),
                    'updated_at' => static fn (Blueprint $t) => $t->dateTime('updated_at'),
                ],
                'keys' => static function (Blueprint $t): void {
                    $t->primary(['addon_id']);
                    $t->index(['domain_guid']);
                    $t->index(['service_id']);
                },
            ],
            'mod_relical_guid_locks' => [
                'identity' => ['domain_guid', 'addon_id'],
                'columns' => [
                    'domain_guid' => static fn (Blueprint $t) => $t->string('domain_guid', self::GUID),
                    'addon_id' => static fn (Blueprint $t) => $t->unsignedInteger('addon_id'),
                    'taken_at' => static fn (Blueprint $t) => $t->dateTime('taken_at'),
                ],
                'keys' => static function (Blueprint $t): void {
                    $t->primary(['domain_guid']);
                    // one addon archives one domain, so it holds one GUID
                    $t->unique(['addon_id']);
                },
            ],
            'mod_relical_readings' => [
                'identity' => ['addon_id', 'day'],
                'columns' => [
                    'addon_id' => static fn (Blueprint $t) => $t->unsignedInteger('addon_id'),
                    'day' => static fn (Blueprint $t) => $t->date('day'),
                    'billed_bytes' => static fn (Blueprint $t) => $t->unsignedBigInteger('billed_bytes'),
                    'destination_owner' => static fn (Blueprint $t) => $t->string('destination_owner', 16),
                    'measured_at' => static fn (Blueprint $t) => $t->dateTime('measured_at'),
                    'read_at' => static fn (Blueprint $t) => $t->dateTime('read_at'),
                    'source' => static fn (Blueprint $t) => $t->string('source', 16),
                ],
                'keys' => static function (Blueprint $t): void {
                    $t->primary(['addon_id', 'day']);
                },
            ],
            'mod_relical_terms' => [
                'identity' => ['id'],
                'columns' => [
                    'id' => static fn (Blueprint $t) => $t->increments('id'),
                    'effective_from' => static fn (Blueprint $t) => $t->dateTime('effective_from'),
                    'block_bytes' => static fn (Blueprint $t) => $t->unsignedBigInteger('block_bytes'),
                    'floor_blocks' => static fn (Blueprint $t) => $t->unsignedInteger('floor_blocks'),
                    'prices' => static fn (Blueprint $t) => $t->text('prices'),
                    'saved_by' => static fn (Blueprint $t) => $t->string('saved_by', 64)->nullable(),
                ],
                'keys' => static function (Blueprint $t): void {
                    $t->index(['effective_from']);
                },
            ],
            'mod_relical_slots' => [
                'identity' => ['addon_id', 'slot_start'],
                'columns' => [
                    'addon_id' => static fn (Blueprint $t) => $t->unsignedInteger('addon_id'),
                    'slot_start' => static fn (Blueprint $t) => $t->date('slot_start'),
                    'slot_end' => static fn (Blueprint $t) => $t->date('slot_end'),
                    'terms_id' => static fn (Blueprint $t) => $t->unsignedInteger('terms_id'),
                    'currency_code' => static fn (Blueprint $t) => $t->string('currency_code', 8),
                    'block_cents' => static fn (Blueprint $t) => $t->unsignedBigInteger('block_cents'),
                    'block_bytes' => static fn (Blueprint $t) => $t->unsignedBigInteger('block_bytes'),
                    'floor_blocks' => static fn (Blueprint $t) => $t->unsignedInteger('floor_blocks'),
                    'charged_blocks' => static fn (Blueprint $t) => $t->unsignedInteger('charged_blocks')->default(0),
                    'shortfall_since' => static fn (Blueprint $t) => $t->dateTime('shortfall_since')->nullable(),
                    'version' => static fn (Blueprint $t) => $t->unsignedInteger('version')->default(0),
                ],
                'keys' => static function (Blueprint $t): void {
                    $t->primary(['addon_id', 'slot_start']);
                },
            ],
            'mod_relical_charges' => [
                'identity' => ['id'],
                'columns' => [
                    'id' => static fn (Blueprint $t) => $t->increments('id'),
                    'addon_id' => static fn (Blueprint $t) => $t->unsignedInteger('addon_id'),
                    'slot_start' => static fn (Blueprint $t) => $t->date('slot_start'),
                    'delta_blocks' => static fn (Blueprint $t) => $t->unsignedInteger('delta_blocks'),
                    'amount_cents' => static fn (Blueprint $t) => $t->unsignedBigInteger('amount_cents'),
                    'kind' => static fn (Blueprint $t) => $t->string('kind', 16),
                    'state' => static fn (Blueprint $t) => $t->string('state', 16),
                    'invoice_id' => static fn (Blueprint $t) => $t->unsignedInteger('invoice_id')->nullable(),
                    'invoice_item_id' => static fn (Blueprint $t) => $t->unsignedInteger('invoice_item_id')->nullable(),
                    'billable_id' => static fn (Blueprint $t) => $t->unsignedInteger('billable_id')->nullable(),
                    'line_group' => static fn (Blueprint $t) => $t->string('line_group', 64)->nullable(),
                    'rebill_of' => static fn (Blueprint $t) => $t->unsignedInteger('rebill_of')->nullable(),
                    'void_reason' => static fn (Blueprint $t) => $t->string('void_reason', 64)->nullable(),
                    'created_at' => static fn (Blueprint $t) => $t->dateTime('created_at'),
                    'confirmed_at' => static fn (Blueprint $t) => $t->dateTime('confirmed_at')->nullable(),
                    'voided_at' => static fn (Blueprint $t) => $t->dateTime('voided_at')->nullable(),
                    // The text of the line or billable item the charge was
                    // added as, so it is found again on the invoice (W14).
                    'line_description' => static fn (Blueprint $t) => $t->text('line_description')->nullable(),
                    // The slot's charged blocks once the charge was added:
                    // the most a slot was ever charged for is the highest
                    // of these, so an excess after an un-void is seen (W14).
                    'blocks_after' => static fn (Blueprint $t) => $t->unsignedInteger('blocks_after')->nullable(),
                    // When the hook began sending the line or billable item,
                    // under the binding row lock: the resolver counts a
                    // row's age from here, and a row never sent has no line
                    // anywhere (W14).
                    'sent_at' => static fn (Blueprint $t) => $t->dateTime('sent_at')->nullable(),
                    // The highest item id on the invoice when the rows were
                    // written: only a line above it can be theirs (W14).
                    'seen_item_id' => static fn (Blueprint $t) => $t->unsignedInteger('seen_item_id')->nullable(),
                ],
                'keys' => static function (Blueprint $t): void {
                    $t->index(['addon_id', 'slot_start']);
                    $t->index(['line_group']);
                    $t->index(['invoice_item_id']);
                    $t->index(['billable_id']);
                    $t->index(['state']);
                },
            ],
            // Which void charges a charge bills again, and how many of
            // their blocks: one charge can bill again the blocks of several
            // void ones, and one void charge can be billed again in parts
            // (W14). A charge counts as billed again only while the charge
            // that bills it is live.
            'mod_relical_rebills' => [
                'identity' => ['rebill_id', 'void_id'],
                'columns' => [
                    'rebill_id' => static fn (Blueprint $t) => $t->unsignedInteger('rebill_id'),
                    'void_id' => static fn (Blueprint $t) => $t->unsignedInteger('void_id'),
                    'blocks' => static fn (Blueprint $t) => $t->unsignedInteger('blocks'),
                ],
                'keys' => static function (Blueprint $t): void {
                    $t->primary(['rebill_id', 'void_id']);
                    $t->index(['void_id']);
                },
            ],
            'mod_relical_intents' => [
                'identity' => ['addon_id'],
                'columns' => [
                    'addon_id' => static fn (Blueprint $t) => $t->unsignedInteger('addon_id'),
                    'desired' => static fn (Blueprint $t) => $t->string('desired', 16),
                    'reason' => static fn (Blueprint $t) => $t->string('reason', 16),
                    'generation' => static fn (Blueprint $t) => $t->unsignedInteger('generation')->default(0),
                    'request_id' => static fn (Blueprint $t) => $t->string('request_id', 128)->nullable(),
                    'attempts' => static fn (Blueprint $t) => $t->unsignedInteger('attempts')->default(0),
                    'next_at' => static fn (Blueprint $t) => $t->dateTime('next_at')->nullable(),
                    'last_error' => static fn (Blueprint $t) => $t->text('last_error')->nullable(),
                    'created_at' => static fn (Blueprint $t) => $t->dateTime('created_at'),
                    'confirmed_at' => static fn (Blueprint $t) => $t->dateTime('confirmed_at')->nullable(),
                    // When the administrator was last mailed that the intent
                    // is still not applied (W12b: after one hour, then daily).
                    'alerted_at' => static fn (Blueprint $t) => $t->dateTime('alerted_at')->nullable(),
                    // When the addon's end was first recorded: kept while
                    // the intent stays ended, so a repeated end does not
                    // move the final charge's end (W12b).
                    'ended_at' => static fn (Blueprint $t) => $t->dateTime('ended_at')->nullable(),
                    // When the converger's status update to Active failed
                    // after its create: it is tried again only while this
                    // is set (W12b).
                    'activation_failed_at' => static fn (Blueprint $t) => $t->dateTime('activation_failed_at')->nullable(),
                    // The overdue invoice a suspension by the overdue
                    // fallback was made for: only its payment lifts that
                    // suspension (W12b).
                    'overdue_invoice_id' => static fn (Blueprint $t) => $t->unsignedInteger('overdue_invoice_id')->nullable(),
                ],
                'keys' => static function (Blueprint $t): void {
                    $t->primary(['addon_id']);
                },
            ],
            'mod_relical_differences' => [
                'identity' => ['id'],
                'columns' => [
                    'id' => static fn (Blueprint $t) => $t->increments('id'),
                    'day' => static fn (Blueprint $t) => $t->date('day'),
                    'group' => static fn (Blueprint $t) => $t->unsignedTinyInteger('group'),
                    'kind' => static fn (Blueprint $t) => $t->string('kind', 64),
                    'addon_id' => static fn (Blueprint $t) => $t->unsignedInteger('addon_id')->nullable(),
                    'domain_guid' => static fn (Blueprint $t) => $t->string('domain_guid', self::GUID)->nullable(),
                    'detail' => static fn (Blueprint $t) => $t->text('detail'),
                    'amount_cents' => static fn (Blueprint $t) => $t->unsignedBigInteger('amount_cents')->nullable(),
                    'currency_code' => static fn (Blueprint $t) => $t->string('currency_code', 8)->nullable(),
                    'resolved_at' => static fn (Blueprint $t) => $t->dateTime('resolved_at')->nullable(),
                    // When the row went out in the daily reconciliation's
                    // mail: each difference is mailed once, and a row
                    // recorded after the day's mail goes out with the next
                    // one (W16).
                    'mailed_at' => static fn (Blueprint $t) => $t->dateTime('mailed_at')->nullable(),
                ],
                'keys' => static function (Blueprint $t): void {
                    $t->index(['day']);
                    $t->index(['addon_id']);
                },
            ],
            'mod_relical_recoveries' => [
                'identity' => ['id'],
                'columns' => [
                    'id' => static fn (Blueprint $t) => $t->increments('id'),
                    'archive_id' => static fn (Blueprint $t) => $t->string('archive_id', 128),
                    'domain_guid' => static fn (Blueprint $t) => $t->string('domain_guid', self::GUID),
                    'domain_name' => static fn (Blueprint $t) => $t->string('domain_name', 255),
                    'client_id' => static fn (Blueprint $t) => $t->unsignedInteger('client_id'),
                    'pending_addon_id' => static fn (Blueprint $t) => $t->unsignedInteger('pending_addon_id')->nullable(),
                    'billable_id' => static fn (Blueprint $t) => $t->unsignedInteger('billable_id')->nullable(),
                    'invoice_id' => static fn (Blueprint $t) => $t->unsignedInteger('invoice_id')->nullable(),
                    'amount_cents' => static fn (Blueprint $t) => $t->unsignedBigInteger('amount_cents'),
                    'currency_code' => static fn (Blueprint $t) => $t->string('currency_code', 8),
                    'raised_by' => static fn (Blueprint $t) => $t->string('raised_by', 64),
                    'raised_at' => static fn (Blueprint $t) => $t->dateTime('raised_at'),
                    'paid_at' => static fn (Blueprint $t) => $t->dateTime('paid_at')->nullable(),
                    'used_at' => static fn (Blueprint $t) => $t->dateTime('used_at')->nullable(),
                    // The archive id while the recovery is neither used nor
                    // void, null after: its unique key lets one recovery at
                    // a time stop another being raised for the archive, so
                    // two administrators pressing "Raise recovery fee"
                    // together raise one fee (W18).
                    'open_key' => static fn (Blueprint $t) => $t->string('open_key', 128)->nullable(),
                    'voided_at' => static fn (Blueprint $t) => $t->dateTime('voided_at')->nullable(),
                    'void_reason' => static fn (Blueprint $t) => $t->string('void_reason', 255)->nullable(),
                    // The server record whose Plesk held the archive, and
                    // the purge date it gave, when the fee was raised.
                    'server_id' => static fn (Blueprint $t) => $t->unsignedInteger('server_id')->nullable(),
                    'purge_due' => static fn (Blueprint $t) => $t->dateTime('purge_due')->nullable(),
                    // A paid fee the administrator credited to the client.
                    'credited_at' => static fn (Blueprint $t) => $t->dateTime('credited_at')->nullable(),
                    'credited_by' => static fn (Blueprint $t) => $t->string('credited_by', 64)->nullable(),
                ],
                'keys' => static function (Blueprint $t): void {
                    $t->index(['archive_id']);
                    $t->index(['domain_guid']);
                    $t->unique(['open_key']);
                    $t->index(['billable_id']);
                },
            ],
            'mod_relical_cache' => [
                'identity' => ['server_id', 'cache_key'],
                'columns' => [
                    'server_id' => static fn (Blueprint $t) => $t->unsignedInteger('server_id'),
                    'cache_key' => static fn (Blueprint $t) => $t->string('cache_key', self::KEY_TEXT),
                    'body' => static fn (Blueprint $t) => $t->mediumText('body'),
                    'expires_at' => static fn (Blueprint $t) => $t->dateTime('expires_at'),
                ],
                'keys' => static function (Blueprint $t): void {
                    $t->primary(['server_id', 'cache_key']);
                },
            ],
            // The local day each addon ended, as its final charge first
            // settled it (W15): a later settle (an addon hook, the daily
            // run) of an addon WHMCS gave no termination date never moves
            // the end, so no month after it is ever charged. end_day is
            // null once the addon is live again, from live_since, the day
            // it was seen live (an older termination date no longer
            // counts); settled_at is when the last complete settle of the
            // end began.
            'mod_relical_ends' => [
                'identity' => ['addon_id'],
                'columns' => [
                    'addon_id' => static fn (Blueprint $t) => $t->unsignedInteger('addon_id'),
                    'end_day' => static fn (Blueprint $t) => $t->date('end_day')->nullable(),
                    'recorded_at' => static fn (Blueprint $t) => $t->dateTime('recorded_at'),
                    'live_since' => static fn (Blueprint $t) => $t->date('live_since')->nullable(),
                    'settled_at' => static fn (Blueprint $t) => $t->dateTime('settled_at')->nullable(),
                ],
                'keys' => static function (Blueprint $t): void {
                    $t->primary(['addon_id']);
                },
            ],
        ];
    }
}
