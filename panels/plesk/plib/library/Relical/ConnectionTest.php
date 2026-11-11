<?php

declare(strict_types=1);

namespace Noiz\Relical;

/**
 * The connection test of a destination the way restic will use it: an sftp
 * session with the extension's key and only the host key pinned in the
 * destination's known_hosts file, which asks for the current directory,
 * lists the backup path and changes nothing (Destination::probeCommands()).
 * probe.php runs it for the 0.3.0 destination or a destination record, and
 * destinations.php for the values of a form before anything is stored.
 */
final class ConnectionTest
{
    /** How long the sftp session may take, in seconds. */
    public const TIMEOUT = 20;

    /**
     * @param string $sftp   the sftp binary
     * @param string $sshKey the extension's private key (Paths::SSH_KEY)
     * @param callable(list<string>, float, string): array{code: int, stdout: string, stderr: string, timed_out: bool} $capture Process::capture
     * @return array{ok: bool, message: string}
     */
    public static function run(Destination $destination, string $sftp, string $sshKey, callable $capture): array
    {
        if (!is_file($destination->knownHosts)) {
            return ['ok' => false, 'message' => 'No host key is pinned yet: check the connection and trust the host key first.'];
        }
        if (!is_file($sshKey)) {
            return ['ok' => false, 'message' => sprintf('%s is missing; run the installer again.', $sshKey)];
        }
        $result = $capture($destination->sftpProbeArgv($sftp, 10), (float) self::TIMEOUT, $destination->probeCommands());

        if ($result['timed_out']) {
            return ['ok' => false, 'message' => sprintf('No answer from %s within %d seconds.', $destination->knownHostsName(), self::TIMEOUT)];
        }
        if ($result['code'] === 0) {
            $message = sprintf('Connected to %s with the extension key and the pinned host key.', $destination->display());
            if ($destination->pathMissing($result['stderr'])) {
                $message .= sprintf(' The path %s does not exist yet; the first backup creates it.', $destination->path);
            }

            return ['ok' => true, 'message' => $message];
        }
        // sftp's own words (authentication refused, host key changed, ...), last lines only.
        $lines = array_slice(array_values(array_filter(array_map('trim', explode("\n", $result['stderr'])), 'strlen')), -3);
        $detail = substr((string) preg_replace('/[^\x20-\x7e]/', '?', implode(' ', $lines)), 0, 500);

        return ['ok' => false, 'message' => sprintf('The connection to %s failed (exit %d)%s', $destination->display(), $result['code'], $detail !== '' ? ': ' . $detail : '.')];
    }
}
