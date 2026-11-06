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
 *
 * The file is bounded: once it holds
 * MAX_BYTES, open() renames it to `audit.jsonl.1` (the older ones move up
 * to `.KEEP`, the oldest is dropped) under flock of `audit.jsonl.lock`,
 * so the audit takes at most (KEEP + 1) * MAX_BYTES plus one line each. A
 * writer that opened the file before it was renamed still appends to it
 * as `.1`, so no line is lost. The control interface writes the calls it
 * refuses to a session that is not an administrator's to a file of its
 * own (ApiOps, Paths::PANEL_AUDIT_DENIED), so those calls, which anyone
 * with valid Plesk credentials can send, never rotate this one.
 */
final class PanelAudit
{
    /** The size at which the file is rotated. */
    public const MAX_BYTES = 32 * 1024 * 1024;
    /** How many rotated files are kept. */
    public const KEEP = 4;

    private string $path;
    private int $maxBytes;
    private int $keep;

    /** @var callable(): string */
    private $now;

    /**
     * @param ?callable(): string $now      the time as the contract writes it (replaceable in tests)
     * @param int                 $maxBytes the size at which the file is rotated
     * @param int                 $keep     how many rotated files are kept (at least 1)
     */
    public function __construct(string $path, ?callable $now = null, int $maxBytes = self::MAX_BYTES, int $keep = self::KEEP)
    {
        if ($maxBytes < 1 || $keep < 1) {
            throw new \InvalidArgumentException('the audit is rotated at a size of at least one byte and keeps at least one file');
        }
        $this->path = $path;
        $this->now = $now ?? static fn (): string => gmdate('Y-m-d\TH:i:s\Z');
        $this->maxBytes = $maxBytes;
        $this->keep = $keep;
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
        $this->rotate();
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
     * Renames a full file out of the way (see the class comment). The size
     * is read first without the lock, so a file that is not full costs one
     * stat; it is read again under the lock, so two writers never both
     * rotate.
     */
    private function rotate(): void
    {
        clearstatcache(true, $this->path);
        if (!self::full($this->path, $this->maxBytes)) {
            return;
        }
        $lockPath = $this->path . '.lock';
        if (is_link($lockPath)) {
            throw new RuntimeException(sprintf('%s is a symbolic link', $lockPath));
        }
        $previousUmask = umask(0077);
        try {
            $lock = @fopen($lockPath, 'a+');
        } finally {
            umask($previousUmask);
        }
        if ($lock === false) {
            throw new RuntimeException(sprintf('could not open %s', $lockPath));
        }
        try {
            $stat = fstat($lock);
            if ($stat === false || ($stat['mode'] & 0170000) !== 0100000 || !@chmod($lockPath, 0600)) {
                throw new RuntimeException(sprintf('%s is not a file this extension can write', $lockPath));
            }
            if (!flock($lock, LOCK_EX)) {
                throw new RuntimeException(sprintf('could not lock %s', $lockPath));
            }
            clearstatcache(true, $this->path);
            if (self::full($this->path, $this->maxBytes)) {
                for ($i = $this->keep - 1; $i >= 1; $i--) {
                    $from = $this->path . '.' . $i;
                    if ((file_exists($from) || is_link($from)) && !@rename($from, $this->path . '.' . ($i + 1))) {
                        throw new RuntimeException(sprintf('could not rotate %s', $from));
                    }
                }
                if (!@rename($this->path, $this->path . '.1')) {
                    throw new RuntimeException(sprintf('could not rotate %s', $this->path));
                }
            }
            flock($lock, LOCK_UN);
        } finally {
            fclose($lock);
        }
    }

    private static function full(string $path, int $maxBytes): bool
    {
        if (is_link($path) || !is_file($path)) {
            return false;
        }
        $size = @filesize($path);

        return $size !== false && $size >= $maxBytes;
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
