<?php

declare(strict_types=1);

/**
 * Asks the core about archives for the archive screens (ArchiveRead):
 *
 *     plesk bin extension --exec relical archive-read.php status <subscription> <domain>
 *     plesk bin extension --exec relical archive-read.php points <subscription> <domain> <mailbox number>
 *     plesk bin extension --exec relical archive-read.php list
 *     plesk bin extension --exec relical archive-read.php held-status <archive id>
 *     plesk bin extension --exec relical archive-read.php domains <subscription id> <subscription>
 *     plesk bin extension --exec relical archive-read.php usage
 *
 * Answers are cached for RestoreStore::CACHE_TTL seconds per subscription
 * (the held list server-wide), only after the core's answer showed the
 * domain's archive under that subscription; archive-job.php,
 * restore-run.php and cache-clear.php forget them early. Prints the core's
 * JSON as cli.php would, with its exit code; `domains` prints only the
 * archived domains of that one subscription, from the usage document.
 * `list`, `held-status` and `usage` are the administrator's archives
 * page's reads (held archives have no live subscription); the customer
 * screens never ask them.
 *
 * Every argument is an identifier with an ASCII pattern, so this script
 * takes no free text and does not decode RootArgs.
 */

use Noiz\Relical\ArchiveRead;
use Noiz\Relical\Command;
use Noiz\Relical\Process;
use Noiz\Relical\RestoreStore;
use Noiz\Relical\ScriptIO;

// Plesk SDK and module context: see the note in cli.php.
if (class_exists('pm_Loader')) {
    pm_Loader::registerAutoload();
}
if (class_exists('pm_Context')) {
    pm_Context::init('relical');
}

require_once __DIR__ . '/../library/autoload.php';

try {
    $args = Command::scriptArgs('archive-read.php', array_slice($argv, 1));
    $read = ArchiveRead::parseArgs($args);
} catch (InvalidArgumentException $e) {
    ScriptIO::fail('refused: ' . $e->getMessage(), 2);
}
ScriptIO::requireRoot('archive-read.php');

try {
    $answer = ArchiveRead::answer(
        RestoreStore::fromPlesk(),
        $read,
        static fn (array $cli, float $timeout): array => Process::capture(Command::parse($cli)->argv(), $timeout),
        time()
    );
} catch (Throwable $e) {
    $message = $e->getMessage();
    ScriptIO::fail(in_array($message, [ArchiveRead::BUSY, ArchiveRead::SERVER_BUSY], true) ? $message : 'archive-read: ' . $message);
}

fwrite(STDERR, $answer['stderr']);
echo $answer['stdout'];
exit($answer['code']);
