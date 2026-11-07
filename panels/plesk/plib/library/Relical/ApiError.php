<?php

declare(strict_types=1);

namespace Noiz\Relical;

use RuntimeException;
use Throwable;

/**
 * A business error of the control interface (contract 7b.2): its code
 * (`not_found`, `name_mismatch`, `moved`, `bad_request`, `busy`,
 * `internal`) and the English message the caller is shown. For `internal`
 * the reason behind it (a file that cannot be read, Plesk not answering) is
 * kept as the previous exception, for the audit, and never shown.
 */
final class ApiError extends RuntimeException
{
    public const CODES = ['not_found', 'name_mismatch', 'moved', 'bad_request', 'busy', 'internal'];

    private string $apiCode;

    public function __construct(string $apiCode, string $message, ?Throwable $previous = null)
    {
        if (!in_array($apiCode, self::CODES, true)) {
            throw new \InvalidArgumentException(sprintf('"%s" is not an error code of the control interface', $apiCode));
        }
        parent::__construct($message, 0, $previous);
        $this->apiCode = $apiCode;
    }

    public function apiCode(): string
    {
        return $this->apiCode;
    }

    /** @return array{ok: false, error: array{code: string, message: string}} */
    public function answer(): array
    {
        return ['ok' => false, 'error' => ['code' => $this->apiCode, 'message' => $this->getMessage()]];
    }
}
