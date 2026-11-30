<?php
// Runs inside WordPress with GiveWP and this plugin active: wp eval-file tests/empty-store-webhook-test.php
// Coinsnap answers the webhook list of a store without webhooks with 400 {"message":"No webhooks found."},
// not with 200 []. That reply means "no webhook", so the webhook must be created. Other errors stay errors.
if (!defined('ABSPATH')) { exit; }

$failures = 0;
$check = function (bool $ok, string $label) use (&$failures) {
    echo ($ok ? 'PASS ' : 'FAIL ') . $label . "\n";
    if (!$ok) { $failures++; }
};

$calls = [];
$listStatus = 400;
$fake = function ($pre, $args, $url) use (&$calls, &$listStatus) {
    $method = $args['method'] ?? 'GET';
    $calls[] = $method . ' ' . $url;
    $reply = function ($body, $code = 200) {
        return ['headers' => new \WpOrg\Requests\Utility\CaseInsensitiveDictionary(['content-type' => 'application/json']),
            'body' => wp_json_encode($body), 'response' => ['code' => $code, 'message' => ''], 'cookies' => [], 'filename' => null];
    };
    if (preg_match('~/webhooks$~', $url) && $method === 'GET') {
        return $listStatus === 400 ? $reply(['message' => 'No webhooks found.'], 400) : $reply(['message' => 'error'], $listStatus);
    }
    if (preg_match('~/webhooks$~', $url) && $method === 'POST') {
        $sent = json_decode((string) $args['body'], true);
        return $reply(['id' => '7', 'secret' => $sent['secret'] ?? 's', 'url' => $sent['url'] ?? '', 'events' => ['New']]);
    }
    return $reply(['storeId' => 'fake-store', 'name' => 'Store']);
};
add_filter('pre_http_request', $fake, 10, 3);

$secretsBefore = get_option(Coinsnap_GiveWP_Security::SECRETS_OPTION);
$legacyBefore = get_option(Coinsnap_GiveWP_Security::LEGACY_WEBHOOK);
delete_option(Coinsnap_GiveWP_Security::SECRETS_OPTION);
$cfg = ['provider' => 'coinsnap', 'url' => 'https://app.coinsnap.io', 'store_id' => 'fake-store', 'api_key' => 'fake-key'];

$posted = function () use (&$calls) {
    return count(array_filter($calls, function ($c) { return strpos($c, 'POST ') === 0 && substr($c, -9) === '/webhooks'; }));
};

// 1. A store without webhooks (400 "No webhooks found."): the webhook is created and its secret stored.
$check(Coinsnap_GiveWP_Security::register_webhook($cfg) === true, 'empty store: register_webhook succeeds');
$check($posted() === 1, 'empty store: one webhook is created');
$check(Coinsnap_GiveWP_Security::has_webhook($cfg), 'empty store: a donation sees a connected webhook afterwards');

// 2. Real API errors on the list are still errors: nothing is created, no secret is stored.
foreach ([401, 429, 500] as $status) {
    delete_option(Coinsnap_GiveWP_Security::SECRETS_OPTION);
    $calls = [];
    $listStatus = $status;
    $check(Coinsnap_GiveWP_Security::register_webhook($cfg) === false, $status . ' on the list: register_webhook fails');
    $check($posted() === 0 && !Coinsnap_GiveWP_Security::has_webhook($cfg), $status . ' on the list: no webhook is created');
}
// 3. BTCPay never answers its list with 400 for "empty": there it stays an error.
delete_option(Coinsnap_GiveWP_Security::SECRETS_OPTION);
$calls = [];
$listStatus = 400;
$btcpay = ['provider' => 'btcpay', 'url' => 'https://btcpay.example', 'store_id' => 'fake-store', 'api_key' => 'fake-key'];
$check(Coinsnap_GiveWP_Security::register_webhook($btcpay) === false && $posted() === 0, 'btcpay: 400 on the list stays an error');

remove_filter('pre_http_request', $fake, 10);
if ($secretsBefore === false) { delete_option(Coinsnap_GiveWP_Security::SECRETS_OPTION); } else { update_option(Coinsnap_GiveWP_Security::SECRETS_OPTION, $secretsBefore, false); }
if ($legacyBefore !== false) { update_option(Coinsnap_GiveWP_Security::LEGACY_WEBHOOK, $legacyBefore, false); }

echo $failures === 0 ? "ALL PASSED\n" : "FAILURES: {$failures}\n";
if ($failures > 0) { exit(1); }
