<?php

/**
 * PHPStan bootstrap — pre-declares UserSpice framework globals so the
 * `require_once config.php` at the bottom of this file can resolve
 * `$abs_us_root` and `$us_url_root` during analysis startup.
 *
 * These globals are set by z_us_root.php + users/init.php +
 * usersc/includes/server_globals.php at runtime, but PHPStan bootstraps in
 * isolation. The remaining stubs (server_globals globals, $user, $db) are
 * declared for consistency and IDE completeness.
 *
 * Note: these stubs do NOT suppress variable.undefined errors in page files —
 * bootstrap scope is isolated from the analysed files. That suppression is
 * handled by the ignoreErrors pattern in phpstan.neon.
 *
 * Page-level variables ($car, $transfer, $settings, etc.) are script-scope
 * locals set via includes and are handled by the generated baseline instead.
 */

// z_us_root.php path globals
$abs_us_root = '';
$us_url_root = '';

// usersc/includes/server_globals.php — validated $_SERVER wrappers
$php_self       = '';
$is_https       = false;
$host           = '';
$method         = '';
$content_length = 0;
$request_uri    = '';
$current_url    = '';
$current_origin = '';
$remote_addr    = '';
$referer        = '';
$user_agent     = '';

// UserSpice auth/DB context set by users/init.php
/** @var mixed $user */
$user = null;
/** @var mixed $db */
$db   = null;

// UserSpice helper functions (defined in users/helpers/us_helpers.php, excluded from scan)
if (!function_exists('randomstring')) {
    function randomstring(int $len): string
    {
        return '';
    }
}

if (!function_exists('registerHooks')) {
    /**
     * @param array<string, array<string, string>> $hooks
     */
    function registerHooks(array $hooks, string $plugin_name): void
    {
    }
}

// UserSpice helpers that only usersc/user_settings.php calls
if (!function_exists('forceReauth')) {
    /**
     * @param array<string, mixed> $opts
     */
    function forceReauth(string $returnTo = '', string $purpose = '', array $opts = []): void
    {
    }
}

if (!function_exists('fetchProfilePicture')) {
    function fetchProfilePicture(int|string $userid): string
    {
        return '';
    }
}

if (!function_exists('display_errors')) {
    /**
     * @param array<int|string, mixed> $errors
     */
    function display_errors(array $errors = []): void
    {
    }
}

if (!function_exists('display_successes')) {
    /**
     * @param array<int|string, mixed> $successes
     */
    function display_successes(array $successes = []): void
    {
    }
}

// tests/bootstrap-integration.php defines this at PHPUnit's real runtime bootstrap
// (see phpunit-integration.xml), which PHPStan never executes — declared here so
// TESTING_ROOT resolves during analysis of integration tests that reference it (#1555).
// The empty-string value is only to satisfy defined()/type-checks during analysis —
// it is never used for real path resolution; the real value is set at PHPUnit runtime.
if (!defined('TESTING_ROOT')) {
    define('TESTING_ROOT', '');
}

require_once __DIR__ . '/usersc/includes/config.php';
