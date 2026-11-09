<?php

declare(strict_types=1);

namespace Noiz\Relical\Tests;

use PHPUnit\Framework\TestCase;

/**
 * The contract (docs/contract/0.3.0.md) accounts for every fact that tasks
 * I2 and I2b observed on real Dovecot and Plesk
 * (docs/contract/0.3.0-pinned-dovecot.md and 0.3.0-pinned-plesk.md):
 * each one is listed in the contract's "Pinned Dovecot behaviour" or
 * "Pinned Plesk behaviour", each one that differs from the plan is an
 * amendment, and each one that could not be observed is a fact still open
 * with the task that settles it. A pinned file that gains a fact the
 * contract does not name fails this test.
 *
 * D11 was observed later, by task C18's archive e2e.
 *
 * The image's trial licence allows one domain, so I2b could not show F25
 * and F32 there. Both were observed afterwards on a Plesk whose licence
 * allows more, and both agree with the plan: no fact is left unobserved.
 */
final class PinnedFactsTest extends TestCase
{
    private const DOVECOT = 'Pinned Dovecot behaviour';
    private const PLESK = 'Pinned Plesk behaviour';
    private const AMENDMENTS = 'Amendments to the plan after I2 and I2b';
    private const OPEN = 'Facts still open';

    /** A task id of the build plan, or the release gate. */
    private const TASK = '/\b([CEI][0-9]+[a-z]?|release gate)\b/';

    private static function read(string $name): string
    {
        $path = dirname(__DIR__, 3) . '/docs/contract/' . $name;
        self::assertFileExists($path);

        return (string) file_get_contents($path);
    }

    /** The text of the contract's section `## $title`, up to the next `## ` heading. */
    private static function section(string $title): string
    {
        $doc = self::read('0.3.0.md');
        $start = strpos($doc, "\n## " . $title . "\n");
        self::assertNotFalse($start, 'the contract has no section "' . $title . '"');
        $end = strpos($doc, "\n## ", $start + 1);

        return $end === false ? substr($doc, $start) : substr($doc, $start, $end - $start);
    }

    /** @return array<string, string> the pinned Plesk facts, F01 => its text */
    private static function pleskFacts(): array
    {
        preg_match_all('/^- \*\*(F[0-9]{2})\*\*(.*?)(?=^- \*\*F[0-9]{2}\*\*|^#)/ms', self::read('0.3.0-pinned-plesk.md') . "\n#", $m, PREG_SET_ORDER);
        $out = [];
        foreach ($m as $f) {
            self::assertArrayNotHasKey($f[1], $out, $f[1] . ' twice');
            $out[$f[1]] = $f[2];
        }

        return $out;
    }

    /** @return array<string, string> the pinned Dovecot sections, D1 => its text */
    private static function dovecotFacts(): array
    {
        preg_match_all('/^## ([0-9]+)\. (.*?)(?=^## |\z)/ms', self::read('0.3.0-pinned-dovecot.md'), $m, PREG_SET_ORDER);
        $out = [];
        foreach ($m as $f) {
            $out['D' . $f[1]] = $f[2];
        }

        return $out;
    }

    /** @return array<string, string> the entries `- **ID. Title** ...` of a section, ID => its text after the title */
    private static function entries(string $section, string $prefix): array
    {
        preg_match_all('/^- \*\*(' . $prefix . '[0-9]+)\.[^*\n]*\*\*(.*?)(?=^- \*\*|^#|\z)/ms', $section, $m, PREG_SET_ORDER);
        $out = [];
        foreach ($m as $e) {
            self::assertArrayNotHasKey($e[1], $out, $e[1] . ' twice');
            $out[$e[1]] = $e[2];
        }

        return $out;
    }

    /** @return array<string, string> the entries `- **ID. Title** ...` of a section, ID => its title and text */
    private static function wholeEntries(string $section, string $prefix): array
    {
        preg_match_all('/^- \*\*(' . $prefix . '[0-9]+)\.(.*?)(?=^- \*\*|^#|\z)/ms', $section, $m, PREG_SET_ORDER);
        $out = [];
        foreach ($m as $e) {
            $out[$e[1]] = $e[2];
        }

        return $out;
    }

    private static function names(string $text, string $id): bool
    {
        return preg_match('/\b' . preg_quote($id, '/') . '\b/', $text) === 1;
    }

