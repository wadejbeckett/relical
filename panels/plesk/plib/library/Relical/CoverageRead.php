<?php

declare(strict_types=1);

namespace Noiz\Relical;

use RuntimeException;
use Throwable;

/**
 * The live count behind Add a job (task S4-E4a; SCREENS-4 3b, 3c): one
 * read of every subscription with what a count needs, and coverage.php's
 * answers worked out from it with JobCoverage, the rule the inventory
 * uses (rule 1: a job's subscriptions are worked out by the extension,
 * never by the page).
 *
 * The read: the webspaces Plesk lists (pm_Domain::getAllDomains(true):
 * only getId() and getName(), no request), then PleskSource's
 * readSubscriptions() with every fact (the switch and the lock, the main
 * plan, the owner and the reseller): the batched webspace get, the plan
 * reads and the owners' reads, as the inventory reads them, and no site,
 * mail or database read. Plesk is read live, never the last inventory's
 * lists, because a choice not saved yet has no list. Nothing is written,
 * locked or run.
 */
final class CoverageRead
{
    /** The rows of a list at most ("Show them"); `total` counts every one. */
    public const LIST_ROWS = 100;
    /** The owner words of the administrator's subscription. */
    public const ADMINISTRATOR = 'Administrator';
    /** The plan words of a subscription on no service plan. */
    public const CUSTOM = '(Custom)';

    /** @var callable(): iterable<object> */
    private $domains;

    /**
     * @param callable(): iterable<object> $domains the webspaces (pm_Domain::getAllDomains(true); replaceable in tests)
     */
    public function __construct(private PleskSource $source, callable $domains)
    {
        $this->domains = $domains;
    }

    public static function fromPlesk(): self
    {
        return new self(new PleskSource(), static fn (): iterable => \pm_Domain::getAllDomains(true));
    }

    /**
     * Every subscription Plesk reports, by Plesk's order, each
     * {id, guid, name, owner, plan, locked, facts}: `owner` and `plan`
     * the words of SCREENS-4 3b (null when Plesk did not report what
     * they need), `locked` whether its permissions were customised (null
     * when not reported), `facts` the webspace array JobCoverage reads.
     * A webspace Plesk cannot report is left out and named in `skipped`
     * ({name, reason}); one Plesk no longer lists (1013) is gone and named
     * nowhere.
     *
     * @return array{subscriptions: list<array<string, mixed>>, skipped: list<array{name: string, reason: string}>}
     * @throws RuntimeException when Plesk reports no subscription it lists
     */
    public function read(): array
    {
        $names = [];
        $skipped = [];
        foreach (($this->domains)() as $domain) {
            $id = null;
            $reading = 'its id';
            try {
                $id = (int) $domain->getId();
                $reading = 'its name';
                $name = (string) $domain->getName();
            } catch (Throwable $e) {
                $skipped[] = Inventory::skip($id === null ? 'a webspace' : sprintf('the webspace with Plesk id %d', $id), sprintf('Plesk could not report %s (%s)', $reading, trim($e->getMessage())));
                continue;
            }
            if ($id <= 0) {
                $skipped[] = Inventory::skip($name, 'Plesk could not report its id');
                continue;
            }
            $names[$id] = $name;
        }

        $read = $this->source->readSubscriptions(array_keys($names), [PleskSource::FACT_SWITCH, PleskSource::FACT_PLANS, PleskSource::FACT_OWNERS]);
        $subscriptions = [];
        foreach ($names as $id => $name) {
            if (isset($read['info'][$id])) {
                $subscriptions[] = self::subscription($id, $name, $read['info'][$id], $read['facts'][$id]);
                continue;
            }
            [$code, $why] = $read['errors'][$id] ?? ['', $read['failed'][$id] ?? 'it is missing from the answer'];
            if ($code === '1013') {
                continue;
            }
            $skipped[] = Inventory::skip($name, sprintf('Plesk could not report it (%s)', $why));
        }
        if ($subscriptions === [] && $skipped !== []) {
            throw new RuntimeException(sprintf('Plesk could not report any subscription (%d tried); the first: %s %s', count($skipped), $skipped[0]['name'], $skipped[0]['reason']));
        }

        return ['subscriptions' => $subscriptions, 'skipped' => $skipped];
    }

