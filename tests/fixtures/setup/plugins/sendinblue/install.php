<?php

// Test stand-in for the sendinblue installer. It does the database work of the real
// file, which git ignores and a fresh clone does not have.
require_once 'init.php';

// UserSpice and the loader set these globals.
/** @var User $user */
/** @var list<int> $master_account */
if (in_array($user->data()->id, $master_account)) {
    $db = DB::getInstance();
    include 'plugin_info.php';
    /** @var string $plugin_name set by plugin_info.php */

    if ($db->query('SELECT id FROM us_plugins WHERE plugin = ?', [$plugin_name])->count() === 0) {
        $db->insert('us_plugins', ['plugin' => $plugin_name, 'status' => 'installed']);
    }

    if ($db->query('SELECT id FROM plg_sendinblue')->count() === 0) {
        $db->insert('plg_sendinblue', ['id' => 1]);
    }

    $hooks = [];
    registerHooks($hooks, $plugin_name);
}
