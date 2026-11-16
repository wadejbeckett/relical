<?php

declare(strict_types=1);

namespace Noiz\Relical;

use InvalidArgumentException;

/**
 * An SFTP destination the backups go to: host, SFTP port, user and base
 * path, validated with ConfigWriter's rules, and the known_hosts file that
 * pins its host key. It is the 0.3.0 destination of the saved settings
 * (fromInput(), pinned in Paths::KNOWN_HOSTS) or a destination record
 * (fromRecord(), pinned in its own file). It builds the argv arrays of the
 * connection checks (ssh-keyscan and an sftp probe), which root scripts run
 * without a shell; nothing here comes from a request without being
 * validated first.
 */
final class Destination
{
    private function __construct(
        public readonly string $host,
        public readonly int $port,
        public readonly string $user,
        public readonly string $path,
        public readonly string $knownHosts = Paths::KNOWN_HOSTS
    ) {
    }

    /**
     * A destination record's SFTP values (DestinationRecord::values()), with
     * the known_hosts file that pins (or will pin) its host key.
     *
     * @param array{host: string, port: int, user: string, path: string} $values
     * @throws InvalidArgumentException naming the first bad value
     */
    public static function fromRecord(array $values, string $knownHosts): self
    {
        if ($knownHosts === '' || $knownHosts[0] !== '/') {
            throw new InvalidArgumentException('the known_hosts file must be an absolute path');
        }

        return new self(
            ConfigWriter::host((string) ($values['host'] ?? ''), 'Host'),
            ConfigWriter::port($values['port'] ?? null, 'Port'),
            ConfigWriter::user((string) ($values['user'] ?? ''), 'User'),
            ConfigWriter::path((string) ($values['path'] ?? ''), 'Path'),
            $knownHosts
        );
    }

    /**
     * @param array<string, mixed> $input      Settings::configInput() (sftp_host, sftp_port, sftp_user, sftp_path)
     * @param string               $knownHosts the file that pins its key: Paths::KNOWN_HOSTS on a server
     * @throws InvalidArgumentException naming the first bad value
     */
    public static function fromInput(array $input, string $knownHosts = Paths::KNOWN_HOSTS): self
    {
        $host = trim((string) ($input['sftp_host'] ?? ''));
        if ($host === '') {
            throw new InvalidArgumentException('the Storage Box host is not set yet');
        }

        return new self(
            ConfigWriter::host($host),
            ConfigWriter::port($input['sftp_port'] ?? null),
            ConfigWriter::user(trim((string) ($input['sftp_user'] ?? ''))),
            ConfigWriter::path(trim((string) ($input['sftp_path'] ?? ''))),
            $knownHosts
        );
    }

    /** The host's name in known_hosts and ssh-keyscan output: `[host]:port`, or the bare host on port 22. */
    public function knownHostsName(): string
    {
        return $this->port === 22 ? $this->host : sprintf('[%s]:%d', $this->host, $this->port);
    }

    /** For the screens: `user@host:path (port N)`. */
    public function display(): string
    {
        return sprintf('%s@%s:%s (port %d)', $this->user, $this->host, $this->path, $this->port);
    }

    /**
     * ssh-keyscan for the host's ed25519 key only.
     *
     * @return list<string>
     */
    public function keyscanArgv(string $keyscan, int $timeout = 10): array
    {
        return [$keyscan, '-p', (string) $this->port, '-t', 'ed25519', '-T', (string) $timeout, $this->host];
    }

    /**
     * An sftp session in batch mode (commands on stdin, see probeCommands())
     * with the same key and pinned host key restic uses: it proves that the
     * key is authorised and the host key matches, over the protocol the
     * backups use. Like the backups' sftp_args it reads no ssh
     * configuration (`-F /dev/null`), so root's ~/.ssh/config cannot make
     * the probe pass where the backups would fail, or the other way round.
     *
     * @return list<string>
     */
    public function sftpProbeArgv(string $sftp, int $connectTimeout = 10): array
    {
        return [
            $sftp, '-F', '/dev/null', '-b', '-', '-P', (string) $this->port,
            '-i', Paths::SSH_KEY,
            '-o', 'IdentitiesOnly=yes',
            '-o', 'UserKnownHostsFile=' . $this->knownHosts,
            '-o', 'StrictHostKeyChecking=yes',
            '-o', 'BatchMode=yes',
            '-o', 'ConnectTimeout=' . $connectTimeout,
            $this->user . '@' . $this->host,
        ];
    }