    public function testThePinnedFilesHoldTheFactsTheyClaim(): void
    {
        $plesk = self::pleskFacts();
        self::assertCount(60, $plesk);
        self::assertSame('F01', array_key_first($plesk));
        self::assertSame('F60', array_key_last($plesk));
        self::assertSame(['D1', 'D2', 'D3', 'D4', 'D5', 'D6', 'D7', 'D8', 'D9', 'D10', 'D11'], array_keys(self::dovecotFacts()));
    }

    public function testTheContractLinksBothPinnedFiles(): void
    {
        self::assertStringContainsString('(0.3.0-pinned-dovecot.md)', self::section(self::DOVECOT));
        self::assertStringContainsString('(0.3.0-pinned-plesk.md)', self::section(self::PLESK));
    }

    public function testEveryPinnedFactIsNamedInItsSection(): void
    {
        $dovecot = self::section(self::DOVECOT);
        foreach (array_keys(self::dovecotFacts()) as $id) {
            self::assertTrue(self::names($dovecot, $id), $id . ' is not in "' . self::DOVECOT . '"');
        }
        $plesk = self::section(self::PLESK);
        foreach (array_keys(self::pleskFacts()) as $id) {
            self::assertTrue(self::names($plesk, $id), $id . ' is not in "' . self::PLESK . '"');
        }
    }

    public function testEveryDifferenceIsAnAmendment(): void
    {
        $amendments = self::section(self::AMENDMENTS);
        $differs = [];
        foreach (self::pleskFacts() as $id => $text) {
            if (str_contains($text, 'Verdict: differs')) {
                $differs[] = $id;
            }
        }
        foreach (self::dovecotFacts() as $id => $text) {
            if (str_contains($text, 'Differs') || str_contains($text, 'not in the plan')) {
                $differs[] = $id;
            }
        }
        self::assertSame(['F04', 'F11', 'F17', 'F33', 'F58', 'F60', 'D2', 'D8', 'D9', 'D10', 'D11'], $differs);
        foreach ($differs as $id) {
            self::assertTrue(self::names($amendments, $id), $id . ' differs from the plan but is no amendment');
        }
    }

    public function testEveryFactNotObservedIsStillOpen(): void
    {
        $open = self::section(self::OPEN);
        $unobserved = [];
        foreach (self::pleskFacts() as $id => $text) {
            if (str_contains($text, 'Verdict: not observed')) {
                $unobserved[] = $id;
            }
        }
        self::assertSame([], $unobserved);
        foreach ($unobserved as $id) {
            self::assertTrue(self::names($open, $id), $id . ' was not observed but is not open');
        }
    }

    /**
     * F25 (an add-on domain's GUID) and F32 (GUID and id across a move
     * within an account) were observed outside the image and agree with
     * the plan. The pinned file says where and what; the contract's rows
     * are confirmed, its open fact O1 is closed, 4.6 and 7b.2 no longer
     * call the move unobserved, and the test with a domain whose GUID or
     * id changed in a move stays with the tasks that carry it.
     */
    public function testTheFactsTheImageCouldNotShowAreObservedAndAgree(): void
    {
        $facts = self::pleskFacts();
        $rows = self::verdicts(self::PLESK);
        foreach (['F25', 'F32'] as $id) {
            self::assertStringContainsString('Verdict: agrees with the plan', $facts[$id], $id);
            self::assertStringContainsString('licence allows', $facts[$id], $id . ' says where it was observed');
            self::assertStringStartsWith('confirmed', $rows[$id], $id);
        }
        self::assertStringContainsString('the same id', $facts['F32']);
        self::assertStringContainsString('the same GUID', $facts['F32']);

        $pinned = self::read('0.3.0-pinned-plesk.md');
        self::assertStringNotContainsString('Unconfirmed', $pinned);
        self::assertStringNotContainsString('not yet confirmed', $pinned);

        $doc = self::read('0.3.0.md');
        self::assertStringNotContainsString('open (O1)', $doc);
        self::assertStringNotContainsString('not yet observed', $doc);
        self::assertStringNotContainsString('until O1 is settled', $doc);

        $open = self::section(self::OPEN);
        self::assertArrayNotHasKey('O1', self::entries($open, 'O'), 'O1 is settled and is no open fact');
        self::assertSame(['O2', 'O3', 'O4', 'O5', 'O6', 'O7', 'O8', 'O9', 'O10'], array_keys(self::entries($open, 'O')), 'the other open facts keep their numbers');
        self::assertSame(1, preg_match('/^O1 \(.*$/m', $open, $settled), 'the section says how O1 was settled');
        foreach (['F25', 'F32', 'C11', 'E4', 'E11', '`not_found`', 'never bound to the old record', 'never counted twice'] as $needle) {
            self::assertStringContainsString($needle, $settled[0], 'the settled O1');
        }
    }

