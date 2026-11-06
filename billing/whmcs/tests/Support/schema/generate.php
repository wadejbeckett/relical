<?php

/*
 * Writes the PHP column list of tests/Support/WhmcsTables.php (the block
 * between its BEGIN GENERATED and END GENERATED lines) from the structure
 * files beside this script. Run it after changing a structure file:
 *
 *     php tests/Support/schema/generate.php
 *
 * WhmcsTablesAgreeTest fails while the list and the files disagree.
 */

declare(strict_types=1);

require __DIR__ . '/../../../vendor/autoload.php';

use Relical\Whmcs\Tests\Support\MariaDbStructure;

$target = __DIR__ . '/../WhmcsTables.php';
$source = (string) file_get_contents($target);
$begin = '    // BEGIN GENERATED';
$end = '    // END GENERATED';
$from = strpos($source, $begin);
$to = strpos($source, $end);
if ($from === false || $to === false || $to < $from) {
    fwrite(STDERR, "WhmcsTables.php has no generated block\n");
    exit(1);
}
$from = strpos($source, "\n", $from) + 1;

/** @param mixed $value */
function export($value, string $indent): string
{
    if ($value === null) {
        return 'null';
    }
    if (!is_array($value)) {
        return var_export($value, true);
    }
    if ($value === []) {
        return '[]';
    }
    $inner = $indent . '    ';
    $list = array_is_list($value);
    // A column (or a key's column list) is one line: its values are scalars
    // or lists of scalars.
    $leaf = true;
    foreach ($value as $item) {
        $leaf = $leaf && (!is_array($item) || ($item === [] || (array_is_list($item) && count(array_filter($item, 'is_array')) === 0)));
    }
    if ($leaf) {
        $parts = [];
        foreach ($value as $key => $item) {
            $parts[] = ($list ? '' : var_export($key, true) . ' => ') . (is_array($item)
                ? '[' . implode(', ', array_map(static fn ($v): string => var_export($v, true), $item)) . ']'
                : export($item, $inner));
        }
        return '[' . implode(', ', $parts) . ']';
    }
    $lines = [];
    foreach ($value as $key => $item) {
        $lines[] = $inner . ($list ? '' : var_export($key, true) . ' => ') . export($item, $inner) . ',';
    }
    return "[\n" . implode("\n", $lines) . "\n" . $indent . ']';
}

$block = '    public const STRUCTURES = ' . export(MariaDbStructure::directory(__DIR__), '    ') . ";\n";
file_put_contents($target, substr($source, 0, $from) . $block . substr($source, $to));
echo "wrote the column list of " . realpath($target) . "\n";
