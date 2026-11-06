<?php

// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace Relical\Whmcs\Tests\Unit\Billing;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;

/**
 * Plan W2, reviewer attack: no float, no GiB and no rounding function in the
 * billing library. Every file under lib/Billing/ is scanned token by token,
 * so a later file added there is held to the same rule.
 */
#[CoversNothing]
final class ArithmeticSourceTest extends TestCase
{
    /** Functions that produce or round floats. */
    private const FORBIDDEN_FUNCTIONS = [
        'round', 'floor', 'ceil', 'fdiv', 'fmod', 'floatval', 'doubleval', 'number_format', 'pow', 'is_float',
    ];

    /** Binary sizes: a block is decimal GB. */
    private const FORBIDDEN_NUMBERS = ['1024', '1_024', '1048576', '1073741824', '1_073_741_824'];

    /**
     * @return list<string>
     */
    private static function sources(): array
    {
        $dir = dirname(__DIR__, 3) . '/modules/servers/relical/lib/Billing';
        $files = glob($dir . '/*.php');
        self::assertIsArray($files);
        self::assertNotEmpty($files, 'no billing sources found in ' . $dir);

        return $files;
    }

    /**
     * @return list<string> what is wrong in one source, empty when nothing is
     */
    public static function offences(string $code): array
    {
        $found = [];
        $tokens = \PhpToken::tokenize($code);
        $significant = array_values(array_filter(
            $tokens,
            static fn (\PhpToken $t): bool => !$t->isIgnorable(),
        ));
        foreach ($significant as $i => $token) {
            $text = strtolower($token->text);
            if ($token->is(T_DNUMBER)) {
                $found[] = 'float literal ' . $token->text . ' on line ' . $token->line;
            }
            if ($token->is(T_DOUBLE_CAST)) {
                $found[] = 'float cast on line ' . $token->line;
            }
            if ($token->is(T_LNUMBER) && in_array($text, self::FORBIDDEN_NUMBERS, true)) {
                $found[] = 'binary size ' . $token->text . ' on line ' . $token->line;
            }
            if ($token->is(T_POW) || $token->is(T_POW_EQUAL) || $token->text === '/' || $token->is(T_DIV_EQUAL)) {
                // ** on integers is allowed only as 10 ** n (Convert); / always yields a float risk.
                if ($token->text === '/' || $token->is(T_DIV_EQUAL)) {
                    $found[] = 'division operator on line ' . $token->line . ' (use intdiv)';
                } elseif (($significant[$i - 1]->text ?? '') !== '10') {
                    $found[] = 'power operator on line ' . $token->line;
                }
            }
            if ($token->is(T_STRING) && in_array($text, ['float', 'double'], true)) {
                $found[] = 'float type on line ' . $token->line;
            }
            $isCall = $token->is([T_STRING, T_NAME_FULLY_QUALIFIED])
                && ($significant[$i + 1]->text ?? '') === '(';
            $previous = $significant[$i - 1] ?? null;
            $isMember = $previous !== null && $previous->is([T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION]);
            if ($isCall && !$isMember && in_array(ltrim($text, '\\'), self::FORBIDDEN_FUNCTIONS, true)) {
                $found[] = $token->text . '() on line ' . $token->line;
            }
        }

        return $found;
    }

    public function testBillingSourcesUseIntegerArithmeticOnly(): void
    {
        foreach (self::sources() as $file) {
            $code = file_get_contents($file);
            self::assertIsString($code);
            self::assertSame([], self::offences($code), basename($file));
        }
    }

    public function testTheScannerCatchesEachOffence(): void
    {
        $samples = [
            '<?php $a = 1.5;',
            '<?php $a = (float) $b;',
            '<?php $a = 1024;',
            '<?php $a = 1073741824;',
            '<?php $a = $b / $c;',
            '<?php $a /= 2;',
            '<?php $a = 2 ** $b;',
            '<?php function f(float $a): int {}',
            '<?php $a = round($b);',
            '<?php $a = \ceil($b);',
            '<?php $a = floor($b);',
            '<?php $a = number_format($b, 2);',
        ];
        foreach ($samples as $sample) {
            self::assertNotSame([], self::offences($sample), $sample);
        }
        self::assertSame([], self::offences('<?php $floor = 1; $x->floor(); $y = 10 ** $s; $z = intdiv($a, $b);'));
    }
}
