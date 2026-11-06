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

    private static function names(string $text, string $id): bool
    {
        return preg_match('/\b' . preg_quote($id, '/') . '\b/', $text) === 1;
    }

    public function testThePinnedFilesHoldTheFactsTheyClaim(): void
    {
        $plesk = self::pleskFacts();
        self::assertCount(57, $plesk);
        self::assertSame('F01', array_key_first($plesk));
        self::assertSame('F57', array_key_last($plesk));
        self::assertSame(['D1', 'D2', 'D3', 'D4', 'D5', 'D6', 'D7', 'D8', 'D9', 'D10'], array_keys(self::dovecotFacts()));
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
        self::assertSame(['F04', 'F11', 'F17', 'F33', 'D2', 'D8', 'D9', 'D10'], $differs);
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
        self::assertSame(['F25', 'F32'], $unobserved);
        foreach ($unobserved as $id) {
            self::assertTrue(self::names($open, $id), $id . ' was not observed but is not open');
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
            self::assertMatchesRegularExpression('/\b(D[0-9]+|F[0-9]{2})\b/', $text, $id . ' names no pinned fact');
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

    public function testTheContractHasNoUnreconciledMark(): void
    {
        $doc = self::read('0.3.0.md');
        self::assertStringNotContainsString('to confirm', $doc);
        self::assertStringNotContainsString('A later task folds', self::read('0.3.0-pinned-plesk.md'));
        self::assertStringNotContainsString('A later task moves', self::read('0.3.0-pinned-dovecot.md'));
    }
}
