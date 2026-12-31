<?php
/**
 * Compatibility tests, run with `wp eval-file tests/compat.php`.
 * Run on a disposable site only: content and settings are created.
 * No real request is sent to Cloudflare: API responses are mocked.
 */
defined('ABSPATH') || exit(1);

$failures = 0;
$check = static function ($label, $ok, $detail = null) use (&$failures) {
    echo ($ok ? '  ok     ' : '  FAIL   ') . $label . "\n";
    if (!$ok) {
        $failures++;
        if ($detail !== null) echo '           got: ' . wp_json_encode($detail, JSON_UNESCAPED_UNICODE) . "\n";
    }
};
// A missing dependency is a failure, unless C2B_ALLOW_MISSING=1 (local runs).
$requires = static function ($name, $present) use ($check) {
    if (!$present && getenv('C2B_ALLOW_MISSING')) {
        echo "  skipped $name is missing\n";
        return false;
    }
    $check("$name is active", $present);
    return $present;
};
$guard = static function ($title, callable $test) use ($check) {
    echo "\n$title\n";
    try {
        $test();
    } catch (\Throwable $e) {
        $check('runs without error', false, get_class($e) . ': ' . $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ')');
    }
};

echo 'WordPress ' . get_bloginfo('version') . ' · PHP ' . PHP_VERSION . "\n";
require_once ABSPATH . 'wp-admin/includes/plugin.php';
foreach (get_plugins() as $file => $data) {
    if (is_plugin_active($file)) echo "  {$data['Name']} {$data['Version']}\n";
}

$guard('Plugin', static function () use ($check) {
    $check('create2be-cloudflare-refresh is active', is_plugin_active('create2be-cloudflare-refresh/create2be-cloudflare-refresh.php'));
});

$guard('WP-Optimize', static function () use ($check, $requires) {
    if (!$requires('WP-Optimize', function_exists('WP_Optimize'))) return;
    $check('get_page_cache() exists', method_exists(WP_Optimize(), 'get_page_cache'));
    $cache = WP_Optimize()->get_page_cache();
    $check('is_enabled() exists', method_exists($cache, 'is_enabled'));
    $check('purge() exists', method_exists($cache, 'purge'));
    $check('the purge reports no refusal', false !== $cache->purge());
});

$guard('Cloudflare', static function () use ($check, $requires) {
    if (!$requires('Cloudflare', class_exists('\Cloudflare\APO\WordPress\Hooks'))) return;
    update_option('cloudflare_cached_domain_name', 'example.com');
    update_option('cloudflare_api_email', 'test@example.com');
    update_option('cloudflare_api_key', str_repeat('0', 37));
    update_option('plugin_specific_cache', ['id' => 'plugin_specific_cache', 'value' => 'on']);

    $calls = [];
    $purge_status = 200;
    $mock = static function ($pre, $args, $url) use (&$calls, &$purge_status) {
        if ('api.cloudflare.com' !== wp_parse_url($url, PHP_URL_HOST)) return $pre;
        $purge = str_contains($url, '/purge_cache');
        $code = $purge ? $purge_status : 200;
        $calls[] = [$args['method'], (string) wp_parse_url($url, PHP_URL_PATH), $args['body'] ?? null];
        $body = $code === 200
            ? ['success' => true, 'errors' => [], 'messages' => [], 'result' => $purge ? ['id' => 'zone1'] : [['id' => 'zone1', 'name' => 'example.com']]]
            : ['success' => false, 'errors' => [['code' => 1, 'message' => 'Mocked refusal']], 'result' => null];
        $response = ['headers' => [], 'body' => wp_json_encode($body), 'response' => ['code' => $code, 'message' => $code === 200 ? 'OK' : 'Forbidden'], 'cookies' => [], 'filename' => null];
        // WordPress does not fire this hook when the response is mocked.
        do_action('http_api_debug', $response, 'response', 'Mock', $args, $url);
        return $response;
    };
    add_filter('pre_http_request', $mock, 10, 3);
    $purges = static function () use (&$calls) {
        return array_values(array_filter($calls, static fn($c) => str_ends_with($c[1], '/purge_cache')));
    };

    wp_insert_post(['post_title' => 'Draft', 'post_status' => 'draft']);
    $check('a draft does not schedule a purge', !has_action('shutdown', ['C2B_Cloudflare_Refresh', 'purge']));
    wp_insert_post(['post_title' => 'Published', 'post_status' => 'publish']);
    $check('publishing schedules the purge', (bool) has_action('shutdown', ['C2B_Cloudflare_Refresh', 'purge']));

    $calls = [];
    C2B_Cloudflare_Refresh::purge();
    $sent = $purges();
    $check('a full purge is sent to Cloudflare', count($sent) === 1 && str_contains((string) $sent[0][2], 'purge_everything'), $calls);
    $errors = get_option('c2b_cloudflare_refresh_errors')['errors'] ?? [];
    $check('no Cloudflare error after a successful purge', !isset($errors['Cloudflare']), $errors);

    $purge_status = 403;
    C2B_Cloudflare_Refresh::purge();
    $errors = get_option('c2b_cloudflare_refresh_errors')['errors'] ?? [];
    $check('a Cloudflare refusal is reported', str_contains($errors['Cloudflare'] ?? '', 'HTTP 403'), $errors);

    $purge_status = 200;
    update_option('plugin_specific_cache', ['id' => 'plugin_specific_cache', 'value' => 'off']);
    C2B_Cloudflare_Refresh::purge();
    $errors = get_option('c2b_cloudflare_refresh_errors')['errors'] ?? [];
    $check('a disabled setting is reported', str_contains($errors['Cloudflare'] ?? '', 'désactivée'), $errors);

    remove_action('shutdown', ['C2B_Cloudflare_Refresh', 'purge'], PHP_INT_MAX);
    delete_option('c2b_cloudflare_refresh_errors');
});

