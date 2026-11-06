<?php

declare(strict_types=1);

namespace Noiz\Relical\Tests;

use PHPUnit\Framework\TestCase;

/**
 * The 0.3.0 contract between the core and the extension
 * (docs/contract/0.3.0.md) and its fixtures (tests/fixtures/contract/).
 *
 * The document marks every example it pins with a line
 * `<!-- fixture: FILE [path=A.B.0] [subset] -->` right before the code
 * block. Without `subset` the block equals the fixture (or the part of it
 * at `path`); with `subset` every key and value of the block appears in the
 * fixture, which is the complete document the block is a fragment of.
 * The core decodes the same files into its structs
 * (core/internal/contract, build tag `contract`).
 */
final class ContractFixturesTest extends TestCase
{
    private const API_FIELDS = [
        'subscription_id' => '/^[1-9][0-9]{0,9}$/D',
        'subscription_name' => '/^[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?(\.[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?)+$/D',
        'domain_id' => '/^[1-9][0-9]{0,9}$/D',
        'domain_name' => '/^[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?(\.[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?)+$/D',
        'request_id' => '/^[A-Za-z0-9][A-Za-z0-9._:-]{0,127}$/D',
    ];

    /** Values the 4.3 validators and the 4.2 rules pin, by the key that holds them in any fixture. */
    private const ID_RULES = [
        'guid' => '/^[0-9a-f][0-9a-f-]{7,63}$/D',
        'archive_id' => '/^a[0-9a-f]{16}$/D',
        'rid' => '/^r[0-9]{8}T[0-9]{6}Z-[0-9a-f]{6}$/D',
        'run' => '/^r[0-9]{8}T[0-9]{6}Z-[0-9a-f]{6}$/D',
        'plan' => '/^p[0-9a-f]{16}$/D',
        'login' => '/^[A-Za-z0-9][A-Za-z0-9._@+-]{0,99}$/D',
    ];

    private static function dir(): string
    {
        return __DIR__ . '/fixtures/contract';
    }

    private static function document(): string
    {
        $path = dirname(__DIR__, 3) . '/docs/contract/0.3.0.md';
        self::assertFileExists($path);

        return (string) file_get_contents($path);
    }

    /** @return list<string> fixture paths relative to the contract directory */
    private static function fixtureFiles(): array
    {
        $files = [];
        foreach (['', 'cli/', 'api/'] as $sub) {
            foreach (glob(self::dir() . '/' . $sub . '*.{json,txt}', GLOB_BRACE) ?: [] as $file) {
                $files[] = $sub . basename($file);
            }
        }
        sort($files);

        return $files;
    }

    /** @return mixed the fixture decoded with objects kept as objects */
    private static function load(string $name)
    {
        return json_decode((string) file_get_contents(self::dir() . '/' . $name), false, 512, JSON_THROW_ON_ERROR);
    }

