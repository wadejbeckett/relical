<?php

// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace WHMCS\Module\Server\Relical\Api;

use WHMCS\Module\Server\Relical\Api\Exception\ApiException;
use WHMCS\Module\Server\Relical\Api\Exception\ControlRefusedException;
use WHMCS\Module\Server\Relical\Api\Exception\InvalidRequestException;
use WHMCS\Module\Server\Relical\Api\Exception\MalformedResponseException;
use WHMCS\Module\Server\Relical\Api\Exception\TransportException;
use WHMCS\Module\Server\Relical\Api\Result\ArchiveStatus;
use WHMCS\Module\Server\Relical\Api\Result\Info;
use WHMCS\Module\Server\Relical\Api\Result\Subscription;
use WHMCS\Module\Server\Relical\Api\Result\Usage;
use WHMCS\Module\Server\Relical\Support\Factory;
use WHMCS\Module\Server\Relical\Support\Logging;

/**
 * The control interface of one Relical for Plesk server (contract 7b.2),
 * one typed method per operation.
 *
 * Before anything is sent, every field is checked against its 7b.2 pattern
 * and against the fields the operation takes; a request that fails is never
 * sent (InvalidRequestException). Every call passes through the server's
 * CircuitBreaker, so after one transport failure in this process no further
 * call to that server is made. A "busy" answer (the extension's settings
 * lock, safe to retry) is retried once after two seconds with the same
 * request; every other refusal is final at once (ControlRefusedException),
 * and a transport failure is never retried here: whether the call took
 * effect is unknown, and the converger repeats it later, which is safe
 * because every control call is idempotent by state.
 *
 * Every exchange is written to the module log (plan D5): the request with
 * the KEY header already replaced by ***, the answer as received, and the
 * decoded answer, with the key also passed as $replaceVars. A usage answer
 * holds every client's domains, logins and sizes, so by default only its
 * summary is logged; the whole answer only when verbose_usage_log is on.
 */
final class ControlClient
{
    public const BUSY_RETRY_SECONDS = 2;

    /** The operations Relical for WHMCS calls (all those of 7b.2). */
    public const OPERATIONS = [
        'info', 'subscription-get', 'archive-get', 'archive-enable', 'archive-freeze', 'archive-unfreeze', 'archive-end', 'usage',
    ];

    /** Contract 7b.2: the subscription pair, the domain pair, request_id. */
    private const TAKES = [
        'info' => ['none', 'none', false],
        'subscription-get' => ['required', 'none', true],
        'archive-get' => ['required', 'required', true],
        'archive-enable' => ['required', 'required', true],
        'archive-freeze' => ['required', 'required', true],
        'archive-unfreeze' => ['required', 'required', true],
        'archive-end' => ['required', 'required', true],
        'usage' => ['optional', 'optional', true],
    ];

    private const ID = '/^[1-9][0-9]{0,9}$/D';

    private const NAME = '/^(?=.{1,253}$)[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)*$/D';

    private const REQUEST_ID = '/^[A-Za-z0-9][A-Za-z0-9._:-]{0,127}$/D';

    /** @var \Closure(int): void */
    private readonly \Closure $sleep;

    /** @var \Closure(): \DateTimeImmutable */
    private readonly \Closure $clock;

    /**
     * @param (\Closure(int): void)|null $sleep waits the given seconds; sleep() by default
     * @param (\Closure(): \DateTimeImmutable)|null $clock the time request ids carry; now by default
     */
    public function __construct(
        private readonly Credentials $credentials,
        private readonly HttpTransportInterface $transport,
        private readonly bool $verboseUsageLog = false,
        ?\Closure $sleep = null,
        ?\Closure $clock = null,
    ) {
        $this->sleep = $sleep ?? static function (int $seconds): void {
            sleep($seconds);
        };
        $this->clock = $clock ?? static fn (): \DateTimeImmutable => new \DateTimeImmutable('now');
    }

