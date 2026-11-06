<?php

// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

/*
 * The module library's own autoloader: classes under
 * WHMCS\Module\Server\Relical\ are loaded from this directory, so the shipped
 * modules need nothing from composer. The server module and the addon module
 * both require this file.
 */

spl_autoload_register(static function (string $class): void {
    $prefix = 'WHMCS\\Module\\Server\\Relical\\';
    if (strncmp($class, $prefix, strlen($prefix)) !== 0) {
        return;
    }
    $relative = substr($class, strlen($prefix));
    if (preg_match('/^[A-Za-z0-9_\\\\]+$/', $relative) !== 1) {
        return;
    }
    $file = __DIR__ . '/' . str_replace('\\', '/', $relative) . '.php';
    if (is_file($file)) {
        require $file;
    }
});
