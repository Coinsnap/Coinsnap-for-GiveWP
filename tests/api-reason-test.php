<?php
// Runs inside WordPress with GiveWP and this plugin active: wp eval-file tests/api-reason-test.php
// When the payment server refuses the webhook or the invoice, its reason must reach the log and the settings
// page (escaped, short), while the donor keeps seeing the generic message.
if (!defined('ABSPATH')) { exit; }

use Give\Donations\Models\Donation;
use Give\Donations\ValueObjects\DonationStatus;
use Give\Donors\Models\Donor;
use Give\Framework\Support\ValueObjects\Money;

$failures = 0;
$check = function (bool $ok, string $label) use (&$failures) {
    echo ($ok ? 'PASS ' : 'FAIL ') . $label . "\n";
    if (!$ok) { $failures++; }
};

$webhookReply = [400, ['message' => 'Webhook URL must be a valid HTTPS URL.']];
$invoiceReply = [403, ['message' => 'Merchant account cannot accept new payments at the moment.']];
$fake = function ($pre, $args, $url) use (&$webhookReply, &$invoiceReply) {
    $method = $args['method'] ?? 'GET';
    $reply = function ($body, $code = 200) use ($args, $url) {
        $response = ['headers' => new \WpOrg\Requests\Utility\CaseInsensitiveDictionary(['content-type' => 'application/json']),
            'body' => wp_json_encode($body), 'response' => ['code' => $code, 'message' => ''], 'cookies' => [], 'filename' => null];
        do_action('http_api_debug', $response, 'response', 'Requests', $args, $url); // WordPress does this after every real request
        return $response;
    };
    if (strpos($url, 'coingecko') !== false) {
        return $reply(['rates' => ['btc' => ['value' => 1], 'eur' => ['value' => 90000]]]);
    }
    if (preg_match('~/webhooks$~', $url) && $method === 'GET') {
        return $reply(['message' => 'No webhooks found.'], 400);
    }
    if (preg_match('~/webhooks$~', $url) && $method === 'POST') {
        return $reply($webhookReply[1], $webhookReply[0]);
    }
    if (preg_match('~/invoices$~', $url) && $method === 'POST') {
        return $reply($invoiceReply[1], $invoiceReply[0]);
    }
    return $reply(['storeId' => 'fake-store', 'name' => 'Store']);
};
add_filter('pre_http_request', $fake, 10, 3);

$logFile = tempnam(sys_get_temp_dir(), 'cs-log');
$oldLog = ini_get('error_log');
ini_set('log_errors', '1');
ini_set('error_log', $logFile);
$ourLog = function () use ($logFile) { return implode("\n", preg_grep('/coinsnap-for-givewp/', explode("\n", (string) file_get_contents($logFile)))); };

$gateway = new CoinsnapGivewpClass();
$savedSettings = get_option('give_settings');
$savedSecrets = get_option(Coinsnap_GiveWP_Security::SECRETS_OPTION, null);
$statusHtml = function () use ($gateway) {
    $m = new \ReflectionMethod($gateway, 'webhookStatusHtml');
    $m->setAccessible(true);
    return (string) $m->invoke($gateway);
};