    /** A client over the module's transport (Factory, the tests' one seam). */
    public static function forServer(Credentials $credentials, bool $verboseUsageLog = false): self
    {
        return new self($credentials, Factory::transport(), $verboseUsageLog);
    }

    public function info(): Info
    {
        return $this->call('info', null, null, static fn (array $answer): Info => Info::fromAnswer($answer));
    }

    /** @param int|null $addonId the addon the call is made for, which names its request id */
    public function subscriptionGet(Target $target, ?int $addonId = null): Subscription
    {
        return $this->call('subscription-get', $target, $addonId, static fn (array $answer): Subscription => Subscription::fromAnswer($answer));
    }

    public function archiveGet(Target $target, ?int $addonId = null): ArchiveStatus
    {
        return $this->status('archive-get', $target, $addonId);
    }

    /** api.archive = "on"; resumes a held archive of the same domain (7b.2). */
    public function archiveEnable(Target $target, int $addonId): ArchiveStatus
    {
        return $this->status('archive-enable', $target, $addonId);
    }

    /** api.frozen = true; never turns archiving on. */
    public function archiveFreeze(Target $target, int $addonId): ArchiveStatus
    {
        return $this->status('archive-freeze', $target, $addonId);
    }

    /** api.frozen = false; never lifts a panel suspension or an administrator freeze. */
    public function archiveUnfreeze(Target $target, int $addonId): ArchiveStatus
    {
        return $this->status('archive-unfreeze', $target, $addonId);
    }

    /** api.archive = "ended"; the archive is held, nothing is deleted. */
    public function archiveEnd(Target $target, int $addonId): ArchiveStatus
    {
        return $this->status('archive-end', $target, $addonId);
    }

    /**
     * The usage document of the whole server (no target), of a subscription,
     * or of one domain of it.
     */
    public function usage(?Target $target = null, ?int $addonId = null): Usage
    {
        return $this->call('usage', $target, $addonId, static fn (array $answer): Usage => Usage::fromAnswer($answer));
    }

    /**
     * The request id of plan 4.3: whmcs-<addon id>-<operation>-<UTC time
     * YYYYMMDDHHMMSS>. The extension only records it; a retry is recognised
     * by state, not by this id.
     */
    public function requestId(int $addonId, string $operation): string
    {
        if ($addonId < 1) {
            throw new InvalidRequestException('a request id needs the id of the addon the call is made for');
        }
        $at = ($this->clock)()->setTimezone(new \DateTimeZone('UTC'))->format('YmdHis');

        return 'whmcs-' . $addonId . '-' . $operation . '-' . $at;
    }

    private function status(string $operation, Target $target, ?int $addonId): ArchiveStatus
    {
        return $this->call(
            $operation,
            $target,
            $addonId,
            static fn (array $answer): ArchiveStatus => ArchiveStatus::fromAnswer($operation, $answer)
        );
    }

    /**
     * @template T of object
     * @param \Closure(array<array-key, mixed>): T $read the typed answer
     * @return T
     */
    private function call(string $operation, ?Target $target, ?int $addonId, \Closure $read): object
    {
        $fields = $this->fields($operation, $target, $addonId);
        $packet = Envelope::request($operation, $fields);
        $request = 'POST ' . $this->credentials->url() . "\nKEY: ***\n\n" . $packet;
        $breaker = CircuitBreaker::forServer($this->credentials->serverKey());

        for ($attempt = 1;; $attempt++) {
            // An open breaker refuses before anything is sent or logged.
            $breaker->guard();
            try {
                $body = $breaker->call(fn (): string => $this->transport->post($this->credentials, $packet));
            } catch (TransportException $failure) {
                $this->log($operation, $request, 'no answer: ' . $failure->getMessage(), '');
                throw $failure;
            }

            try {
                $answer = Envelope::parseResponse($body, $operation);
                $ok = $answer['ok'] ?? null;
                if (!is_bool($ok)) {
                    throw new MalformedResponseException('the answer to ' . $operation . ' has no ok');
                }
                $refusal = $ok ? null : self::refusal($operation, $answer);
                $result = $ok ? $read($answer) : null;
            } catch (ApiException $failure) {
                $this->log($operation, $request, $this->unread($operation, $body, $failure), $failure->getMessage());
                throw $failure;
            }

            if ($refusal !== null) {
                $this->log($operation, $request, $body, $answer);
                if ($refusal->errorCode() === ControlRefusedException::BUSY && $attempt === 1) {
                    ($this->sleep)(self::BUSY_RETRY_SECONDS);
                    continue;
                }
                throw $refusal;
            }

            if ($result instanceof Usage && !$this->verboseUsageLog) {
                $summary = $result->summary();
                $this->log($operation, $request, 'usage answer of ' . strlen($body) . ' bytes, summary: '
                    . json_encode($summary, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES), $summary);
            } else {
                $this->log($operation, $request, $body, $answer);
            }

            /** @var T $result */
            return $result;
        }
    }

