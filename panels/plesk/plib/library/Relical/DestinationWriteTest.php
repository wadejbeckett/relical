<?php

declare(strict_types=1);

namespace Noiz\Relical;

use InvalidArgumentException;
use RuntimeException;

/**
 * The connection test of a destination record (rule 30 of the working
 * model; SCREENS-3 4d): it writes one file of its own under a name nobody
 * has (.relical-test- and 16 random hex characters), reads it back,
 * compares it byte for byte and removes that one file. It makes the folder
 * when it is missing, refuses when a file of that name is there, and
 * lists, changes and removes nothing else: the folder holds the
 * destination's repositories.
 *
 * - SFTP: two sftp sessions in batch mode with the extension's key and
 *   only the host key pinned for the test (Destination::sftpProbeArgv()).
 *   The first changes nothing: it asks for the one test file by its full
 *   path and then goes into the folder part by part with cd, stopping at
 *   the first part that is not there. The second makes the missing parts,
 *   puts the file, gets it back and removes it; the removal is the last
 *   command and runs whatever the put and the get did, so a put that
 *   stops part way leaves nothing behind.
 * - A folder on this server, as root: the path rule (FolderPath) first,
 *   lexical and on disk; each missing part made 0700; the rule on disk
 *   again; the file opened with "x", which fails when any file or link of
 *   that name is there; written, closed, read back and compared, and that
 *   one path unlinked once it was opened, whatever happened after.
 *
 * Every answer is {ok, message} with the sheet's sentence and its final
 * full stop.
 */
final class DestinationWriteTest
{
    /** How long one sftp session may take, in seconds (ConnectionTest's limit). */
    public const TIMEOUT = ConnectionTest::TIMEOUT;

    /** The test file's name: the prefix and 16 random hex characters. */
    public const PREFIX = '.relical-test-';
    public const NAME = '/^\.relical-test-[0-9a-f]{16}$/D';

    public const OK_SFTP = 'Relical wrote, read back and removed a test file in %s on %s.';
    public const OK_SFTP_MADE = 'Relical created the folder %s on %s, then wrote, read back and removed a test file in it.';
    public const OK_FOLDER = 'Relical wrote, read back and removed a test file in %s.';
    public const OK_FOLDER_MADE = 'Relical created the folder %s, then wrote, read back and removed a test file in it.';
    public const NOT_CHECKED = 'The host key is not checked yet. Press Check host key, compare the key with the one the backup server shows, then test again.';
    public const NO_ANSWER = 'No answer from %s on port %d within %d seconds. Check the host name and the port, and that the backup server lets this server in, then test again.';
    public const KEY_REFUSED = 'The backup server refused this server\'s key. Add the key above to .ssh/authorized_keys of the user %s, then test again.';
    public const HOST_KEY_CHANGED = 'The backup server offered another host key than the one checked. Press Check host key and compare the new key with the one the backup server shows, then test again.';
    public const NOT_MADE = 'Relical could not create the folder %s on %s: %s. Create it on the backup server, or choose a folder the user %s may write to, then test again.';
    public const WRITE_REFUSED = 'Relical could not write a test file in %s on %s: %s. Let the user %s write to that folder, or choose another folder, then test again.';
    public const NAME_TAKEN = 'A file named %s is already in %s on %s. Relical left it as it is and wrote nothing. Test again: the next test uses another name.';
    public const DIFFERS = 'The test file read back from %s on %s differs from the one written, so this destination cannot hold backups safely. Relical removed its test file.';
    public const NOT_REMOVED = 'Relical wrote and read back a test file in %s on %s, but could not remove it: %s. Remove the file %s on the backup server, then test again.';
    public const OTHER = 'The connection to %s@%s:%s (port %d) failed (exit %d)%s. Check the values above, then test again.';
    public const FOLDER_NOT_MADE = 'Relical could not create the folder %s: %s. Check that the disk is mounted and writable, then test again.';
    public const FOLDER_NOT_WRITTEN = 'Relical could not write a test file in %s: %s. Check that the disk is mounted and writable, then test again.';
    public const FOLDER_NAME_TAKEN = 'A file named %s is already in %s. Relical left it as it is and wrote nothing. Test again: the next test uses another name.';
    public const FOLDER_DIFFERS = 'The test file read back from %s differs from the one written, so this destination cannot hold backups safely. Relical removed its test file.';
    public const FOLDER_NOT_REMOVED = 'Relical wrote and read back a test file in %s, but could not remove it: %s. Remove the file %s from that folder, then test again.';

