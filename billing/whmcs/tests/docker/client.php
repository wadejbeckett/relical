<?php

// SPDX-License-Identifier: GPL-3.0-or-later

/*
 * The WHMCS side of the Docker Plesk test (plan D7, level 5; task W23).
 *
 * Makes one control call to Relical for Plesk exactly as the module makes
 * it: through the module's own ControlClient over its own CurlTransport,
 * certificate verification on and the panel's certificate pinned, the key
 * sent as the KEY header and nothing else. The key is read from a file, so
 * it is never on a command line.
 *
 *   php client.php --host <address> --key-file <file> --pin <sha256 hex>
 *       --log <file> --op <operation> [--subscription-id <id>]
 *       [--subscription-name <name>] [--domain-id <id>] [--domain-name <name>]
 *       [--addon <addon id>] [--fixture <name>]
 *
 * Prints one JSON object:
 *   {"ok": true, "result": <the typed result's public fields>, "answer": <the
 *    answer as decoded>, "shape": ..., "replace_vars_hold_key": bool}
 *   {"ok": false, "error": {"class", "message", "code", "plesk_code"},
 *    "answer": <the refusal as decoded, when there was one>, "shape": ...,
 *    "replace_vars_hold_key": bool}
 * A refusal is a result of the call, not a failure of this script: the exit
 * code is 0 whenever the call was made, 2 when the arguments are wrong.
 *
 * --fixture names a file of panels/plesk/tests/fixtures/contract/api/
 * (without .json), read in place. "shape" then lists the fields of the
 * real answer the fixture's response never has ("extra"), the fields the
 * fixture always has that the real answer lacks ("missing"), each only
 * where both answers have the object that would hold it, and the values
 * whose JSON type the contract's fixtures never have at that path
 * ("types"; tests/Support/AnswerShape.php). run.sh requires all three
 * lists empty: a difference is a change to the fixtures first (plan W23).
 *
 * Every entry the module gave logModuleCall (the double of
 * tests/stubs/whmcs-functions.php) is appended to --log as one JSON line,
 * as given, without $replaceVars: the module masks the key itself before
 * WHMCS stores anything, and run.sh proves the key is never in that file.
 */

declare(strict_types=1);

namespace Relical\Whmcs\Tests\Docker;

use Relical\Whmcs\Tests\Stubs\ModuleCallLog;
use Relical\Whmcs\Tests\Support\AnswerShape;
use WHMCS\Module\Server\Relical\Api\ControlClient;
use WHMCS\Module\Server\Relical\Api\Credentials;
use WHMCS\Module\Server\Relical\Api\CurlTransport;
use WHMCS\Module\Server\Relical\Api\Envelope;
use WHMCS\Module\Server\Relical\Api\Exception\ApiException;
use WHMCS\Module\Server\Relical\Api\Exception\ControlRefusedException;
use WHMCS\Module\Server\Relical\Api\Exception\PleskErrorException;
use WHMCS\Module\Server\Relical\Api\HttpTransportInterface;
use WHMCS\Module\Server\Relical\Api\Target;

require_once __DIR__ . '/../stubs/whmcs-functions.php';
require_once __DIR__ . '/../Support/AnswerShape.php';
require_once __DIR__ . '/../../modules/servers/relical/lib/autoload.php';

/** The module's own transport, keeping the last body it brought back. */
final class RecordingTransport implements HttpTransportInterface
{
    public ?string $lastBody = null;

    public function __construct(private readonly HttpTransportInterface $inner)
    {
    }

    public function post(Credentials $credentials, string $packet): string
    {
        $this->lastBody = null;
        $body = $this->inner->post($credentials, $packet);
        $this->lastBody = $body;

        return $body;
    }
}

/** The public fields of a result, all the way down. */
function export(mixed $value): mixed
{
    if (is_object($value)) {
        $out = [];
        foreach (get_object_vars($value) as $name => $field) {
            $out[$name] = export($field);
        }

        return $out;
    }
    if (is_array($value)) {
        return array_map(static fn (mixed $item): mixed => export($item), $value);
    }

    return $value;
}

function usage(string $why): never
{
    fwrite(STDERR, 'client.php: ' . $why . "\n");
    exit(2);
}