    /**
     * The fields of the call, each checked against its 7b.2 pattern and
     * against what the operation takes.
     *
     * @return array<string, string>
     */
    private function fields(string $operation, ?Target $target, ?int $addonId): array
    {
        [$subscription, $domain, $takesRequestId] = self::TAKES[$operation];
        $target ??= Target::subscription(null);
        if ($subscription === 'none' && $target->namesSubscription()) {
            throw new InvalidRequestException($operation . ' takes no subscription');
        }
        if ($domain === 'none' && $target->namesDomain()) {
            throw new InvalidRequestException($operation . ' takes no domain');
        }
        if ($subscription === 'required' && !$target->namesSubscription()) {
            throw new InvalidRequestException($operation . ' needs a subscription id or name');
        }
        if ($domain === 'required' && !$target->namesDomain()) {
            throw new InvalidRequestException($operation . ' needs a domain id or name');
        }
        if ($target->namesDomain() && !$target->namesSubscription()) {
            throw new InvalidRequestException('a domain is named only together with its subscription');
        }

        $fields = $target->fields();
        foreach ($fields as $name => $value) {
            $pattern = str_ends_with($name, '_id') ? self::ID : self::NAME;
            if (preg_match($pattern, $value) !== 1) {
                throw new InvalidRequestException(sprintf(
                    '%s of %s does not match its pattern: %s',
                    $name,
                    $operation,
                    str_ends_with($name, '_id') ? 'a number from 1, without leading zeros' : 'a lower-case punycode host name'
                ));
            }
        }
        if ($addonId !== null) {
            if (!$takesRequestId) {
                throw new InvalidRequestException($operation . ' takes no request id');
            }
            $requestId = $this->requestId($addonId, $operation);
            if (preg_match(self::REQUEST_ID, $requestId) !== 1) {
                throw new InvalidRequestException('the request id of ' . $operation . ' does not match its pattern');
            }
            $fields['request_id'] = $requestId;
        }

        return $fields;
    }

    /** @param array<string, mixed> $answer an answer with "ok": false */
    private static function refusal(string $operation, array $answer): ControlRefusedException
    {
        $error = $answer['error'] ?? null;
        $code = is_array($error) ? ($error['code'] ?? null) : null;
        $message = is_array($error) ? ($error['message'] ?? null) : null;
        if (!is_string($code) || $code === '' || !is_string($message)) {
            throw new MalformedResponseException('the refusal of ' . $operation . ' has no error code and message');
        }

        return new ControlRefusedException($operation, $code, $message);
    }

    /**
     * What the log keeps of an answer that was not read: the answer as
     * received, except for usage, whose body may be a whole document.
     */
    private function unread(string $operation, string $body, ApiException $failure): string
    {
        if ($operation === 'usage' && !$this->verboseUsageLog) {
            return 'usage answer of ' . strlen($body) . ' bytes, not read: ' . $failure->getMessage();
        }

        return $body;
    }

    private function log(string $operation, string $request, string $response, mixed $processed): void
    {
        Logging::moduleCall($operation, $request, $response, $processed, $this->credentials->replaceVars());
    }
}