try {
    foreach (['coinsnap_provider' => 'coinsnap', 'coinsnap_api_key' => 'SECRET-API-KEY', 'coinsnap_store_id' => 'fake-store'] as $k => $v) {
        give_update_option($k, $v);
    }
    delete_option(Coinsnap_GiveWP_Security::SECRETS_OPTION);
    delete_option(Coinsnap_GiveWP_Security::WEBHOOK_ERROR);
    $cfg = Coinsnap_GiveWP_Security::config();

    // 1. Webhook refused: the reason is logged and shown on the settings page.
    $check(Coinsnap_GiveWP_Security::register_webhook($cfg) === false, 'refused webhook: register_webhook fails');
    $check(strpos($ourLog(), 'webhook register failed (status 400): Webhook URL must be a valid HTTPS URL.') !== false, 'refused webhook: status and reason are logged');
    $check(Coinsnap_GiveWP_Security::last_api_error_text() === '(status 400): Webhook URL must be a valid HTTPS URL.', 'refused webhook: the reason is available for the connection status');
    $html = $statusHtml();
    $check(strpos($html, 'Webhook: not connected') !== false && strpos($html, '(status 400): Webhook URL must be a valid HTTPS URL.') !== false, 'settings page: "not connected" with the reason');

    // 2. The store's webhook limit is named; markup is removed and long text is cut.
    $webhookReply = [403, ['message' => 'This store has reached its webhook limit. Please contact support to raise it.']];
    Coinsnap_GiveWP_Security::register_webhook($cfg);
    $check(strpos($statusHtml(), '(status 403): This store has reached its webhook limit.') !== false, 'webhook limit: the settings page names it');
    $webhookReply = [400, ['message' => '<script>alert(1)</script>' . str_repeat('x', 400)]];
    Coinsnap_GiveWP_Security::register_webhook($cfg);
    $text = Coinsnap_GiveWP_Security::last_api_error_text();
    $check(strpos($text, '<') === false && strlen($text) <= 220 && strpos($statusHtml(), '<script') === false, 'reason: plain text, at most about 200 characters');

    // 3. Webhook accepted: connected, the old reason is gone.
    $webhookReply = [200, ['id' => '7', 'secret' => 'WEBHOOK-SECRET', 'url' => Coinsnap_GiveWP_Security::webhook_url(), 'events' => ['New']]];
    $ok = Coinsnap_GiveWP_Security::register_webhook($cfg);
    $check($ok === true && strpos($statusHtml(), 'Webhook: connected') !== false && get_option(Coinsnap_GiveWP_Security::WEBHOOK_ERROR) === false, 'accepted webhook: connected, no old reason kept');

    // 4. Invoice refused: reason in the log, the donor gets the generic message only.
    $formId = wp_insert_post(['post_type' => 'give_forms', 'post_title' => 'Clean Water', 'post_status' => 'publish']);
    $donor = Donor::create(['name' => 'Ana Buyer', 'firstName' => 'Ana', 'lastName' => 'Buyer', 'email' => 'ana' . wp_rand() . '@example.com']);
    $donation = Donation::create([
        'formId' => $formId, 'formTitle' => 'Clean Water', 'donorId' => $donor->id, 'amount' => Money::fromDecimal('12.34', 'EUR'),
        'status' => DonationStatus::PENDING(), 'type' => \Give\Donations\ValueObjects\DonationType::SINGLE(), 'mode' => \Give\Donations\ValueObjects\DonationMode::TEST(), 'gatewayId' => CoinsnapGivewpClass::id(),
        'firstName' => 'Ana', 'lastName' => 'Buyer', 'email' => $donor->email,
    ]);
    $shown = '';
    try {
        $gateway->createPayment(Donation::find($donation->id), []);
    } catch (\Throwable $e) {
        $shown = $e->getMessage();
    }
    $check(strpos($ourLog(), 'invoice create failed (status 403): Merchant account cannot accept new payments at the moment.') !== false, 'refused invoice: status and reason are logged');
    $check($shown === 'API connection is not established', 'refused invoice: the donor sees only the generic message (' . $shown . ')');

    // 5. Nothing secret in the plugin's log lines.
    $log = $ourLog();
    $check($log !== '' && strpos($log, 'SECRET-API-KEY') === false && strpos($log, 'WEBHOOK-SECRET') === false && strpos($log, $donor->email) === false, 'log: no API key, webhook secret or donor data');
} finally {
    remove_filter('pre_http_request', $fake, 10);
    ini_set('error_log', (string) $oldLog);
    @unlink($logFile);
    update_option('give_settings', $savedSettings);
    delete_option(Coinsnap_GiveWP_Security::WEBHOOK_ERROR);
    if ($savedSecrets === null) { delete_option(Coinsnap_GiveWP_Security::SECRETS_OPTION); } else { update_option(Coinsnap_GiveWP_Security::SECRETS_OPTION, $savedSecrets, false); }
    global $wpdb;
    if (isset($donation)) {
        $wpdb->query($wpdb->prepare('DELETE FROM ' . Coinsnap_GiveWP_Security::table() . ' WHERE donation_id = %d', $donation->id));
        wp_delete_post($donation->id, true);
    }
    if (isset($formId)) { wp_delete_post($formId, true); }
}

echo $failures === 0 ? "ALL PASSED\n" : "FAILURES: {$failures}\n";
if ($failures > 0) { exit(1); }
