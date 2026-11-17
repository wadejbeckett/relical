<?php

declare(strict_types=1);

/**
 * The live count behind Add a job (SCREENS-4 3b, 3c), for jobs/coverage:
 *
 *     relical-root coverage.php count <kind> [flags]
 *     relical-root coverage.php list <kind> [flags]
 *     relical-root coverage.php choices plans|clients|subscriptions [flags]
 *     relical-root coverage.php choices except <kind> [flags]
 *
 * <kind> is a Subscriptions choice (server, switched_on, plans, clients,
 * subscriptions); the flags --plan, --client, --subscription and
 * --except each take one GUID in lower case and may be given any number
 * of times (Command::coverageArgs()). Every argument is printable ASCII
 * by its pattern.
 *
 * Plesk is read once (CoverageRead: the batched webspace get with the
 * switch, the plan reads and the owners' reads; choices of service plans
 * and of customers or resellers read only Plesk's lists). It prints
 * the answer CoverageRead works out, as JSON, exit 0. Nothing is
 * written, locked or run. Exit 2 when the arguments are refused
 * ("refused: ..."), 1 when Plesk could not be read ("the subscriptions
 * could not be read from Plesk: ...").
 */

use Noiz\Relical\Command;
use Noiz\Relical\CoverageRead;
use Noiz\Relical\RootArgs;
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
    $args = Command::coverageArgs(Command::scriptArgs('coverage.php', RootArgs::decode(array_slice($argv, 1))));
} catch (InvalidArgumentException $e) {
    ScriptIO::fail('refused: ' . $e->getMessage(), 2);
}
ScriptIO::requireRoot('coverage.php');

try {
    $answer = CoverageRead::answer($args, CoverageRead::fromPlesk());
} catch (Throwable $e) {
    ScriptIO::fail('the subscriptions could not be read from Plesk: ' . trim($e->getMessage()), 1);
}
ScriptIO::ok($answer);
