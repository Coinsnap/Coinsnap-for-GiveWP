<?php
// Runs inside WordPress with GiveWP and this plugin active: wp eval-file tests/admin-scripts-test.php
// The connection check script and its data (the JavaScript variable coinsnapgivewp_ajax) must load on GiveWP's
// settings pages only. Loaded on every wp-admin page, its data replaced that of other Coinsnap plugins
// using the same variable: the connection check on the Contact Form 7 form editor then failed.
if (!defined('ABSPATH')) { exit; }

$failures = 0;
$check = function (bool $ok, string $label) use (&$failures) {
    echo ($ok ? 'PASS ' : 'FAIL ') . $label . "\n";
    if (!$ok) { $failures++; }
};

wp_set_current_user((int) get_users(['role' => 'administrator', 'number' => 1, 'fields' => 'ID'])[0]);
$gateway = new CoinsnapGivewpClass();
$loaded = function (string $hook) use ($gateway) {
    foreach (['coinsnapgivewp-connection-check', 'coinsnapgivewp-admin-fields'] as $handle) { wp_dequeue_script($handle); wp_deregister_script($handle); }
    $gateway->enqueueAdminScripts($hook);
    return wp_script_is('coinsnapgivewp-connection-check', 'enqueued');
};

$check($loaded('index.php') === false, 'dashboard: the connection check script is not loaded');
$check($loaded('toplevel_page_wpcf7') === false, 'Contact Form 7 form editor: not loaded');
$check($loaded('getpaid_page_wpinv-settings') === false, 'another plugin\'s settings page: not loaded');
$check($loaded('give_forms_page_give-settings') === true, 'GiveWP settings page: loaded');

echo $failures === 0 ? "ALL PASSED\n" : "FAILURES: {$failures}\n";
if ($failures > 0) { exit(1); }