/** @return array<string, string> */
function options(): array
{
    $known = ['host', 'key-file', 'pin', 'log', 'op', 'subscription-id', 'subscription-name', 'domain-id', 'domain-name', 'addon', 'fixture'];
    $given = getopt('', array_map(static fn (string $name): string => $name . ':', $known));
    if (!is_array($given)) {
        usage('the arguments could not be read');
    }
    $options = [];
    foreach ($given as $name => $value) {
        if (!is_string($value)) {
            usage('--' . $name . ' is given more than once');
        }
        $options[(string) $name] = $value;
    }
    foreach (['host', 'key-file', 'pin', 'log', 'op'] as $required) {
        if (!isset($options[$required])) {
            usage('--' . $required . ' is required');
        }
    }

    return $options;
}

$options = options();
$key = file_get_contents($options['key-file']);
if (!is_string($key)) {
    usage('the key file cannot be read');
}
$key = trim($key);
$credentials = Credentials::create($options['host'], $key, $options['pin']);
$transport = new RecordingTransport(new CurlTransport());
$client = new ControlClient($credentials, $transport);

$subscriptionId = $options['subscription-id'] ?? null;
$subscriptionName = $options['subscription-name'] ?? null;
$domainId = $options['domain-id'] ?? null;
$domainName = $options['domain-name'] ?? null;
$names = $subscriptionId !== null || $subscriptionName !== null;
$target = $domainId !== null || $domainName !== null
    ? Target::domain($subscriptionId, $subscriptionName, $domainId, $domainName)
    : ($names ? Target::subscription($subscriptionId, $subscriptionName) : null);
$addon = isset($options['addon']) ? (int) $options['addon'] : null;
$op = $options['op'];

// The fixture is read before the call, so a wrong name costs no call.
$fixture = $shape = null;
if (isset($options['fixture'])) {
    try {
        $fixture = AnswerShape::fixture($options['fixture']);
        $shape = AnswerShape::withContractTypes();
    } catch (\InvalidArgumentException | \RuntimeException $wrong) {
        usage('--fixture: ' . $wrong->getMessage());
    }
}

$needTarget = static function () use ($target, $op): Target {
    if ($target === null) {
        usage($op . ' needs a subscription');
    }

    return $target;
};
$needAddon = static function () use ($addon, $op): int {
    if ($addon === null) {
        usage($op . ' needs --addon');
    }

    return $addon;
};

$out = [];
try {
    $result = match ($op) {
        'info' => $client->info(),
        'subscription-get' => $client->subscriptionGet($needTarget(), $addon),
        'archive-get' => $client->archiveGet($needTarget(), $addon),
        'archive-enable' => $client->archiveEnable($needTarget(), $needAddon()),
        'archive-freeze' => $client->archiveFreeze($needTarget(), $needAddon()),
        'archive-unfreeze' => $client->archiveUnfreeze($needTarget(), $needAddon()),
        'archive-end' => $client->archiveEnd($needTarget(), $needAddon()),
        'usage' => $client->usage($target, $addon),
        default => usage('unknown operation ' . $op),
    };
    $out = ['ok' => true, 'result' => export($result)];
} catch (ApiException $failure) {
    $out = ['ok' => false, 'error' => [
        'class' => (new \ReflectionClass($failure))->getShortName(),
        'message' => $failure->getMessage(),
        'code' => $failure instanceof ControlRefusedException ? $failure->errorCode() : null,
        'plesk_code' => $failure instanceof PleskErrorException ? $failure->pleskCode() : null,
    ]];
}

$answer = null;
if ($transport->lastBody !== null) {
    try {
        $answer = Envelope::parseResponse($transport->lastBody, $op);
    } catch (ApiException) {
        $answer = null;
    }
}
$out['answer'] = $answer;
if ($shape !== null && $fixture !== null) {
    $out['shape'] = is_array($answer) ? $shape->compare($answer, $fixture) : null;
}

$holdsKey = false;
$lines = '';
foreach (ModuleCallLog::entries() as $entry) {
    $holdsKey = $holdsKey || in_array($key, $entry['replaceVars'], true);
    unset($entry['replaceVars']);
    $lines .= json_encode($entry, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
}
if (file_put_contents($options['log'], $lines, FILE_APPEND) === false) {
    usage('the module log file cannot be written');
}
$out['log_entries'] = count(ModuleCallLog::entries());
$out['replace_vars_hold_key'] = $holdsKey;

echo json_encode($out, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), "\n";