    private FolderPath $rule;
    private string $scratchDir;
    /** @var callable(list<string>, float, string): array{code: int, stdout: string, stderr: string, timed_out: bool} */
    private $capture;
    /** @var callable(): string */
    private $sftp;
    private string $sshKey;
    /** @var callable(int): string */
    private $random;
    /** @var callable(resource, string): (int|false) */
    private $write;
    /** @var callable(string): (array<int|string, int>|false) */
    private $lstat;

    /**
     * @param FolderPath                    $rule       the path rule of a folder on this server
     * @param string                        $scratchDir where the local copies of an SFTP test go (DestinationStore::sshDir())
     * @param callable(list<string>, float, string): array{code: int, stdout: string, stderr: string, timed_out: bool} $capture Process::capture
     * @param callable(): string            $sftp       the sftp binary, found when an SFTP test runs
     * @param string                        $sshKey     the extension's private key (Paths::SSH_KEY)
     * @param ?callable(int): string        $random     random_bytes()
     * @param ?callable(resource, string): (int|false) $write fwrite()
     * @param ?callable(string): (array<int|string, int>|false) $lstat lstat(), of the test file once it is opened
     */
    public function __construct(FolderPath $rule, string $scratchDir, callable $capture, callable $sftp, string $sshKey, ?callable $random = null, ?callable $write = null, ?callable $lstat = null)
    {
        $this->rule = $rule;
        $this->scratchDir = rtrim($scratchDir, '/');
        $this->capture = $capture;
        $this->sftp = $sftp;
        $this->sshKey = $sshKey;
        $this->random = $random ?? static fn (int $n): string => random_bytes($n);
        $this->write = $write ?? static fn ($handle, string $content): int|false => fwrite($handle, $content);
        $this->lstat = $lstat ?? static fn (string $path): array|false => @lstat($path);
    }

    /** On a server: the server's folders, sftp and the extension's key; local copies beside the known_hosts files. */
    public static function fromPlesk(string $scratchDir): self
    {
        return new self(
            FolderPath::fromPlesk(),
            $scratchDir,
            [Process::class, 'capture'],
            static fn (): string => Installer::findTool(new LocalProbe(), Paths::SFTP),
            Paths::SSH_KEY
        );
    }

    // ----- SFTP -----

    /**
     * The write test of an SFTP destination whose known_hosts file holds
     * only the host key to trust.
     *
     * @return array{ok: bool, message: string}
     */
    public function sftp(Destination $destination): array
    {
        if (!is_file($destination->knownHosts)) {
            return self::failed(self::NOT_CHECKED);
        }
        if (!is_file($this->sshKey)) {
            return self::failed(sprintf('%s is missing; run the installer again.', $this->sshKey));
        }
        $name = $this->name();
        $look = $this->session($destination, $destination->writeTestLookCommands($name));
        if ($look['timed_out']) {
            return self::failed(sprintf(self::NO_ANSWER, $destination->host, $destination->port, self::TIMEOUT));
        }
        $echoed = self::echoed($look['stdout']);
        if ($echoed === []) {
            return $this->connectionFailed($destination, $look);
        }
        if (preg_match('/^Can\'t ls: "[^"]*\/' . preg_quote($name, '/') . '" not found$/m', $look['stderr']) !== 1) {
            // The ls found the name, or could not say that it is not there.
            return self::failed(sprintf(self::NAME_TAKEN, $name, $destination->path, $destination->host));
        }
        $missing = [];
        if ($look['code'] !== 0) {
            $missing = self::missingParts($destination, $echoed);
            if ($missing === null) {
                return $this->connectionFailed($destination, $look);
            }
        }

        $sent = $this->scratchPath($name, 'sent');
        $received = $this->scratchPath($name, 'received');
        $content = $this->content($name);
        try {
            self::writeScratch($sent, $content);
            $run = $this->session($destination, $destination->writeTestCommands($missing, $sent, $received, $name));
            clearstatcache(true, $received);
            $back = is_file($received) ? file_get_contents($received) : false;

            return $this->outcome($destination, $name, $missing !== [], $run, $content, is_string($back) ? $back : null);
        } finally {
            @unlink($sent);
            @unlink($received);
        }
    }

