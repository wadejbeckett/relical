<?php

// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace WHMCS\Module\Server\Relical\Billing;

/**
 * What one run of the UsageReader did, for the hooks' log line and the
 * tests: the Relical server records read, failed (with why) and skipped
 * (already read within the refresh window), and per addon what was written.
 */
final class UsageRun
{
    /** @var list<int> server record ids whose usage document was read */
    public array $serversRead = [];

    /** @var array<int, string> server record id => why its usage could not be read */
    public array $serversFailed = [];

    /** @var list<int> server record ids not read again (refresh only) */
    public array $serversSkipped = [];

    /** @var list<int> addons whose day took a new measured figure */
    public array $measured = [];

    /** @var list<int> addons whose day carries the last known figure */
    public array $carried = [];

    /** @var list<int> addons the server's usage document lists no entry for (their last figure is carried) */
    public array $missing = [];

    /** @var array<int, string> addon id => the fault that kept its reading from being recorded */
    public array $faults = [];

    /**
     * @var array<int, string> addon id => why the entry the server listed
     *      gave no figure to record (blocked, an unknown destination owner,
     *      never measured); its last figure is carried
     */
    public array $unrecorded = [];
}
