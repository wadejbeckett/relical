<?php

declare(strict_types=1);

/**
 * The control interface's operations (contract 7b), as root:
 *
 *     relical-root control.php --call <json>
 *     plesk bin extension --exec relical control.php <op> [--subscription-id N] [--subscription-name D]
 *                                                       [--domain-id N] [--domain-name D] [--request-id R]
 *
 * The first is how the ApiRpc hook hands over a call exactly as Plesk gave
 * it (ApiCall); the second runs an operation on this server's command line,
 * each value checked against its pattern before root is asked. Every
 * argument is ASCII by its pattern: this script takes no free text and
 * does not decode RootArgs.
 *
 * ApiOps answers and audits the call. Prints the answer (the JSON inside
 * `<json>`, contract 7b.2) and exits 0 when it is `"ok": true`, 1 when it
 * is an error answer; exits 3 when the caller is not a Plesk administrator
 * (the hook answers Plesk's 1006), 2 when the arguments are refused, 1 with
 * {"error": ...} when nothing could be answered (not even audited).
 */

use Noiz\Relical\ApiCall;
use Noiz\Relical\ApiOps;
use Noiz\Relical\Command;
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
    $call = ApiCall::fromArgs(Command::scriptArgs('control.php', array_slice($argv, 1)));
} catch (InvalidArgumentException $e) {
    ScriptIO::fail('refused: ' . $e->getMessage(), 2);
}
ScriptIO::requireRoot('control.php');

try {
    $out = ApiOps::fromPlesk()->handle($call);
} catch (Throwable $e) {
    ScriptIO::fail('control: ' . $e->getMessage());
}
if ($out['code'] === ApiOps::EXIT_DENIED || $out['answer'] === null) {
    ScriptIO::fail('permission denied: the caller is not a Plesk administrator', ApiOps::EXIT_DENIED);
}
$answer = $out['answer'];

// The hook submits the Action Log event of a call it handed over; a call
// on the command line submits its own.
$event = $call->isLocal() ? ApiOps::actionLogEvent($call->responseKey(), $answer) : null;
if ($event !== null && class_exists('pm_ActionLog')) {
    try {
        pm_ActionLog::submit($event['event'], $event['object_id'], $event['old'], $event['new']);
    } catch (Throwable $e) {
        fwrite(STDERR, 'control: the change is made and audited, but Plesk\'s Action Log refused it: ' . $e->getMessage() . "\n");
    }
}

echo json_encode($answer, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE), "\n";
exit($answer['ok'] === true ? 0 : 1);