    /**
     * What the second session's output says.
     *
     * @param array{code: int, stdout: string, stderr: string, timed_out: bool} $run
     * @return array{ok: bool, message: string}
     */
    private function outcome(Destination $d, string $name, bool $made, array $run, string $sent, ?string $back): array
    {
        $echoed = self::echoed($run['stdout']);
        $putStarted = $echoed !== [] && preg_grep('/^-put /', $echoed) !== [];
        if ($run['timed_out']) {
            return $putStarted
                ? self::failed(sprintf(self::NOT_REMOVED, $d->path, $d->host, sprintf('no answer within %d seconds', self::TIMEOUT), $name))
                : self::failed(sprintf(self::NO_ANSWER, $d->host, $d->port, self::TIMEOUT));
        }
        if ($echoed === []) {
            return $this->connectionFailed($d, $run);
        }
        $errors = self::lines($run['stderr']);
        $last = (string) end($echoed);
        if ($run['code'] !== 0) {
            $reason = self::reason($errors === [] ? '' : $errors[count($errors) - 1]);
            if (str_starts_with($last, 'mkdir ')) {
                return self::failed(sprintf(self::NOT_MADE, $d->path, $d->host, $reason, $d->user));
            }
            if (str_starts_with($last, 'rm ')) {
                if (str_contains($reason, 'no such file') && count($errors) >= 2) {
                    // Nothing of the file is left: the put never made it.
                    return self::failed(sprintf(self::WRITE_REFUSED, $d->path, $d->host, self::putReason($errors, 2), $d->user));
                }

                return self::failed(sprintf(self::NOT_REMOVED, $d->path, $d->host, $reason, $name));
            }
            if ($putStarted) {
                return self::failed(sprintf(self::NOT_REMOVED, $d->path, $d->host, $reason, $name));
            }

            return $this->connectionFailed($d, $run);
        }
        if (!str_starts_with($last, 'rm ')) {
            return $this->connectionFailed($d, $run);
        }
        // The removal ran and worked: nothing of the test is left.
        if ($back === $sent) {
            return ['ok' => true, 'message' => $made ? sprintf(self::OK_SFTP_MADE, $d->path, $d->host) : sprintf(self::OK_SFTP, $d->path, $d->host)];
        }
        if ($errors !== [] && $back !== null && strlen($back) < strlen($sent) && str_starts_with($sent, $back)) {
            // The put stopped part way (a full disk or quota); its part was removed.
            return self::failed(sprintf(self::WRITE_REFUSED, $d->path, $d->host, self::putReason($errors, 0), $d->user));
        }

        return self::failed(sprintf(self::DIFFERS, $d->path, $d->host));
    }

    /**
     * Why the put failed, from the put's own error line: the first line of
     * sftp's put errors ("dest open \"...\"" when the file could not be
     * made, "Couldn't write to remote file" when it stopped part way). The
     * first line on stderr may be the backup server's banner, so without
     * such a line the reason is taken from the line before the $after
     * error lines of the commands that followed the put (the get and the
     * rm).
     *
     * @param list<string> $errors
     */
    private static function putReason(array $errors, int $after): string
    {
        foreach ($errors as $line) {
            if (str_starts_with($line, 'dest open "') || str_starts_with($line, 'Couldn\'t write to remote file')) {
                return self::reason($line);
            }
        }

        return self::reason($errors[max(0, count($errors) - 1 - $after)] ?? '');
    }

    /**
     * A session that ran no command, or stopped where no command explains
     * it: the key refused, the host key changed, or sftp's own words.
     *
     * @param array{code: int, stdout: string, stderr: string, timed_out: bool} $run
     * @return array{ok: bool, message: string}
     */
    private function connectionFailed(Destination $d, array $run): array
    {
        if (str_contains($run['stderr'], 'Permission denied (publickey')) {
            return self::failed(sprintf(self::KEY_REFUSED, $d->user));
        }
        if (str_contains($run['stderr'], 'Host key verification failed') || str_contains($run['stderr'], 'REMOTE HOST IDENTIFICATION HAS CHANGED')) {
            return self::failed(self::HOST_KEY_CHANGED);
        }
        $lines = array_slice(self::lines($run['stderr']), -3);
        $detail = rtrim(substr((string) preg_replace('/[^\x20-\x7e]/', '?', implode(' ', $lines)), 0, 500), '. ');

        return self::failed(sprintf(self::OTHER, $d->user, $d->host, $d->path, $d->port, $run['code'], $detail !== '' ? ': ' . $detail : ''));
    }

