<?php

declare(strict_types=1);

namespace Noiz\Relical;

use InvalidArgumentException;

/**
 * A job the Add job form or the job page would save, refused at Save
 * (GENERIC-JOB 2.6): each refused field with the message shown under it.
 * The exception's message is the messages in the form's order, for the
 * audit line.
 */
final class BackupJobRefused extends InvalidArgumentException
{
    /** @var array<string, string> field => message, in the form's order */
    public readonly array $errors;

    /** @param array<string, string> $errors field => message */
    public function __construct(array $errors)
    {
        $this->errors = $errors;
        parent::__construct(implode(' ', $errors));
    }
}
