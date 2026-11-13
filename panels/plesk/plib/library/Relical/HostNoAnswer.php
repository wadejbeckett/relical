<?php

declare(strict_types=1);

namespace Noiz\Relical;

use RuntimeException;

/**
 * A host key scan that ran out of time (DestinationSave::keyscan()). Its
 * message is the one 0.3.0 printed, so hostkey.php says what it said;
 * destinations.php scan answers it with the sentence of SCREENS-3 4c
 * instead (DestinationSave::scan()).
 */
final class HostNoAnswer extends RuntimeException
{
    /** The scan of $destination that got no answer within $seconds. */
    public static function forScan(Destination $destination, int $seconds): self
    {
        return new self(sprintf('%s did not answer within %d seconds', $destination->knownHostsName(), $seconds));
    }
}