    /**
     * coverage.php's answer to its arguments (Command::coverageArgs()),
     * with Plesk read once:
     *
     *  - count: {counts: {server, switched_on, plans, clients,
     *    subscriptions}, switched_on_all, except, unknown: {plans,
     *    clients, subscriptions, except}, skipped}. Each count is what
     *    that choice takes now after Except (never for subscriptions);
     *    plans, clients and subscriptions are null when their flags are
     *    empty. `switched_on_all` is how many subscriptions have Relical
     *    switched on before Except, from the same read (SCREENS-4 X3: the
     *    page draws the amber "0 subscriptions" only when it is 0).
     *    `except` is how many subscriptions the Except GUIDs take out of
     *    <kind>.
     *    `unknown` lists, per flag, the GUIDs Plesk no longer has.
     *  - list: {kind, rows: [{id, name, owner, plan, locked}], total}, by
     *    name, at most LIST_ROWS rows, what <kind> takes after Except.
     *  - choices: {picker, items: [{guid, words}], total}, by words; a
     *    service plan or a customer or reseller as PleskSource::choices()
     *    words it (never an add-on plan), a subscription by its name;
     *    `except <kind>` the subscriptions <kind> takes before Except.
     *
     * A subscription a fact of the choice was not reported for is neither
     * counted nor listed (JobCoverage: unknown).
     *
     * @param array{op: string, kind: string, picker: string, plans: list<string>, clients: list<string>, subscriptions: list<string>, except: list<string>} $args
     * @return array<string, mixed>
     * @throws RuntimeException when Plesk cannot be read
     */
    public static function answer(array $args, self $reader): array
    {
        if ($args['op'] === 'choices' && in_array($args['picker'], ['plans', 'clients'], true)) {
            $items = $reader->source->choices()[$args['picker']];

            return self::items($args['picker'], array_map(static fn (array $i): array => ['guid' => $i['guid'], 'words' => $i['words']], $items));
        }

        $read = $reader->read();
        $subscriptions = $read['subscriptions'];
        usort($subscriptions, static fn (array $a, array $b): int => [strtolower($a['name']), $a['guid']] <=> [strtolower($b['name']), $b['guid']]);

        if ($args['op'] === 'choices') {
            $kept = $args['picker'] === 'except'
                ? self::taken($subscriptions, self::entry($args['kind'], $args, []))
                : $subscriptions;
            $items = [];
            foreach ($kept as $s) {
                if (CoreRules::validGuid($s['guid'])) {
                    $items[] = ['guid' => $s['guid'], 'words' => $s['name']];
                }
            }

            return self::items($args['picker'], $items);
        }

        if ($args['op'] === 'list') {
            $taken = self::taken($subscriptions, self::entry($args['kind'], $args, $args['except']));
            $rows = array_map(
                static fn (array $s): array => ['id' => $s['id'], 'name' => $s['name'], 'owner' => $s['owner'], 'plan' => $s['plan'], 'locked' => $s['locked']],
                array_slice($taken, 0, self::LIST_ROWS)
            );

            return ['kind' => $args['kind'], 'rows' => $rows, 'total' => count($taken)];
        }

        $counts = [];
        foreach (Command::COVERAGE_KINDS as $kind) {
            $counts[$kind] = in_array($kind, ['server', 'switched_on'], true) || $args[$kind] !== []
                ? count(self::taken($subscriptions, self::entry($kind, $args, $args['except'])))
                : null;
        }
        $switchedOnAll = count(self::taken($subscriptions, self::entry('switched_on', $args, [])));
        $except = $args['kind'] === 'subscriptions' ? 0 : count(self::taken($subscriptions, self::entry($args['kind'], $args, [])))
            - count(self::taken($subscriptions, self::entry($args['kind'], $args, $args['except'])));

        $choices = $args['plans'] !== [] || $args['clients'] !== [] ? $reader->source->choices() : ['plans' => [], 'clients' => []];
        $guids = array_column($subscriptions, 'guid');
        // A GUID no subscription read has may be one Plesk could not
        // report now: it is named unknown only when every webspace was read.
        $sure = $read['skipped'] === [];
        $unknown = [
            'plans' => array_values(array_diff($args['plans'], array_column($choices['plans'], 'guid'))),
            'clients' => array_values(array_diff($args['clients'], array_column($choices['clients'], 'guid'))),
            'subscriptions' => $sure ? array_values(array_diff($args['subscriptions'], $guids)) : [],
            'except' => $sure ? array_values(array_diff($args['except'], $guids)) : [],
        ];

        return ['counts' => $counts, 'switched_on_all' => $switchedOnAll, 'except' => $except, 'unknown' => $unknown, 'skipped' => $read['skipped']];
    }

