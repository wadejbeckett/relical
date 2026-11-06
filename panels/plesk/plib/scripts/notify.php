<?php

declare(strict_types=1);

/**
 * Reports a failed Relical service (the backup, the check, the archive run
 * or the key escrow upload). systemd runs it as root through
 * relical-notify@.service, which every service names in OnFailure=:
 *
 *     relical-root notify.php relical-backup.service
 *
 * Appends a line to the run log, keeps the failure in
 * /var/lib/relical/last-failure.json for the settings page, and mails the
 * Plesk administrator (Notify explains where the address comes from),
 * unless the same failures of the same service were mailed less than six
 * hours ago (Notify::shouldMail(); what was mailed is kept in
 * /var/lib/relical/notify-sent.json). What failed comes from systemd's
 * result for the unit and from `relical report`.
 * Without Plesk's SDK it logs only. Prints {"logged", "mailed", "to",
 * "repeat"}, where repeat says the mail was left out as a repeat.
 */

use Noiz\Relical\Command;
use Noiz\Relical\Installer;
use Noiz\Relical\LocalProbe;
use Noiz\Relical\LogTail;
use Noiz\Relical\Notify;
use Noiz\Relical\Overview;
use Noiz\Relical\Paths;
use Noiz\Relical\Process;
use Noiz\Relical\RootFile;
use Noiz\Relical\ScriptIO;

// Plesk SDK and module context: see the note in cli.php.
if (class_exists('pm_Loader')) {
    pm_Loader::registerAutoload();
}
if (class_exists('pm_Context')) {
    pm_Context::init('relical');
}

require_once __DIR__ . '/../library/autoload.php';

$args = array_slice($argv, 1);
try {
    if (count($args) !== 1) {
        throw new InvalidArgumentException('notify.php takes <unit>');
    }
    $unit = Notify::unit((string) $args[0]);
} catch (InvalidArgumentException $e) {
    ScriptIO::fail('refused: ' . $e->getMessage(), 2);
}
ScriptIO::requireRoot('notify.php');

$now = time();
$out = ['logged' => false, 'mailed' => false, 'to' => '', 'repeat' => false];
$problems = [];

try {
    RootFile::ensureDir(Paths::STATE_DIR);
    if (is_link(Paths::LOG)) {
        throw new RuntimeException(Paths::LOG . ' is a symbolic link');
    }
    $out['logged'] = @file_put_contents(Paths::LOG, Notify::logLine($unit, $now), FILE_APPEND | LOCK_EX) !== false;
    RootFile::write(Paths::LAST_FAILURE, json_encode(Notify::record($unit, $now), JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n");
} catch (Throwable $e) {
    $problems[] = $e->getMessage();
}

$to = '';
try {
    if (class_exists('pm_ApiRpc')) {
        $response = pm_ApiRpc::getService()->call(Notify::ADMIN_REQUEST);
        $to = Notify::adminEmail($response instanceof SimpleXMLElement ? $response : null);
    }
    if ($to === '' && class_exists('pm_Client')) {
        $to = Notify::validEmail((string) pm_Client::getByLogin('admin')->getProperty('email'));
    }
} catch (Throwable $e) {
    $problems[] = 'the administrator address could not be read: ' . $e->getMessage();
}

// What failed: systemd's result for the unit, and the core's report.
$result = '';
try {
    $systemctl = Installer::findTool(new LocalProbe(), Paths::SYSTEMCTL);
    $shown = Process::capture([$systemctl, 'show', '-p', 'Result', '--value', $unit], 10);
    $result = $shown['code'] === 0 ? trim($shown['stdout']) : '';
} catch (Throwable $e) {
    $problems[] = 'the unit\'s result could not be read: ' . $e->getMessage();
}
$report = null;
try {
    $answer = Process::capture(Command::parse(['report'])->argv(), Overview::timeout('report'));
    $decoded = $answer['code'] === 0 ? json_decode($answer['stdout'], true) : null;
    $report = is_array($decoded) && !isset($decoded['error']) ? $decoded : null;
} catch (Throwable $e) {
    $problems[] = 'the report could not be read: ' . $e->getMessage();
}
$failures = Notify::failures($report, $result);

// One lock for the record of mails sent: two services can fail at once.
$lock = null;
try {
    if (is_link(Paths::NOTIFY_SENT) || is_link(Paths::NOTIFY_SENT . '.lock')) {
        throw new RuntimeException(Paths::NOTIFY_SENT . ' or its lock is a symbolic link');
    }
    $lock = @fopen(Paths::NOTIFY_SENT . '.lock', 'c');
    if ($lock === false || !flock($lock, LOCK_EX)) {
        throw new RuntimeException('could not lock ' . Paths::NOTIFY_SENT);
    }
} catch (Throwable $e) {
    $problems[] = $e->getMessage() . '; the failure is mailed without the repeat check';
    $lock = null;
}
$sent = $lock === null ? [] : Notify::parseSent(json_decode((string) @file_get_contents(Paths::NOTIFY_SENT, false, null, 0, 65536), true));

if (!Notify::shouldMail($sent, $unit, $failures['set'], $now)) {
    $out['repeat'] = true;
    $problems[] = sprintf('the same failures of %s were mailed at %s; not mailed again within six hours', $unit, $sent[$unit]['time']);
} elseif ($to !== '') {
    try {
        $tail = LogTail::read(Paths::LOG, Notify::MAIL_LOG_LINES) ?? [];
    } catch (Throwable $e) {
        $tail = [];
    }
    $mail = Notify::message($unit, (string) gethostname(), $now, $tail, $failures['lines']);
    $out['to'] = $to;
    $out['mailed'] = mail($to, $mail['subject'], $mail['body'], ['Content-Type' => 'text/plain; charset=UTF-8']);
    if (!$out['mailed']) {
        $problems[] = 'mail() refused the message';
    } elseif ($lock !== null) {
        try {
            RootFile::write(Paths::NOTIFY_SENT, json_encode(Notify::markSent($sent, $unit, $failures['set'], $now), JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n");
        } catch (Throwable $e) {
            $problems[] = 'the mail was sent but not recorded: ' . $e->getMessage();
        }
    }
} else {
    $problems[] = 'no administrator address; logged only';
}
if ($lock !== null) {
    flock($lock, LOCK_UN);
    fclose($lock);
}

foreach ($problems as $problem) {
    fwrite(STDERR, 'notify: ' . $problem . "\n");
}
ScriptIO::ok($out);
