<?php

// Test stand-in for the sendinblue migrations. As the real file, it does nothing
// unless plugins.ini.php says that the plugin is active.

// UserSpice and the loader set these globals.
/** @var User $user */
/** @var list<int> $master_account */
include 'plugin_info.php';
/** @var string $plugin_name set by plugin_info.php */
if (in_array($user->data()->id, $master_account) && pluginActive($plugin_name, true)) {
    $db = DB::getInstance();
    $db->query('CREATE TABLE IF NOT EXISTS plg_sendinblue_messages (id INT AUTO_INCREMENT PRIMARY KEY)');
    if (!$db->columnExists('plg_sendinblue_messages', 'tags')) {
        $db->query('ALTER TABLE plg_sendinblue_messages ADD COLUMN tags VARCHAR(255) NULL');
    }
    if (!$db->columnExists('plg_sendinblue', 'tag_mode')) {
        $db->query("ALTER TABLE plg_sendinblue ADD COLUMN tag_mode VARCHAR(10) NOT NULL DEFAULT 'off'");
    }
}