    /**
     * @param list<array{guid: string, words: string}> $items
     * @return array{picker: string, items: list<array{guid: string, words: string}>, total: int}
     */
    private static function items(string $picker, array $items): array
    {
        return ['picker' => $picker, 'items' => $items, 'total' => count($items)];
    }

    /**
     * A job's configuration entry for one choice, as JobCoverage reads
     * it: the kind's own GUIDs, and Except (none for subscriptions).
     *
     * @param array<string, mixed> $args
     * @param list<string>         $except
     * @return array{covers: array{kind: string, items: list<string>}, except: list<string>}
     */
    private static function entry(string $kind, array $args, array $except): array
    {
        $items = in_array($kind, ['plans', 'clients', 'subscriptions'], true) ? $args[$kind] : [];

        return ['covers' => ['kind' => $kind, 'items' => $items], 'except' => $kind === 'subscriptions' ? [] : $except];
    }

    /**
     * The subscriptions the entry takes now (JobCoverage true), in order.
     *
     * @param list<array<string, mixed>> $subscriptions
     * @param array<string, mixed>       $entry
     * @return list<array<string, mixed>>
     */
    private static function taken(array $subscriptions, array $entry): array
    {
        return array_values(array_filter($subscriptions, static fn (array $s): bool => JobCoverage::takes($entry, $s['facts']) === true));
    }

    /**
     * One subscription of the read, from PleskSource::readSubscriptions().
     *
     * @param array<string, mixed> $info
     * @param array<string, mixed> $fact
     * @return array<string, mixed>
     */
    private static function subscription(int $id, string $name, array $info, array $fact): array
    {
        $facts = ['guid' => strtolower(trim((string) $info['guid']))]
            + $fact[PleskSource::FACT_SWITCH] + $fact[PleskSource::FACT_PLANS] + $fact[PleskSource::FACT_OWNERS];

        return [
            'id' => $id,
            'guid' => $facts['guid'],
            'name' => $name !== '' ? $name : (string) $info['name'],
            'owner' => self::ownerWords($fact['owner'], $facts),
            'plan' => self::planWords($facts),
            'locked' => is_bool($facts['locked'] ?? null) ? $facts['locked'] : null,
            'facts' => $facts,
        ];
    }

    /**
     * "cust1"; "Webco (reseller)"; "cust2 (customer of reseller Webco)";
     * "Administrator". Null when the owner is unknown, or a customer's
     * reseller is (the customer may be a reseller's).
     *
     * @param ?array{id: string, login: string, type: string} $owner
     * @param array<string, mixed> $facts
     */
    private static function ownerWords(?array $owner, array $facts): ?string
    {
        if ($owner === null) {
            return null;
        }
        if ($owner['type'] === 'admin') {
            return self::ADMINISTRATOR;
        }
        if ($owner['type'] === 'reseller') {
            return sprintf('%s (reseller)', $owner['login']);
        }
        $reseller = $facts['reseller'] ?? null;
        if (is_array($reseller)) {
            return sprintf('%s (customer of reseller %s)', $owner['login'], $reseller['login']);
        }

        return ($facts['owner_facts_error'] ?? null) === '' ? $owner['login'] : null;
    }

    /**
     * "Default Domain"; "Basic (reseller Webco)"; "(Custom)" when the
     * subscription follows no service plan. Null when its plan is unknown.
     *
     * @param array<string, mixed> $facts
     */
    private static function planWords(array $facts): ?string
    {
        $plan = $facts['main_plan'] ?? null;
        if (is_array($plan)) {
            return is_array($plan['reseller']) ? sprintf('%s (reseller %s)', $plan['name'], $plan['reseller']['login']) : $plan['name'];
        }

        return array_key_exists('main_plan', $facts) && ($facts['main_plan_error'] ?? null) === '' ? self::CUSTOM : null;
    }
}
