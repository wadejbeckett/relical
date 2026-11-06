<?php

declare(strict_types=1);

namespace Noiz\Relical;

use RuntimeException;

/**
 * The extension's audit trail (design 6.5): `/var/lib/relical/panel/
 * audit.jsonl`, one JSON line per settings write and per control call,
 * appended under flock, 0600 in a 0700 directory. Root writes it; the web
 * process never does.
 *
 * A settings write opens the file before it changes anything (open()), so
 * a change is never made that cannot be audited, then writes its line with
 * write() once the outcome is known. Each line starts with `time`; the
 * caller gives the rest (`actor`, `kind`, `subscription`, `domain`,
 * `before`, `after`, `request`, `source_address`, `result` for a settings
 * write). A line is always valid UTF-8 JSON: bytes that are not UTF-8 are
 * replaced, so writing it never fails on a value.
 */
final class PanelAudit
{
    private string $path;

    /** @var callable(): string */
    private $now;

    /** @param ?callable(): string $now the time as the contract writes it (replaceable in tests) */
    public function __construct(string $path, ?callable $now = null)
    {
        $this->path = $path;
        $this->now = $now ?? static fn (): string => gmdate('Y-m-d\TH:i:s\Z');
    }

    public static function fromPlesk(): self
    {
        return new self(Paths::PANEL_AUDIT);
    }

    public function path(): string
    {
        return $this->path;
    }

    /**
     * Opens the audit file for appending (creating it 0600, and its
     * directory 0700); refuses a symbolic link or anything but a regular
     * file. The file is opened read-write ('a+'), which on Linux never
     * blocks on a FIFO the way a write-only open does, so a FIFO at the
     * path is refused by the check after it instead of hanging the script.
     *
     * @return resource
     */
    public function open()
    {
        RootFile::ensureDir(dirname($this->path), 0700);
        if (is_link($this->path)) {
            throw new RuntimeException(sprintf('%s is a symbolic link', $this->path));
        }
        $previousUmask = umask(0077);
        try {
            $handle = @fopen($this->path, 'a+');
        } finally {
            umask($previousUmask);
        }
        if ($handle === false) {
            throw new RuntimeException(sprintf('could not open %s', $this->path));
        }
        $stat = fstat($handle);
        if ($stat === false || ($stat['mode'] & 0170000) !== 0100000 || !@chmod($this->path, 0600)) {
            fclose($handle);
            throw new RuntimeException(sprintf('%s is not a file this extension can write', $this->path));
        }

        return $handle;
    }

    /**
     * Appends one line to a handle from open().
     *
     * @param resource             $handle
     * @param array<string, mixed> $fields
     */
    public function write($handle, array $fields): void
    {
        $line = $this->line($fields);
        $ok = flock($handle, LOCK_EX)
            && fwrite($handle, $line) === strlen($line)
            && fflush($handle);
        flock($handle, LOCK_UN);
        if (!$ok) {
            throw new RuntimeException(sprintf('could not write to %s', $this->path));
        }
    }

    /** @param array<string, mixed> $fields */
    public function append(array $fields): void
    {
        $handle = $this->open();
        try {
            $this->write($handle, $fields);
        } finally {
            fclose($handle);
        }
    }

    /** @param array<string, mixed> $fields */
    public function line(array $fields): string
    {
        unset($fields['time']);
        $json = json_encode(
            ['time' => ($this->now)()] + $fields,
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE
        );
        if ($json === false) {
            throw new RuntimeException('the audit line could not be written as JSON: ' . json_last_error_msg());
        }

        return $json . "\n";
    }
}
