<?php

declare(strict_types=1);

namespace Relical\Whmcs\Tests\Support;

/**
 * Reads one WHMCS table structure file (tests/Support/schema/<table>.sql):
 * a MariaDB CREATE TABLE statement and the comment lines above it, nothing
 * else. Any other line (a row, a SET, a DROP, an AUTO_INCREMENT counter
 * that would reveal how many rows an installation holds) is refused, so a
 * structure file can never carry data.
 *
 * @phpstan-type Column array{type: string, length: int|null, scale: int|null, unsigned: bool, nullable: bool, default: string|null, autoIncrement: bool, values: list<string>}
 * @phpstan-type Structure array{columns: array<string, Column>, primary: list<string>, unique: array<string, list<string>>}
 */
final class MariaDbStructure
{
    private const TYPES = [
        'int', 'integer', 'tinyint', 'smallint', 'mediumint', 'bigint',
        'decimal', 'varchar', 'char', 'text', 'mediumtext', 'longtext',
        'date', 'datetime', 'timestamp', 'enum',
    ];

    private function __construct()
    {
    }

    /**
     * Every structure file of a directory, by table name, sorted.
     *
     * @return array<string, Structure>
     */
    public static function directory(string $dir): array
    {
        $files = glob($dir . '/*.sql');
        if ($files === false || $files === []) {
            throw new \RuntimeException("no structure files in $dir");
        }
        sort($files);
        $out = [];
        foreach ($files as $file) {
            [$table, $structure] = self::parse((string) file_get_contents($file));
            if ($table . '.sql' !== basename($file)) {
                throw new \RuntimeException(basename($file) . " defines $table");
            }
            $out[$table] = $structure;
        }
        return $out;
    }

    /**
     * @return array{0: string, 1: Structure}
     */
    public static function parse(string $sql): array
    {
        $table = null;
        $closed = false;
        $columns = [];
        $primary = [];
        $unique = [];
        foreach (explode("\n", $sql) as $number => $raw) {
            $line = trim($raw);
            $where = 'line ' . ($number + 1);
            if ($closed) {
                if ($line !== '') {
                    throw new \RuntimeException("$where: nothing may follow the CREATE TABLE statement");
                }
                continue;
            }
            if ($table === null) {
                if ($line === '' || str_starts_with($line, '-- ')) {
                    continue;
                }
                if (preg_match('/^CREATE TABLE `([a-z_]+)` \($/', $line, $m) !== 1) {
                    throw new \RuntimeException("$where: only comments may precede CREATE TABLE: $line");
                }
                $table = $m[1];
                continue;
            }
            if (preg_match('/^\) ENGINE=InnoDB(?: DEFAULT CHARSET=\w+)?(?: COLLATE=\w+)?;$/', $line) === 1) {
                $closed = true;
                continue;
            }
            $line = rtrim($line, ',');
            if (preg_match('/^PRIMARY KEY \((.*)\)$/', $line, $m) === 1) {
                $primary = self::keyColumns($m[1], $where);
                continue;
            }
            if (preg_match('/^UNIQUE KEY `(\w+)` \((.*)\)$/', $line, $m) === 1) {
                $unique[$m[1]] = self::keyColumns($m[2], $where);
                continue;
            }
            if (preg_match('/^KEY `\w+` \((.*)\)$/', $line, $m) === 1) {
                // Plain indexes change no behaviour the tests can see; their
                // columns must still exist.
                foreach (self::keyColumns($m[1], $where) as $column) {
                    if (!isset($columns[$column])) {
                        throw new \RuntimeException("$where: index on unknown column $column");
                    }
                }
                continue;
            }
            if (preg_match('/^`(\w+)` (\w+)(?:\(([^)]*)\))?(.*)$/', $line, $m) !== 1) {
                throw new \RuntimeException("$where: not a column or index definition: $line");
            }
            $columns[$m[1]] = self::column(strtolower($m[2]), $m[3], $m[4], $where);
        }
        if ($table === null || !$closed) {
            throw new \RuntimeException('no complete CREATE TABLE statement');
        }
        foreach (array_merge($primary, ...array_values($unique)) as $column) {
            if (!isset($columns[$column])) {
                throw new \RuntimeException("key on unknown column $column");
            }
        }
        return [$table, ['columns' => $columns, 'primary' => $primary, 'unique' => $unique]];
    }

    /**
     * @return Column
     */
    private static function column(string $type, string $args, string $rest, string $where): array
    {
        if (!in_array($type, self::TYPES, true)) {
            throw new \RuntimeException("$where: unknown type $type");
        }
        $length = null;
        $scale = null;
        $values = [];
        if ($type === 'enum') {
            if (preg_match_all("/'([^']*)'/", $args, $vm) < 1) {
                throw new \RuntimeException("$where: enum without values");
            }
            $values = $vm[1];
        } elseif ($args !== '') {
            if (preg_match('/^(\d+)(?:,(\d+))?$/', $args, $am) !== 1) {
                throw new \RuntimeException("$where: bad type arguments ($args)");
            }
            $length = (int) $am[1];
            $scale = isset($am[2]) ? (int) $am[2] : null;
        }
        $rest = ' ' . trim($rest) . ' ';
        $take = static function (string $pattern) use (&$rest): ?array {
            if (preg_match($pattern, $rest, $found) !== 1) {
                return null;
            }
            $rest = str_replace($found[0], ' ', $rest);
            return $found;
        };
        $unsigned = $take('/ unsigned /') !== null;
        $take('/ COLLATE \w+ /');
        $default = null;
        $found = $take("/ DEFAULT ('[^']*'|NULL|CURRENT_TIMESTAMP|-?\\d+(?:\\.\\d+)?) /");
        if ($found !== null && $found[1] !== 'NULL') {
            $default = trim($found[1], "'");
        }
        $notNull = $take('/ NOT NULL /') !== null;
        $take('/ NULL /');
        $auto = $take('/ AUTO_INCREMENT /') !== null;
        if (trim($rest) !== '') {
            throw new \RuntimeException("$where: unknown column attribute: " . trim($rest));
        }
        return [
            'type' => $type === 'integer' ? 'int' : $type,
            'length' => $length,
            'scale' => $scale,
            'unsigned' => $unsigned,
            'nullable' => !$notNull,
            'default' => $default,
            'autoIncrement' => $auto,
            'values' => $values,
        ];
    }

    /**
     * @return list<string>
     */
    private static function keyColumns(string $list, string $where): array
    {
        $columns = [];
        foreach (explode(',', $list) as $part) {
            if (preg_match('/^`(\w+)`(?:\(\d+\))?$/', trim($part), $m) !== 1) {
                throw new \RuntimeException("$where: bad key column $part");
            }
            $columns[] = $m[1];
        }
        return $columns;
    }
}
