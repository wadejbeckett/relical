<?php

declare(strict_types=1);

namespace Noiz\Relical;

use RuntimeException;

/**
 * A settings file's lock was not obtained within SettingsStore's wait: the
 * write was not made and is safe to repeat. The control interface answers
 * it as `busy` (contract 7b.2); every other caller reads it as the
 * RuntimeException it extends.
 */
final class SettingsBusy extends RuntimeException
{
}