    /**
     * The parts of the folder still to make, from the first session's cd
     * commands: the session stops at the first cd that fails, which is
     * the last command it echoed. Null when the session did not stop at a
     * cd of the folder.
     *
     * @param list<string> $echoed
     * @return ?list<string>
     */
    private static function missingParts(Destination $d, array $echoed): ?array
    {
        $cds = array_values(preg_grep('/^cd "/', $echoed) ?: []);
        if ($cds === [] || !str_starts_with((string) end($echoed), 'cd "')) {
            return null;
        }
        $parts = $d->folderParts();
        $failed = count($cds) - 1 - (str_starts_with($d->path, '/') ? 1 : 0);
        if ($failed < 0 || $failed >= count($parts)) {
            return null;
        }

        return array_slice($parts, $failed);
    }

    /**
     * @return array{code: int, stdout: string, stderr: string, timed_out: bool}
     */
    private function session(Destination $destination, string $commands): array
    {
        $result = ($this->capture)($destination->sftpProbeArgv(($this->sftp)(), 10), (float) self::TIMEOUT, $commands);
        if (!is_int($result['code'] ?? null) || !is_string($result['stdout'] ?? null) || !is_string($result['stderr'] ?? null) || !is_bool($result['timed_out'] ?? null)) {
            throw new RuntimeException('sftp gave no answer');
        }
        // sftp ends its error lines with "\r\n".
        $result['stdout'] = str_replace("\r", '', $result['stdout']);
        $result['stderr'] = str_replace("\r", '', $result['stderr']);

        return $result;
    }

    /**
     * The commands sftp echoed in batch mode ("sftp> <command>"), as sent.
     *
     * @return list<string>
     */
    private static function echoed(string $stdout): array
    {
        $out = [];
        foreach (preg_split('/\R/', $stdout) ?: [] as $line) {
            if (str_starts_with($line, 'sftp> ')) {
                $out[] = substr($line, 6);
            }
        }

        return $out;
    }

    /** @return list<string> the lines of $text that are not empty, trimmed */
    private static function lines(string $text): array
    {
        return array_values(array_filter(array_map('trim', preg_split('/\R/', $text) ?: []), 'strlen'));
    }

    /** The system's short reason in an error line: what follows its last ": ", in lower case, printable. */
    private static function reason(string $line): string
    {
        $at = strrpos($line, ': ');
        $reason = strtolower(trim(rtrim($at === false ? $line : substr($line, $at + 2), '. ')));
        $reason = substr((string) preg_replace('/[^\x20-\x7e]/', '?', $reason), 0, 200);

        return $reason !== '' ? $reason : 'no reason given';
    }

    /** A local copy for the test, beside the known_hosts files. */
    private function scratchPath(string $name, string $what): string
    {
        return $this->scratchDir . '/' . $name . '.' . $what;
    }

    /** Writes a local copy as a new file of mode 0600. */
    private static function writeScratch(string $path, string $content): void
    {
        $handle = @fopen($path, 'x');
        if ($handle === false) {
            throw new RuntimeException(sprintf('could not make the temporary file %s', $path));
        }
        try {
            @chmod($path, 0600);
            if (@fwrite($handle, $content) !== strlen($content)) {
                throw new RuntimeException(sprintf('could not write the temporary file %s', $path));
            }
        } finally {
            fclose($handle);
        }
    }

    // ----- a folder on this server -----