$guard('Updates', static function () use ($check) {
    $file = 'create2be-cloudflare-refresh/create2be-cloudflare-refresh.php';
    $installed = get_plugin_data(WP_PLUGIN_DIR . "/$file", false, false);
    $check('Update URI header matches the repository', $installed['UpdateURI'] === Create2be\CloudflareRefresh\Updates\REPOSITORY, $installed['UpdateURI']);

    // WordPress.org and GitHub are simulated.
    $reply = null;
    $asked = [];
    $mock = static function ($value, $request, $url) use (&$reply, &$asked) {
        $answer = static fn($code, $body) => ['headers' => [], 'body' => $body, 'response' => ['code' => $code, 'message' => ''], 'cookies' => [], 'filename' => null];
        if (str_contains($url, 'api.wordpress.org')) return $answer(200, '{"plugins":[],"translations":[],"no_update":[]}');
        if (strpos($url, Create2be\CloudflareRefresh\Updates\REPOSITORY . '/') !== 0) return $answer(404, ''); // Other plugins.
        $asked[] = [$url, $request['user-agent']];
        return is_array($reply) ? $answer(200, wp_json_encode($reply)) : $answer(404, 'Not Found');
    };
    add_filter('pre_http_request', $mock, 10, 3);
    $updates = static function ($release) use (&$reply, $file) {
        $reply = $release;
        delete_site_transient('update_plugins');
        wp_update_plugins();
        $found = get_site_transient('update_plugins');
        return [$found->response[$file] ?? null, $found->no_update[$file] ?? null];
    };
    $release = ['version' => '99.1.0', 'requires' => '6.7', 'requires_php' => '8.2', 'tested' => '7.2'];

    [$new] = $updates($release);
    $check('new version offered', ($new->new_version ?? '') === '99.1.0', $new);
    $check('package taken from the repository', ($new->package ?? '') === Create2be\CloudflareRefresh\Updates\REPOSITORY . '/releases/download/99.1.0/create2be-cloudflare-refresh.zip', $new);
    $check('site address not disclosed', $asked === [[Create2be\CloudflareRefresh\Updates\REPOSITORY . '/releases/latest/download/update.json', 'WordPress']], $asked);
    [$new, $same] = $updates(['version' => $installed['Version']] + $release);
    $check('current version: nothing offered', $new === null && $same !== null, [$new, $same]);
    $check('release not found: nothing offered', $updates(null)[0] === null);
    $check('invalid release file: nothing offered', $updates(['version' => '99/../x'] + $release)[0] === null && $updates(['version' => '99.1.0'])[0] === null);
    $check('other GitHub plugins unaffected', apply_filters('update_plugins_github.com', false, ['UpdateURI' => 'https://github.com/other/plugin'], 'other/other.php', []) === false);

    require_once ABSPATH . 'wp-admin/includes/plugin-install.php';
    $reply = $release;
    $details = plugins_api('plugin_information', ['slug' => 'create2be-cloudflare-refresh']);
    $check('details window', !is_wp_error($details) && $details->version === '99.1.0', $details);
    remove_filter('pre_http_request', $mock);
    delete_site_transient('update_plugins');
});

echo $failures ? "\n$failures failure(s).\n" : "\nAll tests passed.\n";
if ($failures) exit(1);