    public function testEachAmendmentSaysWhatChangesAndForWhom(): void
    {
        $entries = self::entries(self::section(self::AMENDMENTS), 'A');
        self::assertNotEmpty($entries);
        foreach ($entries as $id => $text) {
            foreach (['Plan assumed:', 'Observed:', 'Build:'] as $part) {
                self::assertStringContainsString($part, $text, $id);
            }
            // The evidence: a pinned fact, or for restic (which I2 and I2b
            // did not observe) the integration test of the real binary.
            self::assertMatchesRegularExpression('/\b(D[0-9]+|F[0-9]{2})\b|`TestReal[A-Za-z0-9]+`/', $text, $id . ' names no pinned fact or real-binary test');
            self::assertMatchesRegularExpression(self::TASK, substr($text, (int) strpos($text, 'Build:')), $id . ' names no task');
        }
    }

    public function testEachOpenFactNamesTheTaskThatSettlesIt(): void
    {
        $entries = self::entries(self::section(self::OPEN), 'O');
        self::assertNotEmpty($entries);
        foreach ($entries as $id => $text) {
            self::assertStringContainsString('Settled by:', $text, $id);
            self::assertMatchesRegularExpression(self::TASK, substr($text, (int) strpos($text, 'Settled by:')), $id . ' names no task');
        }
    }

    /**
     * The verdict column of the contract's table for a section:
     * fact id => its last cell.
     *
     * @return array<string, string>
     */
    private static function verdicts(string $title): array
    {
        preg_match_all('/^\| ((?:F[0-9]{2})|(?:D[0-9]+)) \| .* \| ([^|]+) \|$/m', self::section($title), $m, PREG_SET_ORDER);
        $out = [];
        foreach ($m as $row) {
            self::assertArrayNotHasKey($row[1], $out, $row[1] . ' has two rows');
            $out[$row[1]] = trim($row[2]);
        }

        return $out;
    }

    /**
     * Each row's verdict is the pinned file's verdict: a fact that
     * differs ends `differs (An)` and that amendment names it, a fact not
     * observed is `open (On)` and that open fact names it, and every other
     * row starts with `confirmed`. A Dovecot fact that differs names its
     * amendment in the row.
     */
    public function testEachRowStatesThePinnedVerdict(): void
    {
        $amendments = self::wholeEntries(self::section(self::AMENDMENTS), 'A');
        $open = self::wholeEntries(self::section(self::OPEN), 'O');

        $rows = self::verdicts(self::PLESK);
        self::assertSame(array_keys(self::pleskFacts()), array_keys($rows));
        foreach (self::pleskFacts() as $id => $text) {
            $row = $rows[$id];
            if (str_contains($text, 'Verdict: differs')) {
                self::assertSame(1, preg_match('/^differs \((A[0-9]+)\)$/D', $row, $m), $id . ' differs but its row says "' . $row . '"');
                self::assertArrayHasKey($m[1], $amendments, $id . ' names no existing amendment');
                self::assertTrue(self::names($amendments[$m[1]], $id), $m[1] . ' does not name ' . $id);
            } elseif (str_contains($text, 'Verdict: not observed')) {
                self::assertSame(1, preg_match('/^open \((O[0-9]+)\)$/D', $row, $m), $id . ' was not observed but its row says "' . $row . '"');
                self::assertArrayHasKey($m[1], $open, $id . ' names no existing open fact');
                self::assertTrue(self::names($open[$m[1]], $id), $m[1] . ' does not name ' . $id);
            } else {
                self::assertStringStartsWith('confirmed', $row, $id . ' agrees with the plan');
            }
        }

        $rows = self::verdicts(self::DOVECOT);
        self::assertSame(array_keys(self::dovecotFacts()), array_keys($rows));
        foreach (self::dovecotFacts() as $id => $text) {
            $row = $rows[$id];
            self::assertStringStartsWith('confirmed', $row, $id);
            if (str_contains($text, 'Differs') || str_contains($text, 'not in the plan')) {
                self::assertSame(1, preg_match('/\((A[0-9]+)\)/', $row, $m), $id . ' differs but its row names no amendment');
                self::assertArrayHasKey($m[1], $amendments, $id);
                self::assertTrue(self::names($amendments[$m[1]], $id), $m[1] . ' does not name ' . $id);
            }
        }
    }

