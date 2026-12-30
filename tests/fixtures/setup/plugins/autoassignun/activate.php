<?php

// Test stand-in for the autoassignun activation file.
require_once 'init.php';

// UserSpice and the loader set these globals.
/** @var User $user */
/** @var list<int> $master_account */
if (in_array($user->data()->id, $master_account)) {
    include 'plugin_info.php';
    /** @var string $plugin_name set by plugin_info.php */
    DB::getInstance()->query("UPDATE us_plugins SET status = 'active' WHERE plugin = ?", [$plugin_name]);
}