    /**
     * The write test of a folder on this server, as root.
     *
     * @return array{ok: bool, message: string}
     */
    public function folder(string $path): array
    {
        try {
            $path = $this->rule->check($path);
        } catch (InvalidArgumentException $e) {
            return self::failed($e->getMessage() . '.');
        }
        $made = false;
        foreach (self::prefixes($path) as $part) {
            clearstatcache(true, $part);
            if (is_dir($part)) {
                continue;
            }
            if (file_exists($part) || is_link($part)) {
                return self::failed(sprintf(self::FOLDER_NOT_MADE, $path, 'not a directory'));
            }
            error_clear_last();
            if (!@mkdir($part, 0700)) {
                return self::failed(sprintf(self::FOLDER_NOT_MADE, $path, self::lastError()));
            }
            @chmod($part, 0700);
            $made = true;
        }
        try {
            $this->rule->check($path);
        } catch (InvalidArgumentException $e) {
            return self::failed($e->getMessage() . '.');
        }

        $name = $this->name();
        $file = $path . '/' . $name;
        $content = $this->content($name);
        // PHP's fopen() with "x" follows a symbolic link that points
        // nowhere and makes the file it names, so a link of the name is
        // looked for first (lstat), and the file opened must be that path
        // itself after (device and inode), or it is left as it is.
        clearstatcache(true, $file);
        if (is_link($file) || file_exists($file)) {
            return self::failed(sprintf(self::FOLDER_NAME_TAKEN, $name, $path));
        }
        error_clear_last();
        $handle = @fopen($file, 'x');
        if ($handle === false) {
            clearstatcache(true, $file);
            if (file_exists($file) || is_link($file)) {
                return self::failed(sprintf(self::FOLDER_NAME_TAKEN, $name, $path));
            }

            return self::failed(sprintf(self::FOLDER_NOT_WRITTEN, $path, self::lastError()));
        }
        clearstatcache(true, $file);
        $opened = fstat($handle);
        $there = ($this->lstat)($file);
        if ($opened === false || $there === false || ($there['mode'] & 0170000) !== 0100000
            || $opened['dev'] !== $there['dev'] || $opened['ino'] !== $there['ino']) {
            fclose($handle);

            return self::failed(sprintf(self::FOLDER_NAME_TAKEN, $name, $path));
        }
        // From here the one path $file is ours: it is unlinked whatever happens.
        $result = self::failed(sprintf(self::FOLDER_NOT_WRITTEN, $path, 'the test stopped'));
        try {
            error_clear_last();
            $written = ($this->write)($handle, $content);
            $closed = @fclose($handle);
            $handle = null;
            if ($written !== strlen($content) || !$closed) {
                $result = self::failed(sprintf(self::FOLDER_NOT_WRITTEN, $path, self::lastError('the file was not written whole')));
            } else {
                $back = @file_get_contents($file);
                $result = $back === $content
                    ? ['ok' => true, 'message' => sprintf($made ? self::OK_FOLDER_MADE : self::OK_FOLDER, $path)]
                    : self::failed(sprintf(self::FOLDER_DIFFERS, $path));
            }
        } finally {
            if (is_resource($handle)) {
                @fclose($handle);
            }
            error_clear_last();
            if (!@unlink($file)) {
                $result = self::failed(sprintf(self::FOLDER_NOT_REMOVED, $path, self::lastError(), $name));
            }
        }

        return $result;
    }

    /**
     * Each folder from the top down to $path: "/a", "/a/b", ...
     *
     * @return list<string>
     */
    private static function prefixes(string $path): array
    {
        $out = [];
        $at = '';
        foreach (array_filter(explode('/', $path), 'strlen') as $part) {
            $at .= '/' . $part;
            $out[] = $at;
        }

        return $out;
    }

    /** PHP's last error as a short reason. */
    private static function lastError(string $otherwise = 'no reason given'): string
    {
        $message = error_get_last()['message'] ?? '';

        return $message === '' ? $otherwise : self::reason($message);
    }

    // ----- shared -----

    /** A name nobody has: the prefix and 16 random hex characters. */
    private function name(): string
    {
        $name = self::PREFIX . bin2hex(($this->random)(8));
        if (preg_match(self::NAME, $name) !== 1) {
            throw new RuntimeException('no random bytes for the test file');
        }

        return $name;
    }

    /** The test file's content: its name and 32 random bytes in hex, so no other file compares equal. */
    private function content(string $name): string
    {
        return sprintf("Relical connection test file %s\n%s\n", $name, bin2hex(($this->random)(32)));
    }

    /** @return array{ok: bool, message: string} */
    private static function failed(string $message): array
    {
        return ['ok' => false, 'message' => $message];
    }
}
