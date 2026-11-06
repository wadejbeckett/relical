<?php

declare(strict_types=1);

/**
 * "Upload now" in the key escrow part of the settings page:
 *
 *     plesk bin extension --exec relical escrow-run.php
 *
 * Starts relical-escrow.service (`systemctl start --no-block`), so the
 * upload is the daily one in every respect: its lock, OnFailure= and the
 * state.json record the settings page reads back. Without systemd (no
 * /run/systemd/system) it starts the core's `escrow` detached instead.
 * Takes no arguments. Prints {"started": "systemd"|"detached"}.
 */

use Noiz\Relical\Command;
use Noiz\Relical\Installer;
use Noiz\Relical\LocalProbe;
use Noiz\Relical\Paths;
use Noiz\Relical\Process;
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
    Command::scriptArgs('escrow-run.php', array_slice($argv, 1));
} catch (InvalidArgumentException $e) {
    ScriptIO::fail('refused: ' . $e->getMessage(), 2);
}
ScriptIO::requireRoot('escrow-run.php');

try {
    $systemctl = null;
    if (is_dir('/run/systemd/system')) {
        try {
            $systemctl = Installer::findTool(new LocalProbe(), Paths::SYSTEMCTL);
        } catch (Throwable $e) {
            $systemctl = null;
        }
    }
    $plan = Command::escrowRun($systemctl);
    if ($plan['mode'] === 'systemd') {
        $result = Process::capture($plan['argv'], 30.0);
        if ($result['code'] !== 0 || $result['timed_out']) {
            $lines = array_values(array_filter(array_map('trim', explode("\n", $result['stderr'])), 'strlen'));
            throw new RuntimeException('systemctl start relical-escrow.service: ' . ($lines !== [] ? end($lines) : 'exit ' . $result['code']));
        }
    } else {
        $output = [];
        $code = -1;
        if (@exec(Command::background($plan['argv']), $output, $code) === false || $code !== 0) {
            throw new RuntimeException('could not start the key escrow upload in the background');
        }
    }
    ScriptIO::ok(['started' => $plan['mode']]);
} catch (Throwable $e) {
    ScriptIO::fail('escrow-run: ' . $e->getMessage());
}