    /** The row of 4.2's inventory table whose first cell is `$field`. */
    private static function inventoryRow(string $field): string
    {
        $doc = self::read('0.3.0.md');
        self::assertSame(1, preg_match('/^\| `' . preg_quote($field, '/') . '` \|(.*)$/m', $doc, $m), 'the 4.2 row of ' . $field);

        return $m[1];
    }

    /** The text of a `### ` subsection of the contract, up to the next heading of level 2 or 3. */
    private static function subsection(string $title): string
    {
        $doc = self::read('0.3.0.md');
        $start = strpos($doc, "\n### " . $title);
        self::assertNotFalse($start, 'the contract has no subsection "' . $title . '"');
        self::assertSame(1, preg_match('/\n#{2,3} /', $doc, $m, PREG_OFFSET_CAPTURE, $start + 1));

        return substr($doc, $start, $m[0][1] - $start);
    }

    /**
     * The contract's own rules state what was observed, not what the plan
     * assumed: 4.2 reads the main domain's site status (F17) and the owner
     * from either field (F04, F33), 4.3 puts the INBOX at
     * `<restored_to>.INBOX` (D9), and 7b.1 refuses non-string and
     * non-ASCII values and still audits them losslessly (F46, F50).
     */
    public function testTheContractRulesStateTheObservedBehaviour(): void
    {
        $status = self::inventoryRow('panel_status');
        foreach (['`site` `gen_info/status`', 'main domain', 'F17', 'A3'] as $needle) {
            self::assertStringContainsString($needle, $status, 'the panel_status rule of 4.2');
        }
        $owner = self::inventoryRow('owner');
        foreach (['`owner-id`', '`owner-login`', 'F04', 'F33', 'A1'] as $needle) {
            self::assertStringContainsString($needle, $owner, 'the owner rule of 4.2');
        }

        $cli = self::subsection('4.3 Command line');
        self::assertStringContainsString('lands as `<restored_to>.INBOX`, never in `restored_to` itself', $cli);

        $hook = self::subsection('7b.1 Transport, authentication, audit');
        foreach (['not a string', 'not printable ASCII', '`bad_request`', 'F46', 'F50'] as $needle) {
            self::assertStringContainsString($needle, $hook, 'the hook input rule of 7b.1');
        }
        self::assertSame(1, preg_match('/^- Audit: .*$/m', $hook, $audit), 'the audit rule of 7b.1');
        foreach (['"refused"', '"hex"', 'lower-case hexadecimal', 'never fails', 'still answers `bad_request`'] as $needle) {
            self::assertStringContainsString($needle, $audit[0], 'the audit of a refused value');
        }
    }

    /**
     * The rollback runbook of A9 covers every place Plesk keeps the plan
     * item (service plans, add-on plans and subscriptions that carry it
     * themselves), names the release it returns to, and leaves what F57
     * did not observe open.
     */
    public function testTheRollbackAmendmentCoversEveryPlaceThePlanItemLives(): void
    {
        $a9 = self::entries(self::section(self::AMENDMENTS), 'A')['A9'] ?? '';
        foreach (['service plan', 'add-on plan', 'locked', 'plesk bin subscription --add-custom-plan-item', 'plesk bin service_plan --add-custom-plan-item', 'service_plan_addon', '0.2.2'] as $needle) {
            self::assertStringContainsString($needle, $a9, 'A9');
        }
        self::assertStringNotContainsString('0.2.1', $a9, 'A9 names the rollback target of delta section 9');
        $open = self::wholeEntries(self::section(self::OPEN), 'O');
        $f57 = array_filter($open, static fn (string $t): bool => self::names($t, 'F57'));
        self::assertCount(1, $f57, 'what F57 did not observe is one open fact');
        $text = (string) reset($f57);
        foreach (['add-on plan', 'locked', 'install'] as $needle) {
            self::assertStringContainsString($needle, $text, 'the open fact of F57');
        }
    }

    public function testTheContractHasNoUnreconciledMark(): void
    {
        $doc = self::read('0.3.0.md');
        self::assertStringNotContainsString('to confirm', $doc);
        self::assertStringNotContainsString('A later task folds', self::read('0.3.0-pinned-plesk.md'));
        self::assertStringNotContainsString('A later task moves', self::read('0.3.0-pinned-dovecot.md'));
    }
}