    /** @return array<string, mixed> the fixture decoded as arrays */
    private static function loadArray(string $name): array
    {
        $v = json_decode((string) file_get_contents(self::dir() . '/' . $name), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($v, $name);

        return $v;
    }

    /**
     * The marked blocks of the document.
     *
     * @return list<array{file: string, path: string, subset: bool, lang: string, body: string}>
     */
    private static function blocks(): array
    {
        preg_match_all(
            '/^<!-- fixture: (\S+)(?: path=(\S+))?( subset)? -->\n```(json|text)\n(.*?)\n```$/ms',
            self::document(),
            $m,
            PREG_SET_ORDER
        );
        $out = [];
        foreach ($m as $b) {
            $out[] = ['file' => $b[1], 'path' => $b[2], 'subset' => $b[3] !== '', 'lang' => $b[4], 'body' => $b[5]];
        }

        return $out;
    }

    /** The text of the document between two headings (the first one included). */
    private static function section(string $from, string $to): string
    {
        $doc = self::document();
        $start = strpos($doc, "\n" . $from . "\n");
        self::assertNotFalse($start, $from);
        $end = strpos($doc, "\n" . $to . "\n", $start);
        self::assertNotFalse($end, $to);

        return substr($doc, $start, $end - $start);
    }

    /**
     * @param mixed $value
     * @return mixed
     */
    private static function pick($value, string $path)
    {
        if ($path === '') {
            return $value;
        }
        foreach (explode('.', $path) as $part) {
            if (is_array($value) && ctype_digit($part) && array_key_exists((int) $part, $value)) {
                $value = $value[(int) $part];
            } elseif (is_object($value) && property_exists($value, $part)) {
                $value = $value->{$part};
            } else {
                self::fail(sprintf('path %s: no %s', $path, $part));
            }
        }

        return $value;
    }

    /**
     * Objects with their keys sorted, so two documents compare by content.
     *
     * @param mixed $v
     * @return mixed
     */
    private static function canonical($v)
    {
        if (is_array($v)) {
            return array_map([self::class, 'canonical'], $v);
        }
        if (is_object($v)) {
            $a = get_object_vars($v);
            ksort($a, SORT_STRING);
            $o = new \stdClass();
            foreach ($a as $k => $x) {
                $o->{$k} = self::canonical($x);
            }

            return $o;
        }

        return $v;
    }

    /** @param mixed $v */
    private static function encode($v): string
    {
        return json_encode(self::canonical($v), JSON_PRESERVE_ZERO_FRACTION | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    /**
     * Every key and value of $part is in $whole: objects by key, lists of
     * the same length element by element, scalars of the same type.
     *
     * @param mixed $part
     * @param mixed $whole
     */
    private static function assertSubset($part, $whole, string $where): void
    {
        if (is_object($part)) {
            self::assertIsObject($whole, $where);
            foreach (get_object_vars($part) as $k => $v) {
                self::assertTrue(property_exists($whole, (string) $k), sprintf('%s: the fixture has no key %s', $where, $k));
                self::assertSubset($v, $whole->{$k}, $where . '.' . $k);
            }

            return;
        }
        if (is_array($part)) {
            self::assertIsArray($whole, $where);
            self::assertCount(count($part), $whole, $where);
            foreach ($part as $i => $v) {
                self::assertSubset($v, $whole[$i], $where . '.' . $i);
            }

            return;
        }
        self::assertSame($part, $whole, $where);
    }

    /**
     * Every value of the keys in ID_RULES, anywhere in $v.
     *
     * @param mixed $v
     * @return list<array{0: string, 1: string, 2: string}> key, value, where
     */
    private static function idValues($v, string $where): array
    {
        $out = [];
        if (is_object($v)) {
            foreach (get_object_vars($v) as $k => $x) {
                if (isset(self::ID_RULES[$k]) && is_string($x)) {
                    $out[] = [(string) $k, $x, $where . '.' . $k];
                }
                $out = array_merge($out, self::idValues($x, $where . '.' . $k));
            }
        } elseif (is_array($v)) {
            foreach ($v as $i => $x) {
                $out = array_merge($out, self::idValues($x, $where . '.' . $i));
            }
        }

        return $out;
    }

    public function testEveryFixtureIsValidJson(): void
    {
        $files = self::fixtureFiles();
        self::assertNotEmpty($files);
        foreach ($files as $file) {
            if (str_ends_with($file, '.txt')) {
                continue;
            }
            $v = self::load($file);
            self::assertTrue(is_object($v) || is_array($v), $file . ' is an object or a list');
        }
    }

    public function testTheDocumentShowsEveryFixture(): void
    {
        $shown = array_unique(array_column(self::blocks(), 'file'));
        sort($shown);

        self::assertSame(self::fixtureFiles(), $shown);
    }

    public function testTheDocumentAndTheFixturesAgree(): void
    {
        $blocks = self::blocks();
        self::assertNotEmpty($blocks);
        foreach ($blocks as $b) {
            $where = $b['file'] . ($b['path'] !== '' ? ' at ' . $b['path'] : '');
            self::assertFileExists(self::dir() . '/' . $b['file'], $where);
            if ($b['lang'] === 'text') {
                self::assertSame('', $b['path'], $where);
                self::assertSame($b['body'] . "\n", (string) file_get_contents(self::dir() . '/' . $b['file']), $where);
                continue;
            }
            $shown = json_decode($b['body'], false, 512, JSON_THROW_ON_ERROR);
            $fixture = self::pick(self::load($b['file']), $b['path']);
            if ($b['subset']) {
                self::assertSubset($shown, $fixture, $where);
            } else {
                self::assertSame(self::encode($fixture), self::encode($shown), $where);
            }
        }
    }

    public function testEveryInventoryFieldOfTheTableIsInTheFixture(): void
    {
        $table = self::section('### 4.2 Inventory (`"version": 2`, additive, strictly decoded)', '### 4.3 Command line (one `flag.FlagSet` per invocation, as today; one type per flag name)');
        preg_match_all('/^\| `([a-z_.\[\]]+)` \|/m', $table, $m);
        self::assertGreaterThanOrEqual(12, count($m[1]));
        $inv = self::load('inventory.json');
        foreach ($m[1] as $field) {
            $found = false;
            foreach (array_merge([$inv], $inv->subscriptions) as $node) {
                $v = $node;
                foreach (explode('.', $field) as $part) {
                    $list = str_ends_with($part, '[]');
                    $key = $list ? substr($part, 0, -2) : $part;
                    if (!is_object($v) || !property_exists($v, $key)) {
                        continue 2;
                    }
                    $v = $v->{$key};
                    if ($list) {
                        if (!is_array($v) || $v === []) {
                            continue 2;
                        }
                        $v = $v[0];
                    }
                }
                $found = true;
                break;
            }
            self::assertTrue($found, 'inventory.json has no ' . $field);
        }
        // skipped[] gains id and guids; 0.2.1 has invalid.
        $skip = array_values(array_filter($inv->skipped, static fn ($s): bool => isset($s->id, $s->guids, $s->invalid)));
        self::assertNotEmpty($skip, 'a skipped entry with id, guids and invalid');
        self::assertTrue($skip[0]->invalid);
        self::assertNotEmpty($inv->domains_off);
        foreach ($inv->domains_off as $off) {
            self::assertSame(['guid', 'off_by'], array_keys(get_object_vars($off)));
        }
    }

    public function testTheInventoryHasTheCasesTheContractNames(): void
    {
        $inv = self::loadArray('inventory.json');
        $archiveOnly = array_filter($inv['subscriptions'], static fn (array $s): bool => $s['features'] === [] && isset($s['archive']));
        self::assertNotEmpty($archiveOnly, 'an archive-only subscription');
        $noWebspace = array_filter($inv['subscriptions'], static fn (array $s): bool => $s['features'] === ['mail', 'db'] && $s['home'] === '' && $s['sys_user'] === '');
        self::assertNotEmpty($noWebspace, 'a mail and db subscription without a webspace (0.2.1)');
        $states = [];
        foreach ($inv['subscriptions'] as $s) {
            if (!isset($s['archive'])) {
                continue;
            }
            self::assertContains($s['panel_status'], ['active', 'suspended']);
            foreach ($s['archive']['domains'] as $d) {
                self::assertContains($d['name'], $s['mail_domains'], 'an archived domain is one of the mail domains');
                self::assertSame($d['state'] === 'frozen', $d['frozen_by'] !== []);
                $states[$d['state']] = true;
            }
        }
        self::assertEqualsCanonicalizing(['active', 'frozen'], array_keys($states));
    }

    public function testEveryReportArchiveCarriesTheKeysOfTheContract(): void
    {
        $text = self::section('### 4.4 Results, state and report', '### 4.5 The usage document (`relical usage`, written by `relical usage --write` to `/var/lib/relical/usage.json`)');
        self::assertSame(1, preg_match('/`archives` \(`\[\{([a-z0-9_, ]+)\}\]`\)/', $text, $m));
        $keys = array_map('trim', explode(',', $m[1]));
        sort($keys);
        $report = self::loadArray('report.json');
        self::assertNotEmpty($report['archives']);
        foreach ($report['archives'] as $a) {
            $have = array_keys($a);
            sort($have);
            self::assertSame($keys, $have);
        }
        self::assertNotEmpty($report['critical']);
        self::assertContainsOnly('string', $report['critical']);
        foreach (['generated', 'subscriptions', 'ok', 'failed', 'skipped_rows', 'stored_bytes', 'rows', 'renamed', 'skipped', 'warnings'] as $key) {
            self::assertArrayHasKey($key, $report, 'the 0.2.x report keys stay');
        }
        $units = array_column($report['rows'], 'unit');
        self::assertContains('inventory', $units, 'a failed row for an invalid inventory entry (0.2.1)');
    }

    public function testTheApiFixturesCoverEveryOperationAndError(): void
    {
        $info = self::loadArray('api/info.json');
        $operations = $info['response']['operations'];
        $section = self::section('### 7b.2 Operations (exact JSON)', '### 7b.3 Precedence');
        self::assertSame(1, preg_match('/^Error codes: (.*)$/m', $section, $m));
        preg_match_all('/`([a-z_]+)`/', $m[1], $codes);
        self::assertNotEmpty($codes[1]);

        $seenOps = [];
        $seenCodes = [];
        $movedFrom = false;
        $shape = array_keys($this->archiveGetShape());
        foreach (self::fixtureFiles() as $file) {
            if (!str_starts_with($file, 'api/')) {
                continue;
            }
            $f = self::loadArray($file);
            self::assertSame(['operation', 'request', 'response'], array_keys($f), $file);
            self::assertContains($f['operation'], $operations, $file);
            $seenOps[$f['operation']] = true;
            foreach ($f['request'] as $field => $value) {
                self::assertArrayHasKey($field, self::API_FIELDS, $file . ': request field ' . $field);
                self::assertIsString($value, $file);
                self::assertSame(1, preg_match(self::API_FIELDS[$field], $value), $file . ': ' . $field);
            }
            $r = $f['response'];
            self::assertIsBool($r['ok'], $file);
            if ($r['ok'] === false) {
                self::assertSame(['ok', 'error'], array_keys($r), $file);
                self::assertSame(['code', 'message'], array_keys($r['error']), $file);
                self::assertContains($r['error']['code'], $codes[1], $file);
                $seenCodes[$r['error']['code']] = true;
                continue;
            }
            $movedFrom = $movedFrom || isset($r['moved_from']);
            if (in_array($f['operation'], ['archive-get', 'archive-enable', 'archive-freeze', 'archive-unfreeze', 'archive-end'], true)) {
                $keys = array_values(array_diff(array_keys($r), ['moved_from', 'overridden']));
                self::assertSame(array_values(array_diff($shape, ['moved_from', 'overridden'])), $keys, $file . ' has the archive-get shape');
                $archiveKeys = array_keys($r['archive']);
                self::assertSame(array_keys($this->archiveGetShape()['archive']), $archiveKeys, $file . ' archive keys');
                if ($f['operation'] !== 'archive-get') {
                    self::assertIsBool($r['request']['changed'], $file);
                }
            }
        }
        sort($operations);
        $ops = array_keys($seenOps);
        sort($ops);
        self::assertSame($operations, $ops, 'a fixture for every operation');
        $c = array_keys($seenCodes);
        sort($c);
        $want = $codes[1];
        sort($want);
        self::assertSame($want, $c, 'a fixture for every error code');
        self::assertTrue($movedFrom, 'a fixture with moved_from');
    }

    /**
     * Each variant 4.3 describes in words has a fixture: every removal
     * state with exactly its own extra keys, a status with a grace object,
     * and a failed restore with not_restored entries and an error.
     */
    public function testEveryVariantOfTheCommandLineOutputHasAFixture(): void
    {
        $section = self::section('### 4.3 Command line (one `flag.FlagSet` per invocation, as today; one type per flag name)', '### 4.4 Results, state and report');
        self::assertSame(1, preg_match('/^`removal\.state` is one of (.*?);/m', $section, $m));
        preg_match_all('/`([a-z]+)`(?: \(with `"?([a-z]+)"?)?/', $m[1], $states, PREG_SET_ORDER);
        $extra = [];
        foreach ($states as $st) {
            $extra[$st[1]] = $st[2] ?? '';
        }
        self::assertSame(['skipped', 'grace', 'done', 'stopped'], array_keys($extra));
        $base = ['state', 'candidates', 'removed', 'removed_bytes', 'capped'];
        $seen = [];
        $grace = 0;
        $partial = 0;
        foreach (self::fixtureFiles() as $file) {
            if (!str_starts_with($file, 'cli/') || !str_ends_with($file, '.json')) {
                continue;
            }
            $f = self::loadArray($file);
            if (array_is_list($f)) {
                foreach ($f as $r) {
                    if (!isset($r['archive']['removal'])) {
                        continue;
                    }
                    $rm = $r['archive']['removal'];
                    self::assertArrayHasKey($rm['state'], $extra, $file);
                    $seen[$rm['state']] = true;
                    $keys = array_values(array_diff(array_keys($rm), $base, $r['action'] === 'cleanup' ? ['plan', 'planned'] : []));
                    self::assertSame($extra[$rm['state']] === '' ? [] : [$extra[$rm['state']]], $keys, $file . ': the keys of removal state ' . $rm['state']);
                }
                continue;
            }
            if (array_key_exists('grace', $f) && $f['grace'] !== null) {
                self::assertSame(['due', 'messages', 'bytes'], array_keys($f['grace']), $file);
                $grace++;
            }
            if (isset($f['not_restored']) && $f['not_restored'] !== []) {
                foreach ($f['not_restored'] as $n) {
                    self::assertSame(['sha', 'reason'], array_keys($n), $file);
                    self::assertContains($n['reason'], ['read-back mismatch', 'missing from snapshot'], $file);
                }
                self::assertIsString($f['error'] ?? null, $file . ' has an error');
                $partial++;
            }
        }
        $s = array_keys($seen);
        sort($s);
        $want = array_keys($extra);
        sort($want);
        self::assertSame($want, $s, 'a fixture for every removal state');
        self::assertGreaterThan(0, $grace, 'a status with a grace period');
        self::assertGreaterThan(0, $partial, 'a restore that left messages out');
    }

    /**
     * Every api/ request sends the fields its operation takes by the table
     * of 7b.2, and the bad_request fixture is a call the table refuses.
     */
    public function testEveryRequestSendsTheFieldsItsOperationTakes(): void
    {
        $section = self::section('### 7b.2 Operations (exact JSON)', '### 7b.3 Precedence');
        preg_match_all('/^\| `([a-z-]+)` \| (none|required|optional) \| (none|required|optional)(?: \([^|]*\))? \| (none|optional) \|$/m', $section, $rows, PREG_SET_ORDER);
        $info = self::loadArray('api/info.json');
        $table = [];
        foreach ($rows as $r) {
            $table[$r[1]] = ['subscription' => $r[2], 'domain' => $r[3], 'request' => $r[4]];
        }
        $ops = array_keys($table);
        sort($ops);
        $want = $info['response']['operations'];
        sort($want);
        self::assertSame($want, $ops, 'the field table has a row for every operation');

        $pairs = ['subscription' => ['subscription_id', 'subscription_name'], 'domain' => ['domain_id', 'domain_name'], 'request' => ['request_id']];
        $refused = 0;
        foreach (self::fixtureFiles() as $file) {
            if (!str_starts_with($file, 'api/')) {
                continue;
            }
            $f = self::loadArray($file);
            $rule = $table[$f['operation']];
            $problems = [];
            foreach ($pairs as $what => $fields) {
                $sent = array_intersect($fields, array_keys($f['request']));
                if ($rule[$what] === 'none' && $sent !== []) {
                    $problems[] = $what . ' not taken';
                }
                if ($rule[$what] === 'required' && $sent === []) {
                    $problems[] = $what . ' missing';
                }
            }
            if (isset($f['request']['domain_id']) || isset($f['request']['domain_name'])) {
                if (!isset($f['request']['subscription_id']) && !isset($f['request']['subscription_name'])) {
                    $problems[] = 'domain without a subscription';
                }
            }
            $badRequest = $f['response']['ok'] === false && $f['response']['error']['code'] === 'bad_request';
            if ($badRequest) {
                self::assertNotSame([], $problems, $file . ' is a bad_request the table accepts');
                $refused++;
            } else {
                self::assertSame([], $problems, $file);
            }
            if (isset($f['response']['moved_from']) || ($f['response']['ok'] === false && $f['response']['error']['code'] === 'moved')) {
                foreach (['subscription_id', 'subscription_name', 'domain_id', 'domain_name'] as $k) {
                    self::assertArrayHasKey($k, $f['request'], $file . ': a moved case sends both fields of the domain');
                }
            }
        }
        self::assertGreaterThan(0, $refused);
    }

    /** @return array<string, mixed> the archive-get answer the document shows */
    private function archiveGetShape(): array
    {
        return self::loadArray('api/archive-enable.json')['response'];
    }

    public function testIdentifiersFollowTheValidators(): void
    {
        $n = 0;
        foreach (self::fixtureFiles() as $file) {
            if (str_ends_with($file, '.txt')) {
                continue;
            }
            foreach (self::idValues(self::load($file), $file) as [$key, $value, $where]) {
                self::assertSame(1, preg_match(self::ID_RULES[$key], $value), $where . ' = ' . $value);
                $n++;
            }
        }
        self::assertGreaterThan(20, $n);
    }

    /**
     * Any string that starts like an archive, run, plan, alarm or restore
     * id, wherever it sits (a key, a list, a sentence), has the full form
     * of its 4.3 validator.
     */
    public function testEveryIdLikeValueHasItsFullForm(): void
    {
        $shapes = [
            '/\ba[0-9a-f]{8,}\b/' => '/^a[0-9a-f]{16}$/D',
            '/\br[0-9]{8}T[0-9A-Za-z-]+/' => '/^r[0-9]{8}T[0-9]{6}Z-[0-9a-f]{6}$/D',
            '/\bp[0-9a-f]{8,}\b/' => '/^p[0-9a-f]{16}$/D',
            '/\bal[0-9a-f]{6,}\b/' => '/^al[0-9a-f]{12}$/D',
            '/\b[0-9]{14}-[0-9a-f]+\b/' => '/^[0-9]{14}-[0-9a-f]{24}$/D',
        ];
        $texts = [];
        foreach (self::fixtureFiles() as $file) {
            $texts[$file] = (string) file_get_contents(self::dir() . '/' . $file);
        }
        $texts['0.3.0.md'] = self::document();
        $n = 0;
        foreach ($texts as $where => $text) {
            foreach ($shapes as $find => $rule) {
                preg_match_all($find, $text, $m);
                foreach ($m[0] as $id) {
                    self::assertSame(1, preg_match($rule, $id), $where . ': ' . $id);
                    $n++;
                }
            }
        }
        self::assertGreaterThan(50, $n);
    }

    public function testTheUsageCallsAnswerTheUsageDocument(): void
    {
        $usage = self::loadArray('usage.json');
        $all = self::loadArray('api/usage.json')['response'];
        self::assertTrue($all['ok']);
        unset($all['ok']);
        self::assertSame(self::encode(json_decode((string) json_encode($usage))), self::encode(json_decode((string) json_encode($all))));

        foreach (['api/usage-subscription.json', 'api/usage-domain.json'] as $file) {
            $f = self::loadArray($file);
            $sub = $f['request']['subscription_id'];
            $dom = $f['request']['domain_id'] ?? null;
            $want = $usage;
            $want['domains'] = array_values(array_filter($usage['domains'], static fn (array $d): bool => $d['subscription']['id'] === $sub && ($dom === null || $d['domain']['id'] === $dom)));
            $want['subscriptions'] = array_values(array_filter($usage['subscriptions'], static fn (array $s): bool => $s['id'] === $sub));
            $want['held_archives'] = array_values(array_filter($usage['held_archives'], static fn (array $h): bool => $h['last_subscription']['id'] === $sub));
            self::assertNotEmpty($want['domains'], $file);
            $got = $f['response'];
            self::assertTrue($got['ok'], $file);
            unset($got['ok']);
            self::assertSame(json_encode($want), json_encode($got), $file);
        }
    }

    public function testNoFixtureLeavesAValueOut(): void
    {
        foreach (self::fixtureFiles() as $file) {
            $text = (string) file_get_contents(self::dir() . '/' . $file);
            self::assertStringNotContainsString('...', $text, $file . ' spells every value out');
        }
        foreach (self::blocks() as $b) {
            self::assertStringNotContainsString('...', $b['body'], $b['file'] . ' block spells every value out');
        }
    }
}
