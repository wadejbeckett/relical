<?php

declare(strict_types=1);

namespace Noiz\Relical;

/**
 * "Upload now" of the key escrow on the settings page: what the POST
 * shows. Nothing starts without an escrow recipient; otherwise
 * escrow-run.php starts the upload in the background and must say so
 * (`{"started": ...}`), so a failed or silent start is never shown as a
 * started upload.
 */
final class EscrowUpload
{
    /**
     * @param int $recipients the escrow recipients set in the settings
     * @param callable(string, list<string>): array{code: int, data: ?array<mixed>, stdout: string, stderr: string, timed_out: bool} $run RootScripts::run()
     * @return array{level: string, message: string} the status message to add
     */
    public static function now(int $recipients, callable $run): array
    {
        if ($recipients === 0) {
            return ['level' => 'error', 'message' => 'Key escrow is not configured: add at least one escrow recipient in the email archiving settings first.'];
        }
        $result = $run('escrow-run.php', []);
        if ($result['code'] !== 0 || $result['timed_out']) {
            return ['level' => 'error', 'message' => 'Upload now: ' . RootScripts::error($result)];
        }
        if (!is_string($result['data']['started'] ?? null)) {
            return ['level' => 'error', 'message' => 'Upload now: escrow-run.php did not say the upload started'];
        }

        return ['level' => 'info', 'message' => 'The key escrow upload has started in the background. The settings page shows the result when it has finished.'];
    }
}