    /**
     * What the probe asks the server, none of which changes anything: where
     * it is, then a listing of the backup path. The `-` lets the session go
     * on when the path is missing (restic creates it on the first backup);
     * probe.php reads that from stderr (pathMissing()). The path passed
     * ConfigWriter::path (letters, digits, "_", ".", "/", "-"), so it needs
     * no quoting inside sftp's batch syntax; it is quoted anyway.
     */
    public function probeCommands(): string
    {
        return "pwd\n-ls \"" . $this->path . "\"\n";
    }

    /**
     * The parts of the backup path in turn as the write test makes them,
     * from the session's start folder (the user's home for a relative
     * path, as restic's sftp: base): "/a", "/a/b" or "a", "a/b".
     *
     * @return list<string>
     */
    public function folderParts(): array
    {
        $out = [];
        $at = str_starts_with($this->path, '/') ? '/' : '';
        foreach (array_values(array_filter(explode('/', $this->path), 'strlen')) as $part) {
            $at = $at === '' || $at === '/' ? $at . $part : $at . '/' . $part;
            $out[] = $at;
        }

        return $out;
    }

    /**
     * The first session of the write test (DestinationWriteTest), none of
     * which changes anything: whether the one test file is there (ls of
     * its full path, which lists that name or nothing, never the folder),
     * then into the backup path part by part with cd ("/" first for a full
     * path). Without a leading "-" the session stops at the first part
     * that is not there, so the last command echoed names it.
     */
    public function writeTestLookCommands(string $name): string
    {
        $commands = '-ls "' . $this->testFile($name) . "\"\n";
        if (str_starts_with($this->path, '/')) {
            $commands .= "cd \"/\"\n";
        }
        foreach (array_filter(explode('/', $this->path), 'strlen') as $part) {
            $commands .= 'cd "' . $part . "\"\n";
        }

        return $commands;
    }

    /**
     * The second session of the write test: mkdir of each part in $make
     * (folderParts() not there yet), the put of the local file $sent to the
     * test file, the get of it back to $received, and the removal of the
     * test file as the last command. put and get carry a "-", so the
     * removal runs once the put has started, even when the put stopped part
     * way; a mkdir that fails stops the session before anything is written.
     *
     * @param list<string> $make
     */
    public function writeTestCommands(array $make, string $sent, string $received, string $name): string
    {
        foreach ([$sent, $received] as $local) {
            if (!str_starts_with($local, '/') || preg_match('/["\\\\\x00-\x1f\x7f]/', $local) === 1) {
                throw new InvalidArgumentException('a local file of the test must be a full path without quotes or control characters');
            }
        }
        $commands = '';
        foreach ($make as $part) {
            if (!in_array($part, $this->folderParts(), true)) {
                throw new InvalidArgumentException('only a part of the backup path is made');
            }
            $commands .= 'mkdir "' . $part . "\"\n";
        }
        $file = $this->testFile($name);

        return $commands
            . '-put "' . $sent . '" "' . $file . "\"\n"
            . '-get "' . $file . '" "' . $received . "\"\n"
            . 'rm "' . $file . "\"\n";
    }

    /** The test file in the backup path; only a name DestinationWriteTest::NAME allows. */
    private function testFile(string $name): string
    {
        if (preg_match(DestinationWriteTest::NAME, $name) !== 1) {
            throw new InvalidArgumentException('the test file must be named .relical-test- and 16 hex characters');
        }

        return ($this->path === '/' ? '' : $this->path) . '/' . $name;
    }

    /** Whether sftp's stderr from probeCommands() says the backup path does not exist. */
    public function pathMissing(string $stderr): bool
    {
        return preg_match('/^Can\'t ls: .*not found/mi', $stderr) === 1
            || stripos($stderr, 'No such file or directory') !== false;
    }
}
