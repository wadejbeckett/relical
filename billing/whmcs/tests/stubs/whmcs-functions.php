<?php

/**
 * Doubles of the WHMCS runtime functions the modules call. WHMCS defines the
 * real ones; these exist only in the tests and in PHPStan's bootstrap and are
 * never shipped. Each keeps the shape of its developers.whmcs.com page, cited
 * above it, and records what it was given so a test can read it back.
 */

declare(strict_types=1);

require_once __DIR__ . '/ModuleCallLog.php';
require_once __DIR__ . '/HookRegistry.php';
require_once __DIR__ . '/ActivityLog.php';
require_once __DIR__ . '/LocalApi.php';
require_once __DIR__ . '/Csrf.php';

if (!function_exists('logModuleCall')) {
    /**
     * https://developers.whmcs.com/provisioning-modules/module-logging/
     * logModuleCall($module, $action, $requestString, $responseData,
     * $processedData, $replaceVars): every value in $replaceVars is masked in
     * the stored entry.
     *
     * @param mixed $request
     * @param mixed $response
     * @param mixed $processedData
     * @param array<int, string> $replaceVars
     */
    function logModuleCall(
        string $module,
        string $action,
        $request,
        $response,
        $processedData = '',
        array $replaceVars = []
    ): void {
        \Relical\Whmcs\Tests\Stubs\ModuleCallLog::record(
            $module,
            $action,
            $request,
            $response,
            $processedData,
            $replaceVars
        );
    }
}

if (!function_exists('add_hook')) {
    /**
     * https://developers.whmcs.com/hooks/getting-started/
     * add_hook($hookPoint, $priority, $function).
     *
     * @param callable|string $function a function name or an anonymous function
     */
    function add_hook(string $hookPoint, int $priority, $function): void
    {
        \Relical\Whmcs\Tests\Stubs\HookRegistry::register($hookPoint, $priority, $function);
    }
}

if (!function_exists('logActivity')) {
    /**
     * https://developers.whmcs.com/advanced/logging/
     * logActivity($message, $userId): one line in the system activity log.
     */
    function logActivity(string $message, int $userId = 0): void
    {
        \Relical\Whmcs\Tests\Stubs\ActivityLog::record($message, $userId);
    }
}

if (!function_exists('localAPI')) {
    /**
     * https://developers.whmcs.com/api/internal-api/
     * localAPI($command, $postData, $adminUsername): runs an API command inside
     * WHMCS and returns its answer as an array carrying 'result'. The double
     * records the call and answers from the test's script (LocalApi::answer).
     *
     * @param array<string, mixed> $postData
     * @return array<string, mixed>
     */
    function localAPI(string $command, array $postData = [], string $adminUsername = ''): array
    {
        return \Relical\Whmcs\Tests\Stubs\LocalApi::call($command, $postData, $adminUsername);
    }
}

if (!function_exists('check_token')) {
    /**
     * WHMCS's CSRF check for a POST in the client area: stops the request
     * when its token is wrong. The double throws instead (Csrf).
     */
    function check_token(string $type = 'WHMCS.default'): void
    {
        \Relical\Whmcs\Tests\Stubs\Csrf::check($type);
    }
}

if (!function_exists('generate_token')) {
    /** WHMCS's CSRF token of the session; 'plain' gives the token alone. */
    function generate_token(string $type = 'form'): string
    {
        return $type === 'plain'
            ? \Relical\Whmcs\Tests\Stubs\Csrf::TOKEN
            : '<input type="hidden" name="token" value="' . \Relical\Whmcs\Tests\Stubs\Csrf::TOKEN . '" />';
    }
}
