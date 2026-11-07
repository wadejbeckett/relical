<?php

declare(strict_types=1);

/**
 * Prints the usage document the core wrote (contract 4.5), as root:
 *
 *     plesk bin extension --exec relical usage.php [<subscription id> [<domain id>]]
 *
 * for the whole server, one subscription (its domains, its subscription
 * entry and the archives it held last) or one domain of it, filtered as
 * the control interface's `usage` filters it (UsageDocument). Every
 * argument is a Plesk id, so this script takes no free text and does not
 * decode RootArgs. Exit 2 when the arguments are refused, 1 when there is
 * no document or it cannot be read.
 */

use Noiz\Relical\Command;
use Noiz\Relical\Paths;
use Noiz\Relical\ScriptIO;
use Noiz\Relical\UsageDocument;

// Plesk SDK and module context: see the note in cli.php.
if (class_exists('pm_Loader')) {
    pm_Loader::registerAutoload();
}
if (class_exists('pm_Context')) {
    pm_Context::init('relical');
}

require_once __DIR__ . '/../library/autoload.php';

try {
    $args = Command::scriptArgs('usage.php', array_slice($argv, 1));
} catch (InvalidArgumentException $e) {
    ScriptIO::fail('refused: ' . $e->getMessage(), 2);
}
ScriptIO::requireRoot('usage.php');

try {
    $usage = UsageDocument::load(Paths::USAGE);
} catch (Throwable $e) {
    ScriptIO::fail('usage: ' . $e->getMessage());
}
if ($usage === null) {
    ScriptIO::fail(sprintf('usage: the core has not written %s yet (it does after every archive and backup run)', Paths::USAGE));
}
ScriptIO::ok($usage->filtered($args[0] ?? null, $args[1] ?? null));
