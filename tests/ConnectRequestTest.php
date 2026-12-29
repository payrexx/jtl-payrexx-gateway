<?php

declare(strict_types=1);

/**
 * PP-22775 - The connect request of the backend tab stores the credentials only with the token of the admin session.
 * Drives the REAL PayrexxBackendTabRenderer with JTL stubs. The handler ends with exit(), so every case runs in its own
 * PHP process.
 *
 * Run:
 *   php tests/ConnectRequestTest.php
 */

namespace JTL\Plugin {
    interface PluginInterface {}
}

namespace JTL\DB {
    interface DbInterface {}
}

namespace JTL\Smarty {
    class JTLSmarty {}
}

namespace JTL {
    class Shop
    {
        public static function Container() { return new self(); }
        public function getDB() { return $this; }
        public function getCache() { return $this; }
        public function flushTags(array $tags) { $GLOBALS['px_stored']['flushed'] = $tags; }
        public function update($table, $keys, $values, $row) { $GLOBALS['px_stored'][$values[1]] = $row->cWert; }
    }
}

namespace JTL\Helpers {
    class Form
    {
        // Same rules as JTL-Shop 5
        public static function validateToken(?string $token = null): bool
        {
            $token = $token ?? $_POST['jtl_token'] ?? $_GET['token'] ?? null;
            return isset($_SESSION['jtl_token']) && $token !== null && hash_equals($_SESSION['jtl_token'], $token);
        }
    }
}

namespace {
    class PxInput
    {
        public static string $body = '';
        public $context;
        private int $position = 0;
        public function stream_open($path) { return $path === 'php://input'; }
        public function stream_read($count) { $data = substr(self::$body, $this->position, $count); $this->position += strlen($data); return $data; }
        public function stream_eof() { return $this->position >= strlen(self::$body); }
        public function stream_stat() { return []; }
    }

    class PxPlugin implements \JTL\Plugin\PluginInterface, \JTL\DB\DbInterface
    {
        public function getConfig() { return $this; }
        public function getValue($name) { return 'old'; }
        public function getID() { return 1; }
    }

    if (isset($argv[1])) {
        [$body, $contentType] = json_decode($argv[1], true);
        PxInput::$body = $body;
        $_SESSION = ['jtl_token' => 'session-token'];
        $_SERVER['CONTENT_TYPE'] = $contentType;
        $_GET = ['act' => 'connect'];
        $GLOBALS['px_stored'] = [];
        define('CACHING_GROUP_PLUGIN', 'plgn');
        register_shutdown_function(fn() => print('|' . json_encode($GLOBALS['px_stored'])));
        require __DIR__ . '/../jtl_payrexx/adminmenu/PayrexxBackendTabRenderer.php';
        stream_wrapper_unregister('php');
        stream_wrapper_register('php', PxInput::class);
        $plugin = new PxPlugin();
        (new \Plugin\jtl_payrexx\adminmenu\PayrexxBackendTabRenderer($plugin, $plugin))
            ->renderPayrexxTabs('validate_configuration', 1, new \JTL\Smarty\JTLSmarty());
        exit;
    }

    $passed = $failed = 0;
    function test(string $name, bool $stored, array $data, string $contentType = 'application/json'): void
    {
        global $passed, $failed;
        $data += ['payrexx_instance' => 'shop', 'payrexx_api_key' => 'key'];
        $case = json_encode([json_encode($data), $contentType]);
        $output = (string) shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' ' . escapeshellarg($case));
        [$response, $values] = explode('|', $output) + ['', ''];
        $ok = json_decode($values, true) === ($stored ? ['payrexx_instance' => 'shop', 'payrexx_api_key' => 'key', 'flushed' => ['plgn_1']] : [])
            && isset(json_decode($response, true)['success']) === $stored;
        $ok ? $passed++ : $failed++;
        echo ($ok ? '  PASS  ' : '  FAIL  ') . $name . ($ok ? '' : "\n        -> $output") . "\n";
    }

    test('token of the session => stored', true, ['jtl_token' => 'session-token']);
    test('content type with charset => stored', true, ['jtl_token' => 'session-token'], 'application/json; charset=utf-8');
    test('no token => rejected', false, []);
    test('other token => rejected', false, ['jtl_token' => 'other-token']);
    test('empty token => rejected', false, ['jtl_token' => '']);
    test('token that is not a string => rejected', false, ['jtl_token' => ['session-token']]);
    test('other content type => rejected', false, ['jtl_token' => 'session-token'], 'text/plain');
    test('token without an instance => rejected', false, ['jtl_token' => 'session-token', 'payrexx_instance' => '']);

    echo "\n$passed passed, $failed failed\n";
    exit($failed > 0 ? 1 : 0);
}
