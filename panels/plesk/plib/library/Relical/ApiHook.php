<?php

declare(strict_types=1);

namespace Noiz\Relical;

use Throwable;

/**
 * What the ApiRpc hook does with one call (contract 7b.1), as the panel
 * user: hand the call, every byte as Plesk gave it, to the root script
 * control.php (ApiCall), and give Plesk back the answer as one JSON string
 * in `<json>`, under the operation's element: `[OPERATION => ['json' =>
 * '{...}']]`, which Plesk sends inside `<result><status>ok</status>`
 * (F43, F47).
 *
 * The caller is refused unless Plesk's session says it is an
 * administrator (F36 to F39) and root agrees (ApiOps::EXIT_DENIED); the
 * session's verdict goes to root with the call (`caller_admin`), so root
 * refuses before it reads or writes anything, and a refused call still
 * goes to control.php first, so that root audits it.
 * The refusal is ApiDenied, which the hook turns into Plesk's error 1006.
 * Nothing but the refusal is a Plesk error: whatever else goes wrong is the
 * JSON answer `internal`.
 *
 * A control call that changed a domain record is also submitted to Plesk's
 * Action Log (ActionLog hook); a submission that fails does not change the
 * answer, since the change is made and audited.
 */
final class ApiHook
{
    /** How long control.php may take: the settings lock waits 10 s, Plesk's reads take a few. */
    public const TIMEOUT = 60.0;

    /** @var callable(list<string>): array{code: int, data: ?array<mixed>, stdout: string, stderr: string, timed_out: bool} */
    private $run;
    /** @var callable(string, int, array<string, string>, array<string, string>): void */
    private $actionLog;

    /**
     * @param callable(list<string>): array{code: int, data: ?array<mixed>, stdout: string, stderr: string, timed_out: bool} $run
     *        runs control.php as root with these arguments (RootScripts::run)
     * @param callable(string, int, array<string, string>, array<string, string>): void $actionLog
     *        pm_ActionLog::submit
     */
    public function __construct(callable $run, callable $actionLog)
    {
        $this->run = $run;
        $this->actionLog = $actionLog;
    }

    public static function fromPlesk(): self
    {
        return new self(
            static fn (array $args): array => RootScripts::run('control.php', $args, self::TIMEOUT),
            static function (string $event, int $objectId, array $old, array $new): void {
                \pm_ActionLog::submit($event, $objectId, $old, $new);
            }
        );
    }

    /**
     * @param mixed $params what Plesk handed to call()
     * @return array<string, array{json: string}>
     * @throws ApiDenied when the caller is not an administrator
     */
    public function call(mixed $params, bool $isAdmin, string $callerLogin, string $sourceAddress): array
    {
        $call = ApiCall::fromPlesk($params, $isAdmin, $callerLogin, $sourceAddress);
        $result = ($this->run)(['--call', $call->toArg()]);
        if (!$isAdmin || $result['code'] === ApiOps::EXIT_DENIED) {
            throw new ApiDenied();
        }
        $json = trim($result['stdout']);
        $answer = json_decode($json, true);
        if (!in_array($result['code'], [0, 1], true) || $result['timed_out'] || !is_array($answer) || !is_bool($answer['ok'] ?? null)) {
            $answer = (new ApiError('internal', 'the request could not be carried out: ' . RootScripts::error($result)))->answer();
            $json = (string) json_encode($answer, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        }
        $event = ApiOps::actionLogEvent($call->responseKey(), $answer);
        if ($event !== null) {
            try {
                ($this->actionLog)($event['event'], $event['object_id'], $event['old'], $event['new']);
            } catch (Throwable $e) {
                // The change is made and audited; Plesk's own log is a copy.
            }
        }

        return [$call->responseKey() => ['json' => $json]];
    }
}
