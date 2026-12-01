#!/usr/bin/env php
<?php
/**
 * OpenCart 3.0.3.9 container maintenance.
 *
 * Reads an existing config.php without rewriting it, and upgrades the
 * database once. Credentials and DIR_STORAGE stay as the shop saved them.
 */

const OPENCART_VERSION = '3.0.3.9';
const LOCK_PREFIX = 'oc3039_';
const HTML_ROOT = '/var/www/html/';
const CONFIG_FILE = HTML_ROOT . 'config.php';
const MARKER_KEY = 'config_docker_opencart_version';
const CORE_PHP8_REPAIR_CODE = 'opencart-php8-repair';
const CORE_PHP8_REPAIR_XML = '/usr/local/share/opencart/opencart-php8-repair.ocmod.xml';
const AAM_PHP8_REPAIR_CODE = 'AAM-php8-repair';
const AAM_PHP8_REPAIR_XML = '/usr/local/share/opencart/aam-php8-repair.ocmod.xml';

function fail(string $message, int $code = 1): void
{
    fwrite(STDERR, $message . PHP_EOL);
    exit($code);
}

function warn(string $message): void
{
    fwrite(STDERR, 'WARNING: ' . $message . PHP_EOL);
}

function config_define_names(): array
{
    return [
        'DB_DRIVER',
        'DB_HOSTNAME',
        'DB_USERNAME',
        'DB_PASSWORD',
        'DB_DATABASE',
        'DB_PORT',
        'DB_PREFIX',
        'DB_SSL_KEY',
        'DB_SSL_CERT',
        'DB_SSL_CA',
        'DIR_OPENCART',
        'DIR_SYSTEM',
        'DIR_STORAGE',
        'DIR_IMAGE',
    ];
}

function decode_php_string_token(string $raw): ?string
{
    $len = strlen($raw);
    if ($len < 2) {
        return null;
    }
    $quote = $raw[0];
    if (($quote !== "'" && $quote !== '"') || $raw[$len - 1] !== $quote) {
        return null;
    }
    $inner = substr($raw, 1, -1);
    if ($quote === "'") {
        return preg_replace('/\\\\([\\\\\'])/', '$1', $inner);
    }

    return preg_replace_callback('/\\\\([nrtvfe\\\\"$])/', static function (array $match): string {
        return match ($match[1]) {
            'n' => "\n",
            'r' => "\r",
            't' => "\t",
            'v' => "\v",
            'f' => "\f",
            'e' => "\e",
            '\\' => '\\',
            '"' => '"',
            '$' => '$',
            default => $match[0],
        };
    }, $inner);
}

function split_tokens_top_level(array $tokens, string $delimiter, ?int $tokenId = null): array
{
    $groups = [];
    $current = [];
    $depth = 0;

    foreach ($tokens as $tok) {
        if ($tok === '(' || $tok === '[') {
            $depth++;
            $current[] = $tok;
            continue;
        }
        if ($tok === ')' || $tok === ']') {
            $depth--;
            $current[] = $tok;
            continue;
        }
        $isMatch = false;
        if ($depth === 0) {
            if ($tokenId !== null) {
                $isMatch = is_array($tok) && $tok[0] === $tokenId;
            } else {
                $isMatch = $tok === $delimiter;
            }
        }
        if ($isMatch) {
            $groups[] = $current;
            $current = [];
        } else {
            $current[] = $tok;
        }
    }
    $groups[] = $current;
    return $groups;
}

function eval_static_tokens(array $tokens, string $file, array $constants): string|false|null
{
    if ($tokens === []) {
        return null;
    }

    // Strip redundant outer parentheses: ( expr )
    while (count($tokens) >= 2 && $tokens[0] === '(' && $tokens[count($tokens) - 1] === ')') {
        $depth = 0;
        $wrapsAll = true;
        $last = count($tokens) - 1;
        for ($i = 0; $i < $last; $i++) {
            if ($tokens[$i] === '(') {
                $depth++;
            } elseif ($tokens[$i] === ')') {
                $depth--;
                if ($depth === 0) {
                    $wrapsAll = false;
                    break;
                }
            }
        }
        if (!$wrapsAll) {
            break;
        }
        $tokens = array_slice($tokens, 1, -1);
    }

    // Null coalescing: expr1 ?? expr2
    $coalesceParts = split_tokens_top_level($tokens, '??', T_COALESCE);
    if (count($coalesceParts) > 1) {
        foreach ($coalesceParts as $part) {
            $val = eval_static_tokens($part, $file, $constants);
            if ($val !== null) {
                return $val;
            }
        }
        return null;
    }

    // Short ternary: expr1 ?: expr2
    $depth = 0;
    for ($i = 0, $n = count($tokens); $i < $n - 1; $i++) {
        if ($tokens[$i] === '(' || $tokens[$i] === '[') {
            $depth++;
        } elseif ($tokens[$i] === ')' || $tokens[$i] === ']') {
            $depth--;
        } elseif ($depth === 0 && $tokens[$i] === '?' && $tokens[$i + 1] === ':') {
            $left = eval_static_tokens(array_slice($tokens, 0, $i), $file, $constants);
            if ($left !== null && $left !== false && $left !== '') {
                return $left;
            }
            return eval_static_tokens(array_slice($tokens, $i + 2), $file, $constants);
        }
    }

    // String concatenation: expr1 . expr2
    $concatParts = split_tokens_top_level($tokens, '.');
    if (count($concatParts) > 1) {
        $result = '';
        foreach ($concatParts as $part) {
            $val = eval_static_tokens($part, $file, $constants);
            if ($val === null) {
                return null;
            }
            $result .= $val === false ? '' : $val;
        }
        return $result;
    }

    // Single token literals and constants
    if (count($tokens) === 1) {
        $tok = $tokens[0];
        if (!is_array($tok)) {
            return null;
        }
        return match ($tok[0]) {
            T_CONSTANT_ENCAPSED_STRING => decode_php_string_token($tok[1]),
            T_LNUMBER, T_DNUMBER => $tok[1],
            T_DIR => dirname($file),
            T_FILE => $file,
            T_STRING => (static function (string $name) use ($constants): string|false|null {
                $lower = strtolower($name);
                if ($lower === 'true') {
                    return '1';
                }
                if ($lower === 'false') {
                    return false;
                }
                if ($lower === 'null') {
                    return null;
                }
                if ($name === 'DIRECTORY_SEPARATOR') {
                    return '/';
                }
                if (array_key_exists($name, $constants)) {
                    return $constants[$name];
                }
                if ($name === 'DIR_OPENCART') {
                    return HTML_ROOT;
                }
                return null;
            })($tok[1]),
            default => null,
        };
    }

    // Superglobal array access: $_ENV['KEY'] or $_SERVER['KEY']
    if (
        count($tokens) === 4
        && is_array($tokens[0]) && $tokens[0][0] === T_VARIABLE
        && ($tokens[0][1] === '$_ENV' || $tokens[0][1] === '$_SERVER')
        && $tokens[1] === '['
        && $tokens[3] === ']'
    ) {
        $key = eval_static_tokens([$tokens[2]], $file, $constants);
        if (!is_string($key) || $key === '') {
            return null;
        }
        $val = getenv($key);
        return $val === false ? null : $val;
    }

    // Safe static function calls: dirname(), realpath(), rtrim(), ltrim(), trim(), getenv()
    $start = 0;
    if (is_array($tokens[0]) && $tokens[0][0] === T_NS_SEPARATOR) {
        $start = 1;
    }
    if (
        isset($tokens[$start], $tokens[$start + 1])
        && is_array($tokens[$start]) && $tokens[$start][0] === T_STRING
        && $tokens[$start + 1] === '('
        && $tokens[count($tokens) - 1] === ')'
    ) {
        $fn = strtolower($tokens[$start][1]);
        $inner = array_slice($tokens, $start + 2, -1);
        $args = split_tokens_top_level($inner, ',');
        $evaluated = [];
        foreach ($args as $arg) {
            if ($arg === []) {
                continue;
            }
            $val = eval_static_tokens($arg, $file, $constants);
            if ($val === null) {
                return null;
            }
            $evaluated[] = $val === false ? '' : $val;
        }
        if ($fn === 'dirname' && count($evaluated) >= 1) {
            $levels = isset($evaluated[1]) ? max(1, (int) $evaluated[1]) : 1;
            return dirname($evaluated[0], $levels);
        }
        if ($fn === 'realpath' && count($evaluated) === 1) {
            $real = realpath($evaluated[0]);
            return $real === false ? $evaluated[0] : $real;
        }
        if ($fn === 'rtrim' && count($evaluated) >= 1) {
            return isset($evaluated[1]) ? rtrim($evaluated[0], $evaluated[1]) : rtrim($evaluated[0]);
        }
        if ($fn === 'ltrim' && count($evaluated) >= 1) {
            return isset($evaluated[1]) ? ltrim($evaluated[0], $evaluated[1]) : ltrim($evaluated[0]);
        }
        if ($fn === 'trim' && count($evaluated) >= 1) {
            return isset($evaluated[1]) ? trim($evaluated[0], $evaluated[1]) : trim($evaluated[0]);
        }
        if ($fn === 'getenv' && count($evaluated) === 1) {
            $envVal = getenv($evaluated[0]);
            return $envVal === false ? null : $envVal;
        }
    }

    return null;
}

function parse_config_defines(string $file): array
{
    if (!is_file($file)) {
        return [];
    }

    $source = file_get_contents($file);
    if ($source === false) {
        return [];
    }

    $rawTokens = @token_get_all($source);
    $tokens = [];
    foreach ($rawTokens as $tok) {
        if (is_array($tok) && in_array($tok[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
            continue;
        }
        $tokens[] = $tok;
    }

    $constants = [];
    $count = count($tokens);
    for ($i = 0; $i < $count; $i++) {
        $tok = $tokens[$i];
        if (!is_array($tok) || $tok[0] !== T_STRING || strtolower($tok[1]) !== 'define') {
            continue;
        }
        if ($i > 0 && is_array($tokens[$i - 1]) && in_array($tokens[$i - 1][0], [T_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION], true)) {
            continue;
        }
        if (!isset($tokens[$i + 1]) || $tokens[$i + 1] !== '(') {
            continue;
        }

        $depth = 0;
        $end = -1;
        for ($j = $i + 1; $j < $count; $j++) {
            if ($tokens[$j] === '(') {
                $depth++;
            } elseif ($tokens[$j] === ')') {
                $depth--;
                if ($depth === 0) {
                    $end = $j;
                    break;
                }
            }
        }
        if ($end === -1) {
            continue;
        }

        $argTokens = array_slice($tokens, $i + 2, $end - ($i + 2));
        $args = split_tokens_top_level($argTokens, ',');
        if (count($args) < 2) {
            $i = $end;
            continue;
        }

        $name = eval_static_tokens($args[0], $file, $constants);
        if (!is_string($name) || !preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $name)) {
            $i = $end;
            continue;
        }

        if (!array_key_exists($name, $constants)) {
            $val = eval_static_tokens($args[1], $file, $constants);
            if ($val !== null) {
                $constants[$name] = $val === false ? '' : $val;
            }
        }

        $i = $end;
    }

    return $constants;
}

function load_store_config(): void
{
    if (!is_file(CONFIG_FILE)) {
        return;
    }

    $allowed = array_flip(config_define_names());
    $defines = parse_config_defines(CONFIG_FILE);
    foreach ($defines as $name => $value) {
        if (!isset($allowed[$name]) || defined($name)) {
            continue;
        }
        define($name, $value);
    }
}

function db_value(string $name, ?string $env = null, string $default = ''): string
{
    if (defined($name)) {
        return (string) constant($name);
    }
    if ($env !== null && getenv($env) !== false) {
        return (string) getenv($env);
    }
    return $default;
}

function store_configured(): bool
{
    load_store_config();
    return db_value('DB_HOSTNAME') !== '' && db_value('DB_USERNAME') !== '';
}

function connection_settings(): array
{
    load_store_config();

    $prefix = db_value('DB_PREFIX', 'DB_PREFIX', 'oc_');
    if (!preg_match('/^[A-Za-z0-9_]+$/', $prefix)) {
        fail('Refusing database prefix that is not alphanumeric');
    }

    return [
        'driver' => db_value('DB_DRIVER', 'DB_DRIVER', 'mysqli'),
        'hostname' => db_value('DB_HOSTNAME', 'DB_HOSTNAME', 'mysql'),
        'username' => db_value('DB_USERNAME', 'DB_USERNAME', 'root'),
        'password' => db_value('DB_PASSWORD', 'DB_PASSWORD', ''),
        'database' => db_value('DB_DATABASE', 'DB_DATABASE', ''),
        'port' => (int) db_value('DB_PORT', 'DB_PORT', '3306'),
        'prefix' => $prefix,
        'ssl_key' => db_value('DB_SSL_KEY', 'DB_SSL_KEY', ''),
        'ssl_cert' => db_value('DB_SSL_CERT', 'DB_SSL_CERT', ''),
        'ssl_ca' => db_value('DB_SSL_CA', 'DB_SSL_CA', ''),
    ];
}

function is_forbidden_storage_path(string $path): bool
{
    $normalized = rtrim($path, '/');
    if ($normalized === '' || !str_starts_with($normalized, '/') || str_contains($normalized, '/..') || str_contains($normalized, '../')) {
        return true;
    }
    $forbiddenExact = [
        '/', '/bin', '/boot', '/dev', '/etc', '/home', '/lib', '/lib64',
        '/media', '/mnt', '/opt', '/proc', '/root', '/run', '/sbin',
        '/srv', '/sys', '/tmp', '/usr', '/var', '/var/lib', '/var/log',
        '/var/run', '/var/www', '/var/www/html',
    ];
    if (in_array($normalized, $forbiddenExact, true)) {
        return true;
    }
    $forbiddenPrefixes = [
        '/bin/', '/boot/', '/dev/', '/etc/', '/lib/', '/lib64/',
        '/proc/', '/root/', '/run/', '/sbin/', '/sys/', '/usr/',
        '/var/lib/', '/var/run/',
    ];
    foreach ($forbiddenPrefixes as $prefix) {
        if (str_starts_with($normalized . '/', $prefix)) {
            return true;
        }
    }
    return false;
}

function storage_path(): string
{
    static $warned = false;
    load_store_config();
    $path = HTML_ROOT . 'system/storage/';
    if (defined('DIR_STORAGE') && DIR_STORAGE !== '') {
        $candidate = rtrim((string) DIR_STORAGE, '/') . '/';
        if (is_forbidden_storage_path($candidate)) {
            if (!$warned) {
                warn('Refusing unsafe DIR_STORAGE path (' . $candidate . '). Falling back to ' . $path);
                $warned = true;
            }
            return $path;
        }
        return $candidate;
    }
    return $path;
}

function connect(array $settings, bool $selectDatabase): mysqli
{
    $database = $selectDatabase ? $settings['database'] : '';
    mysqli_report(MYSQLI_REPORT_OFF);
    $link = mysqli_init();
    if (!$link instanceof mysqli) {
        throw new RuntimeException('Could not initialize mysqli');
    }

    $flags = 0;
    $sslKey = (string) ($settings['ssl_key'] ?? '');
    $sslCert = (string) ($settings['ssl_cert'] ?? '');
    $sslCa = (string) ($settings['ssl_ca'] ?? '');
    if ($sslKey !== '' || $sslCert !== '' || $sslCa !== '') {
        $link->ssl_set(
            $sslKey !== '' ? $sslKey : null,
            $sslCert !== '' ? $sslCert : null,
            $sslCa !== '' ? $sslCa : null,
            null,
            null
        );
        $flags |= MYSQLI_CLIENT_SSL;
    }

    $connected = @$link->real_connect(
        $settings['hostname'],
        $settings['username'],
        $settings['password'],
        $database,
        $settings['port'],
        null,
        $flags
    );
    if (!$connected || $link->connect_errno) {
        throw new RuntimeException($link->connect_error ?: 'Database connection failed');
    }
    $link->set_charset('utf8mb4');
    return $link;
}

function export_env(string $path): void
{
    if (!store_configured()) {
        fail('config.php has no database hostname and username');
    }

    $settings = connection_settings();
    $lines = [
        'DB_DRIVER=' . escapeshellarg($settings['driver']),
        'DB_HOSTNAME=' . escapeshellarg($settings['hostname']),
        'DB_USERNAME=' . escapeshellarg($settings['username']),
        'DB_PASSWORD=' . escapeshellarg($settings['password']),
        'DB_DATABASE=' . escapeshellarg($settings['database']),
        'DB_PORT=' . escapeshellarg((string) $settings['port']),
        'DB_PREFIX=' . escapeshellarg($settings['prefix']),
        'DIR_STORAGE=' . escapeshellarg(storage_path()),
    ];
    if ($settings['ssl_key'] !== '') {
        $lines[] = 'DB_SSL_KEY=' . escapeshellarg($settings['ssl_key']);
    }
    if ($settings['ssl_cert'] !== '') {
        $lines[] = 'DB_SSL_CERT=' . escapeshellarg($settings['ssl_cert']);
    }
    if ($settings['ssl_ca'] !== '') {
        $lines[] = 'DB_SSL_CA=' . escapeshellarg($settings['ssl_ca']);
    }
    if (file_put_contents($path, implode(PHP_EOL, $lines) . PHP_EOL) === false) {
        fail('Could not write ' . $path);
    }
    chmod($path, 0600);
}

function tables_exist(): bool
{
    $settings = connection_settings();
    if ($settings['database'] === '' || $settings['hostname'] === '' || $settings['username'] === '') {
        return false;
    }

    try {
        $link = connect($settings, true);
    } catch (Throwable $exception) {
        return false;
    }

    $table = $settings['prefix'] . 'user';
    $sql = "SHOW TABLES LIKE '" . $link->real_escape_string($table) . "'";
    $result = $link->query($sql);
    $found = $result instanceof mysqli_result && $result->num_rows > 0;
    $link->close();
    return $found;
}

function marker_value(mysqli $link, string $prefix): string
{
    $table = '`' . $prefix . 'setting`';
    $key = $link->real_escape_string(MARKER_KEY);
    $sql = "SELECT `value` FROM {$table} WHERE `key` = '{$key}' AND `code` = 'config' ORDER BY setting_id DESC LIMIT 1";
    $result = $link->query($sql);
    if (!$result instanceof mysqli_result || $result->num_rows < 1) {
        return '';
    }
    $row = $result->fetch_assoc();
    return isset($row['value']) ? (string) $row['value'] : '';
}

function write_marker(mysqli $link, string $prefix): void
{
    $table = '`' . $prefix . 'setting`';
    $key = $link->real_escape_string(MARKER_KEY);
    $version = $link->real_escape_string(OPENCART_VERSION);
    $link->query("DELETE FROM {$table} WHERE `key` = '{$key}'");
    $insert = "INSERT INTO {$table} SET `store_id` = '0', `code` = 'config', `key` = '{$key}', `value` = '{$version}', `serialized` = '0'";
    if (!$link->query($insert)) {
        fail('Could not record the upgrade version: ' . $link->error);
    }
}

function modification_snapshot_file(): string
{
    return storage_path() . '.docker-enabled-modifications';
}

function read_modification_snapshot(): array
{
    $file = modification_snapshot_file();
    if (!is_file($file)) {
        return [];
    }
    $decoded = json_decode((string) file_get_contents($file), true);
    if (!is_array($decoded)) {
        return [];
    }
    $rows = [];
    foreach ($decoded as $row) {
        if (!is_array($row) || !isset($row['id'])) {
            continue;
        }
        $rows[] = [
            'id' => (int) $row['id'],
            'name' => isset($row['name']) ? (string) $row['name'] : '',
        ];
    }
    return $rows;
}

function pause_enabled_modifications(mysqli $link, string $prefix): void
{
    $exists = $link->query("SHOW TABLES LIKE '" . $link->real_escape_string($prefix . 'modification') . "'");
    if (!$exists instanceof mysqli_result || $exists->num_rows < 1) {
        return;
    }

    $modifications = '`' . $prefix . 'modification`';
    $found = $link->query("SELECT `modification_id`, `name` FROM {$modifications} WHERE `status` = 1");
    if (!$found instanceof mysqli_result) {
        fail('Could not read modification records: ' . $link->error);
    }
    $rows = [];
    while ($row = $found->fetch_assoc()) {
        $rows[] = [
            'id' => (int) $row['modification_id'],
            'name' => (string) $row['name'],
        ];
    }
    $encoded = json_encode($rows);
    if ($encoded === false || file_put_contents(modification_snapshot_file(), $encoded) === false) {
        fail('Could not record which modifications are enabled');
    }
    chmod(modification_snapshot_file(), 0640);
    if ($rows === []) {
        fwrite(STDOUT, 'No modifications are enabled' . PHP_EOL);
        return;
    }

    $ids = [];
    foreach ($rows as $row) {
        $ids[] = (string) $row['id'];
    }
    if (!$link->query("UPDATE {$modifications} SET `status` = 0 WHERE `modification_id` IN (" . implode(',', $ids) . ')')) {
        fail('Could not pause modifications: ' . $link->error);
    }
    foreach ($rows as $row) {
        fwrite(STDOUT, 'Paused modification ' . $row['name'] . PHP_EOL);
    }
}

function resume_modifications(?mysqli $link = null, ?string $prefix = null): void
{
    $file = modification_snapshot_file();
    if (!is_file($file)) {
        return;
    }
    $rows = read_modification_snapshot();
    $ownLink = false;
    if (!$link instanceof mysqli) {
        $settings = connection_settings();
        if ($settings['database'] === '') {
            fail('Database name is missing from config.php');
        }
        try {
            $link = connect($settings, true);
        } catch (Throwable $exception) {
            fail('Database connection failed: ' . $exception->getMessage());
        }
        $prefix = $settings['prefix'];
        $ownLink = true;
    }
    if ($rows !== []) {
        $ids = [];
        foreach ($rows as $row) {
            $ids[] = (string) $row['id'];
        }
        $modifications = '`' . $prefix . 'modification`';
        if (!$link->query("UPDATE {$modifications} SET `status` = 1 WHERE `modification_id` IN (" . implode(',', $ids) . ')')) {
            fail('Could not restore modifications: ' . $link->error);
        }
        foreach ($rows as $row) {
            fwrite(STDOUT, 'Restored modification ' . $row['name'] . PHP_EOL);
        }
    }
    unlink($file);
    if ($ownLink) {
        $link->close();
    }
}

function clear_directory(string $directory): void
{
    if (!is_dir($directory)) {
        mkdir($directory, 0775, true);
        return;
    }

    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($iterator as $item) {
        if ($item->isDir()) {
            rmdir($item->getPathname());
        } else {
            unlink($item->getPathname());
        }
    }
}

function dump_database(array $settings, string $destination): bool
{
    $command = [
        'mysqldump',
        '--host=' . $settings['hostname'],
        '--port=' . $settings['port'],
        '--user=' . $settings['username'],
        '--password=' . $settings['password'],
        '--single-transaction',
        '--quick',
        '--no-tablespaces',
        '--default-character-set=utf8mb4',
        '--routines',
        '--triggers',
    ];
    if (($settings['ssl_key'] ?? '') !== '') {
        $command[] = '--ssl-key=' . $settings['ssl_key'];
    }
    if (($settings['ssl_cert'] ?? '') !== '') {
        $command[] = '--ssl-cert=' . $settings['ssl_cert'];
    }
    if (($settings['ssl_ca'] ?? '') !== '') {
        $command[] = '--ssl-ca=' . $settings['ssl_ca'];
    }
    $command[] = $settings['database'];

    $pipes = [];
    $process = proc_open($command, [
        1 => ['file', $destination, 'w'],
        2 => ['pipe', 'w'],
    ], $pipes);

    if (!is_resource($process)) {
        warn('Could not start mysqldump. The schema upgrade will continue.');
        return false;
    }

    $error = stream_get_contents($pipes[2]);
    fclose($pipes[2]);
    $status = proc_close($process);
    if ($status !== 0 || !is_file($destination) || filesize($destination) === 0) {
        if (is_file($destination)) {
            unlink($destination);
        }
        $detail = trim((string) $error);
        warn('Database dump failed. The schema upgrade will continue.' . ($detail !== '' ? ' ' . $detail : ''));
        return false;
    }

    return true;
}

function define_install_paths(): void
{
    $storage = storage_path();
    if (!defined('DIR_SYSTEM')) {
        define('DIR_SYSTEM', HTML_ROOT . 'system/');
    }
    if (!defined('DIR_STORAGE')) {
        define('DIR_STORAGE', $storage);
    }
    if (!defined('DIR_OPENCART')) {
        define('DIR_OPENCART', HTML_ROOT);
    }
    if (!defined('DIR_APPLICATION')) {
        define('DIR_APPLICATION', HTML_ROOT . 'install/');
    }
    if (!defined('DIR_IMAGE')) {
        define('DIR_IMAGE', HTML_ROOT . 'image/');
    }
    if (!defined('DIR_LANGUAGE')) {
        define('DIR_LANGUAGE', DIR_APPLICATION . 'language/');
    }
    if (!defined('DIR_TEMPLATE')) {
        define('DIR_TEMPLATE', DIR_APPLICATION . 'view/template/');
    }
    if (!defined('DIR_CONFIG')) {
        define('DIR_CONFIG', DIR_SYSTEM . 'config/');
    }
    if (!defined('DIR_CACHE')) {
        define('DIR_CACHE', $storage . 'cache/');
    }
    if (!defined('DIR_LOGS')) {
        define('DIR_LOGS', $storage . 'logs/');
    }
    // Ignore the shop's compiled modification cache. Those files were built for
    // the old release and can refer to VERSION, which only index.php defines.
    if (!defined('DIR_MODIFICATION')) {
        $upgradeModification = '/tmp/opencart-upgrade-modification/';
        if (!is_dir($upgradeModification)) {
            mkdir($upgradeModification, 0775, true);
        }
        define('DIR_MODIFICATION', $upgradeModification);
    }
    if (!defined('DIR_DOWNLOAD')) {
        define('DIR_DOWNLOAD', $storage . 'download/');
    }
    if (!defined('DIR_SESSION')) {
        define('DIR_SESSION', $storage . 'session/');
    }
    if (!defined('DIR_UPLOAD')) {
        define('DIR_UPLOAD', $storage . 'upload/');
    }
    if (!defined('DIR_DATABASE')) {
        define('DIR_DATABASE', DIR_SYSTEM . 'database/');
    }
    if (!defined('HTTP_SERVER')) {
        define('HTTP_SERVER', 'http://localhost/install/');
    }
    if (!defined('HTTP_CATALOG')) {
        define('HTTP_CATALOG', 'http://localhost/');
    }
    if (!defined('HTTP_OPENCART')) {
        define('HTTP_OPENCART', 'http://localhost/');
    }
}

function config_define_value(string $file, string $name): ?string
{
    $defines = parse_config_defines($file);
    return array_key_exists($name, $defines) ? (string) $defines[$name] : null;
}

function admin_directory(): string
{
    $configs = glob(HTML_ROOT . '*/config.php');
    if ($configs === false) {
        return 'admin';
    }

    $html = realpath(rtrim(HTML_ROOT, '/'));
    $matches = [];
    foreach ($configs as $config) {
        if (config_define_value($config, 'DIR_CATALOG') === null && config_define_value($config, 'HTTP_CATALOG') === null) {
            continue;
        }

        $configFolder = basename(dirname($config));
        if (!preg_match('/^[A-Za-z0-9._-]+$/', $configFolder)) {
            continue;
        }

        $application = config_define_value($config, 'DIR_APPLICATION');
        if ($application === null || $application === '') {
            $folder = $configFolder;
        } else {
            $folder = basename(rtrim($application, '/'));
            if ($folder !== $configFolder) {
                continue;
            }
        }
        if (in_array($folder, ['catalog', 'system', 'image'], true)) {
            continue;
        }

        $realConfigDir = realpath(dirname($config));
        if ($html === false || $realConfigDir === false || dirname($realConfigDir) !== $html) {
            continue;
        }
        if ($application !== null && $application !== '') {
            $realApp = realpath(rtrim($application, '/'));
            if ($realApp === false || $realConfigDir !== $realApp) {
                continue;
            }
        }

        $matches[$folder] = $config;
    }

    if (count($matches) === 1) {
        return (string) array_key_first($matches);
    }
    if (count($matches) > 1) {
        warn('More than one admin config was found. Admin files will be copied to admin/.');
    }

    return 'admin';
}

function shop_config_paths(): array
{
    $paths = [HTML_ROOT . 'config.php'];
    $admin = HTML_ROOT . admin_directory() . '/config.php';
    if (is_file($admin)) {
        $paths[] = $admin;
    }

    return $paths;
}

function snapshot_configs(): array
{
    $copies = [];
    foreach (shop_config_paths() as $path) {
        if (!is_file($path)) {
            continue;
        }
        $copy = tempnam('/tmp', 'opencart-config-');
        if ($copy === false || !copy($path, $copy)) {
            fail('Could not snapshot ' . $path);
        }
        $copies[$path] = $copy;
    }
    return $copies;
}

function restore_configs(array $copies): void
{
    foreach ($copies as $path => $copy) {
        if (!is_file($copy)) {
            continue;
        }
        if (!copy($copy, $path)) {
            warn('Could not restore ' . $path . '. An upgrade model may have changed it.');
        }
        unlink($copy);
    }
}

function report_upgrade_failure(string $model, Throwable $exception): void
{
    $lines = [
        'Upgrade model ' . $model . ' failed.',
        get_class($exception) . ': ' . $exception->getMessage(),
        'File: ' . $exception->getFile() . ':' . $exception->getLine(),
        'Stack trace:',
        $exception->getTraceAsString(),
    ];
    fwrite(STDERR, implode(PHP_EOL, $lines) . PHP_EOL);
}

function config_problem(): string
{
    if (!is_file(CONFIG_FILE)) {
        return CONFIG_FILE . ' is missing';
    }
    load_store_config();
    $missing = [];
    if (db_value('DB_HOSTNAME') === '') {
        $missing[] = 'DB_HOSTNAME';
    }
    if (db_value('DB_USERNAME') === '') {
        $missing[] = 'DB_USERNAME';
    }
    if ($missing === []) {
        return '';
    }
    return CONFIG_FILE . ' is missing ' . implode(' and ', $missing);
}

function check_version_compatibility(string $current): void
{
    $current = trim($current);
    if ($current === '' || $current === OPENCART_VERSION) {
        return;
    }
    if (getenv('OPENCART_ALLOW_DOWNGRADE') === '1') {
        return;
    }

    $currentMajor = explode('.', $current)[0] ?? '';
    $targetMajor = explode('.', OPENCART_VERSION)[0] ?? '';
    if ($currentMajor !== '' && $targetMajor !== '' && $currentMajor !== $targetMajor) {
        fail(
            'Refusing cross-major OpenCart change from ' . $current . ' to ' . OPENCART_VERSION
            . '. Keep 3.x stores on 3.0.x images and 4.x stores on 4.x images.'
        );
    }

    if (version_compare($current, OPENCART_VERSION, '>')) {
        fail(
            'Refusing OpenCart downgrade from ' . $current . ' to ' . OPENCART_VERSION
            . '. Use image tag ' . $current . ' or newer (or set OPENCART_ALLOW_DOWNGRADE=1 to override).'
        );
    }
}

function retarget_upgrade_admin_paths(array $files, string $adminDir): void
{
    if ($adminDir === 'admin') {
        return;
    }
    if (!preg_match('/^[A-Za-z0-9._-]+$/', $adminDir)) {
        fail('Refusing admin directory name: ' . $adminDir);
    }

    foreach ($files as $file) {
        $source = file_get_contents($file);
        if ($source === false) {
            fail('Could not read ' . $file);
        }
        $updated = str_replace(
            ['admin/config.php', "'/admin/", '"/admin/'],
            [$adminDir . '/config.php', "'/" . $adminDir . '/', '"/' . $adminDir . '/'],
            $source
        );
        if ($updated === $source) {
            continue;
        }
        if (file_put_contents($file, $updated) === false) {
            fail('Could not point ' . basename($file) . ' at the admin directory');
        }
    }
}

function run_upgrade_models(array $settings): void
{
    define_install_paths();

    if (!defined('DB_DRIVER')) {
        define('DB_DRIVER', $settings['driver']);
    }
    if (!defined('DB_HOSTNAME')) {
        define('DB_HOSTNAME', $settings['hostname']);
    }
    if (!defined('DB_USERNAME')) {
        define('DB_USERNAME', $settings['username']);
    }
    if (!defined('DB_PASSWORD')) {
        define('DB_PASSWORD', $settings['password']);
    }
    if (!defined('DB_DATABASE')) {
        define('DB_DATABASE', $settings['database']);
    }
    if (!defined('DB_PORT')) {
        define('DB_PORT', (string) $settings['port']);
    }
    if (!defined('DB_PREFIX')) {
        define('DB_PREFIX', $settings['prefix']);
    }

    $_SERVER['HTTP_HOST'] = $_SERVER['HTTP_HOST'] ?? 'localhost';
    $_SERVER['SERVER_PORT'] = $_SERVER['SERVER_PORT'] ?? '80';
    $_SERVER['DOCUMENT_ROOT'] = HTML_ROOT;

    if (!defined('VERSION')) {
        define('VERSION', OPENCART_VERSION);
    }

    require_once DIR_SYSTEM . 'startup.php';

    $registry = new Registry();
    $loader = new Loader($registry);
    $registry->set('load', $loader);
    $registry->set('db', new DB(DB_DRIVER, DB_HOSTNAME, DB_USERNAME, DB_PASSWORD, DB_DATABASE, DB_PORT));
    // Model 1006 calls cache->delete(). The shop cache is not needed for the schema change.
    $registry->set('cache', new class {
        public function get($key)
        {
            return null;
        }

        public function set($key, $value, $expire = 0): void
        {
        }

        public function delete($key): void
        {
        }
    });

    $files = glob(DIR_APPLICATION . 'model/upgrade/*.php');
    if (!$files) {
        fail('No OpenCart upgrade models were found');
    }
    sort($files, SORT_STRING);

    $adminDir = admin_directory();
    fwrite(STDOUT, 'Using admin directory ' . $adminDir . PHP_EOL);
    if (!is_file(HTML_ROOT . $adminDir . '/config.php')) {
        fail('Admin config was not found for directory ' . $adminDir);
    }
    retarget_upgrade_admin_paths($files, $adminDir);

    $snapshots = snapshot_configs();
    try {
        foreach ($files as $file) {
            $name = basename($file, '.php');
            fwrite(STDOUT, 'Running upgrade ' . $name . PHP_EOL);
            require_once $file;
            $class = 'ModelUpgrade' . preg_replace('/[^a-zA-Z0-9]/', '', $name);
            if (!class_exists($class)) {
                fail('Upgrade class ' . $class . ' was not found');
            }
            $model = new $class($registry);
            try {
                $model->upgrade();
            } catch (Throwable $exception) {
                report_upgrade_failure($name, $exception);
                fail('Upgrade model ' . $name . ' failed.');
            }
        }
    } finally {
        restore_configs($snapshots);
    }
}

function upgrade_if_needed(): void
{
    $settings = connection_settings();
    if ($settings['database'] === '') {
        fail('Database name is missing from config.php');
    }

    try {
        $link = connect($settings, true);
    } catch (Throwable $exception) {
        fail('Database connection failed: ' . $exception->getMessage());
    }
    $lockName = LOCK_PREFIX . substr(md5($settings['database'] . '|' . $settings['prefix']), 0, 32);
    $escapedLock = $link->real_escape_string($lockName);

    register_shutdown_function(static function () use ($link, $escapedLock): void {
        @$link->query("SELECT RELEASE_LOCK('{$escapedLock}')");
    });

    $lock = $link->query("SELECT GET_LOCK('{$escapedLock}', 900) AS locked");
    $row = $lock instanceof mysqli_result ? $lock->fetch_assoc() : null;
    if (!$row || (string) $row['locked'] !== '1') {
        fail('Timed out waiting for the database upgrade lock');
    }

    $current = marker_value($link, $settings['prefix']);
    if ($current === OPENCART_VERSION) {
        fwrite(STDOUT, 'Database is already OpenCart ' . OPENCART_VERSION . PHP_EOL);
        return;
    }

    // A previous attempt may have paused modifications and then stopped.
    resume_modifications($link, $settings['prefix']);

    $backupDir = storage_path() . 'backup';
    if (!is_dir($backupDir) && !mkdir($backupDir, 0775, true) && !is_dir($backupDir)) {
        warn('Could not create ' . $backupDir . '. The schema upgrade will continue without a database dump.');
    } else {
        $dump = $backupDir . '/pre-upgrade-' . gmdate('Ymd-His') . '.sql';
        fwrite(STDOUT, 'Writing database dump to ' . $dump . PHP_EOL);
        if (dump_database($settings, $dump)) {
            chmod($dump, 0640);
        }
    }

    register_shutdown_function(static function () use ($link, $settings): void {
        resume_modifications($link, $settings['prefix']);
    });

    try {
        pause_enabled_modifications($link, $settings['prefix']);
        try {
            run_upgrade_models($settings);
        } catch (Throwable $exception) {
            fail('Upgrade failed: ' . $exception->getMessage());
        }

        try {
            clear_directory(storage_path() . 'cache');
            clear_directory(storage_path() . 'modification');
        } catch (Throwable $exception) {
            fail('Could not clear cache: ' . $exception->getMessage());
        }
        write_marker($link, $settings['prefix']);
        fwrite(STDOUT, 'Database upgraded to OpenCart ' . OPENCART_VERSION . PHP_EOL);
    } finally {
        resume_modifications($link, $settings['prefix']);
    }
}

function mark_installed(): void
{
    $settings = connection_settings();
    if ($settings['database'] === '') {
        fail('Database name is missing from config.php');
    }

    try {
        $link = connect($settings, true);
    } catch (Throwable $exception) {
        fail('Database connection failed: ' . $exception->getMessage());
    }

    $lockName = LOCK_PREFIX . substr(md5($settings['database'] . '|' . $settings['prefix']), 0, 32);
    $escapedLock = $link->real_escape_string($lockName);
    register_shutdown_function(static function () use ($link, $escapedLock): void {
        @$link->query("SELECT RELEASE_LOCK('{$escapedLock}')");
    });

    $lock = $link->query("SELECT GET_LOCK('{$escapedLock}', 900) AS locked");
    $row = $lock instanceof mysqli_result ? $lock->fetch_assoc() : null;
    if (!$row || (string) $row['locked'] !== '1') {
        fail('Timed out waiting for the database upgrade lock');
    }

    if (marker_value($link, $settings['prefix']) === OPENCART_VERSION) {
        fwrite(STDOUT, 'Database is already OpenCart ' . OPENCART_VERSION . PHP_EOL);
        return;
    }

    write_marker($link, $settings['prefix']);
    fwrite(STDOUT, 'Recorded OpenCart ' . OPENCART_VERSION . ' without a schema upgrade' . PHP_EOL);
}

function setting_value(mysqli $link, string $prefix, string $key): ?string
{
    $table = '`' . $prefix . 'setting`';
    $escapedKey = $link->real_escape_string($key);
    $result = $link->query("SELECT `value` FROM {$table} WHERE `key` = '{$escapedKey}' AND store_id = 0 ORDER BY setting_id DESC LIMIT 1");
    $row = $result instanceof mysqli_result ? $result->fetch_assoc() : null;
    if (!$row || !array_key_exists('value', $row)) {
        return null;
    }
    return (string) $row['value'];
}

function update_setting(mysqli $link, string $prefix, string $key, string $value): void
{
    $table = '`' . $prefix . 'setting`';
    $escapedKey = $link->real_escape_string($key);
    $escapedValue = $link->real_escape_string($value);
    if (!$link->query("UPDATE {$table} SET `value` = '{$escapedValue}' WHERE `key` = '{$escapedKey}' AND store_id = 0")) {
        fail('Could not set ' . $key);
    }
    if (setting_value($link, $prefix, $key) !== $value) {
        fail('Could not set ' . $key);
    }
}

function apply_store_settings(string $firstname, string $lastname, string $siteName): void
{
    if ($firstname === '' && $lastname === '' && $siteName === '') {
        fwrite(STDOUT, 'No optional store settings supplied' . PHP_EOL);
        return;
    }

    $settings = connection_settings();
    try {
        $link = connect($settings, true);
    } catch (Throwable $exception) {
        fail('Database connection failed: ' . $exception->getMessage());
    }

    $prefix = $settings['prefix'];
    if ($firstname !== '' || $lastname !== '') {
        $assignments = [];
        if ($firstname !== '') {
            $assignments[] = "firstname = '" . $link->real_escape_string($firstname) . "'";
        }
        if ($lastname !== '') {
            $assignments[] = "lastname = '" . $link->real_escape_string($lastname) . "'";
        }
        if (!$link->query('UPDATE `' . $prefix . 'user` SET ' . implode(', ', $assignments) . ' WHERE user_id = 1')) {
            fail('Could not set the admin name');
        }
        $check = $link->query('SELECT firstname, lastname FROM `' . $prefix . 'user` WHERE user_id = 1');
        $user = $check instanceof mysqli_result ? $check->fetch_assoc() : null;
        if (!$user
            || ($firstname !== '' && (string) $user['firstname'] !== $firstname)
            || ($lastname !== '' && (string) $user['lastname'] !== $lastname)
        ) {
            fail('Could not set the admin name');
        }
        update_setting($link, $prefix, 'config_owner', trim((string) $user['firstname'] . ' ' . (string) $user['lastname']));
    }

    if ($siteName !== '') {
        update_setting($link, $prefix, 'config_name', $siteName);
        update_setting($link, $prefix, 'config_meta_title', $siteName);
    }

    $link->close();
    fwrite(STDOUT, 'Optional store settings applied' . PHP_EOL);
}

function marker_is_current(): bool
{
    $settings = connection_settings();
    if ($settings['database'] === '') {
        return false;
    }
    try {
        $link = connect($settings, true);
    } catch (Throwable $exception) {
        return false;
    }
    $current = marker_value($link, $settings['prefix']);
    $link->close();
    return $current === OPENCART_VERSION;
}

function installed_version(): string
{
    $index = HTML_ROOT . 'index.php';
    if (!is_file($index)) {
        return '';
    }
    $contents = file_get_contents($index);
    if ($contents !== false && preg_match("/define\\(\\s*'VERSION'\\s*,\\s*'([^']+)'\\s*\\)/", $contents, $match)) {
        return $match[1];
    }
    return '';
}

function required_column_assignments(mysqli $link, string $table, array $provided, string $added): string
{
    $columns = $link->query('SHOW COLUMNS FROM ' . $table);
    if (!$columns instanceof mysqli_result) {
        fail('Could not read modification columns: ' . $link->error);
    }
    $assignments = [];
    while ($column = $columns->fetch_assoc()) {
        $name = (string) $column['Field'];
        if (in_array($name, $provided, true)) {
            continue;
        }
        if (preg_match('/auto_increment|generated|virtual|stored/i', (string) $column['Extra'])) {
            continue;
        }
        if (strtoupper((string) $column['Null']) === 'YES' || $column['Default'] !== null) {
            continue;
        }
        $type = (string) $column['Type'];
        $lower = strtolower($type);
        if (preg_match('/^(tinyint|smallint|mediumint|bigint|int|decimal|numeric|float|double|real|bit|year|boolean|bool)\\b/', $lower)) {
            $value = '0';
        } elseif (preg_match('/^(datetime|timestamp)\\b/', $lower)) {
            $value = "'" . $added . "'";
        } elseif (preg_match('/^date\\b/', $lower)) {
            $value = "'" . substr($added, 0, 10) . "'";
        } elseif (preg_match('/^time\\b/', $lower)) {
            $value = "'00:00:00'";
        } elseif (preg_match("/^enum\\('((?:[^'\\\\]|\\\\.)*)'/", $type, $enum)) {
            $value = "'" . $link->real_escape_string(stripslashes($enum[1])) . "'";
        } else {
            $value = "''";
        }
        $assignments[] = '`' . str_replace('`', '``', $name) . '` = ' . $value;
    }
    if ($assignments === []) {
        return '';
    }
    return ', ' . implode(', ', $assignments);
}

function ensure_ocmod_record(
    mysqli $link,
    string $table,
    string $xmlPath,
    string $expectedCode,
    string $label,
    bool $installIfMissing
): void {
    if (!is_file($xmlPath)) {
        fail($label . ' OCMod file is missing: ' . $xmlPath);
    }
    $xml = file_get_contents($xmlPath);
    if ($xml === false || trim($xml) === '') {
        fail($label . ' OCMod file is empty: ' . $xmlPath);
    }
    $document = simplexml_load_string($xml);
    if ($document === false || (string) $document->code !== $expectedCode) {
        fail($label . ' OCMod file is not valid: ' . $xmlPath);
    }

    $code = $link->real_escape_string($expectedCode);
    $name = $link->real_escape_string((string) $document->name);
    $author = $link->real_escape_string((string) $document->author);
    $version = $link->real_escape_string((string) $document->version);
    $repairLink = $link->real_escape_string((string) $document->link);
    $escapedXml = $link->real_escape_string($xml);
    $found = $link->query("SELECT `modification_id`, `version` FROM {$table} WHERE `code` = '{$code}' LIMIT 1");
    if (!$found instanceof mysqli_result) {
        fail('Could not read modification records: ' . $link->error);
    }
    if ($found->num_rows > 0) {
        $row = $found->fetch_assoc();
        $installed = (string) $row['version'];
        $imageVersion = (string) $document->version;
        if (version_compare($imageVersion, $installed, '<=')) {
            if ($installed === $imageVersion) {
                fwrite(STDOUT, $label . ' modification is already installed' . PHP_EOL);
            } else {
                fwrite(STDOUT, 'Keeping ' . $label . ' modification ' . $installed . '. The image copy is ' . $imageVersion . '.' . PHP_EOL);
            }
            return;
        }
        $id = (int) $row['modification_id'];
        $update = "UPDATE {$table} SET `name` = '{$name}', `author` = '{$author}', `version` = '{$version}', `link` = '{$repairLink}', `xml` = '{$escapedXml}' WHERE `modification_id` = {$id}";
        if (!$link->query($update)) {
            fail('Could not update the ' . $label . ' modification: ' . $link->error);
        }
        fwrite(STDOUT, 'Updated ' . $label . ' modification to ' . $document->version . PHP_EOL);
        return;
    }

    if (!$installIfMissing) {
        return;
    }

    $added = gmdate('Y-m-d H:i:s');
    $provided = [
        'extension_install_id',
        'name',
        'code',
        'author',
        'version',
        'link',
        'xml',
        'status',
        'date_added',
    ];
    $modified = '';
    $column = $link->query("SHOW COLUMNS FROM {$table} LIKE 'date_modified'");
    if ($column instanceof mysqli_result && $column->num_rows > 0) {
        $modified = ", `date_modified` = '{$added}'";
        $provided[] = 'date_modified';
    }
    $required = required_column_assignments($link, $table, $provided, $added);
    $insert = "INSERT INTO {$table} SET `extension_install_id` = '0', `name` = '{$name}', `code` = '{$code}', `author` = '{$author}', `version` = '{$version}', `link` = '{$repairLink}', `xml` = '{$escapedXml}', `status` = '1', `date_added` = '{$added}'{$modified}{$required}";
    if (!$link->query($insert)) {
        fail('Could not add the ' . $label . ' modification: ' . $link->error);
    }
    fwrite(STDOUT, 'Added ' . $label . ' modification' . PHP_EOL);
}

function env_tri_state(string $name): ?bool
{
    $raw = getenv($name);
    if ($raw === false || trim($raw) === '') {
        return null;
    }
    $normalized = strtolower(trim($raw));
    if (in_array($normalized, ['0', 'false', 'no', 'off'], true)) {
        return false;
    }
    if (in_array($normalized, ['1', 'true', 'yes', 'on'], true)) {
        return true;
    }
    return null;
}

function ensure_php8_repair_modification(bool $isFreshInstall = false): void
{
    $coreFlag = env_tri_state('OPENCART_PHP8_REPAIR');
    $aamFlag = env_tri_state('OPENCART_AAM_PHP8_REPAIR');

    if ($isFreshInstall) {
        // On a new install, generic OpenCart PHP 8 repair is installed by default
        // unless explicitly set to 0. AAM extension fixes remain opt-in (=1).
        $installCore = $coreFlag ?? true;
        $touchAam = $aamFlag === true;
        $installAamIfMissing = $aamFlag === true;
    } else {
        // On an existing store, leave oc_modification completely untouched unless
        // explicitly opted in via OPENCART_PHP8_REPAIR=1 or OPENCART_AAM_PHP8_REPAIR=1.
        $installCore = $coreFlag === true || ($coreFlag === null && $aamFlag === true);
        $touchAam = $aamFlag === true || ($aamFlag === null && $coreFlag === true);
        $installAamIfMissing = $aamFlag === true;
    }

    if (!$installCore && !$touchAam) {
        fwrite(STDOUT, 'Skipping PHP 8 repair OCMod sync (set OPENCART_PHP8_REPAIR=1 to install or update on an existing store)' . PHP_EOL);
        return;
    }

    $settings = connection_settings();
    if ($settings['database'] === '') {
        fail('Database name is missing from config.php');
    }

    try {
        $link = connect($settings, true);
    } catch (Throwable $exception) {
        fail('Database connection failed: ' . $exception->getMessage());
    }

    $prefix = $settings['prefix'];
    $table = '`' . $prefix . 'modification`';
    $exists = $link->query("SHOW TABLES LIKE '" . $link->real_escape_string($prefix . 'modification') . "'");
    if (!$exists instanceof mysqli_result || $exists->num_rows < 1) {
        warn('Modification table is missing. PHP 8 repair OCMods were not added.');
        $link->close();
        return;
    }

    if ($installCore) {
        ensure_ocmod_record($link, $table, CORE_PHP8_REPAIR_XML, CORE_PHP8_REPAIR_CODE, 'OpenCart PHP 8 repair', true);
    }

    if ($touchAam) {
        if (is_file(AAM_PHP8_REPAIR_XML)) {
            ensure_ocmod_record($link, $table, AAM_PHP8_REPAIR_XML, AAM_PHP8_REPAIR_CODE, 'AAM PHP 8 repair', $installAamIfMissing);
        } elseif ($installAamIfMissing) {
            $link->close();
            fail('AAM PHP 8 repair OCMod file is missing');
        }
    }

    $link->close();
}

function rename_admin_directory(string $target): void
{
    $target = trim($target);
    if ($target === '') {
        return;
    }
    if (!preg_match('/^[A-Za-z0-9_-]+$/', $target)) {
        fail('Refusing OPENCART_ADMIN_DIR with unsupported characters: ' . $target);
    }
    $reserved = [
        'catalog', 'system', 'image', 'extension', 'install', 'storage',
        'vendor', 'download', 'cache', 'logs', 'session', 'upload',
        'backup', 'modification',
    ];
    if (in_array(strtolower($target), $reserved, true)) {
        fail('Refusing reserved OPENCART_ADMIN_DIR name: ' . $target);
    }

    $current = admin_directory();
    if ($current === $target) {
        return;
    }

    $oldPath = HTML_ROOT . $current;
    $newPath = HTML_ROOT . $target;
    $oldConfig = $oldPath . '/config.php';
    if (!is_dir($oldPath) || !is_file($oldConfig)) {
        fail('Current admin directory or config.php was not found: ' . $oldPath);
    }
    if (file_exists($newPath)) {
        fail('Target admin directory already exists: ' . $newPath);
    }

    $lines = file($oldConfig);
    if ($lines === false) {
        fail('Could not read ' . $oldConfig);
    }

    $quotedCurrent = preg_quote($current, '/');
    $httpUpdated = false;
    $dirUpdated = false;
    $updatedLines = [];

    foreach ($lines as $line) {
        if (preg_match('/define\s*\(\s*[\'"](HTTP_SERVER|HTTPS_SERVER)[\'"]/', $line, $m)) {
            $replaced = preg_replace(
                '/\/' . $quotedCurrent . '\/([\'"]\s*\)\s*;)/',
                '/' . $target . '/$1',
                $line,
                1,
                $count
            );
            if ($count === 1 && $replaced !== null) {
                $line = $replaced;
                if ($m[1] === 'HTTP_SERVER') {
                    $httpUpdated = true;
                }
            }
        } elseif (preg_match('/define\s*\(\s*[\'"]DIR_APPLICATION[\'"]/', $line)) {
            $replaced = preg_replace(
                '/([\'"]|\/)' . $quotedCurrent . '\/([\'"]\s*\)\s*;)/',
                '${1}' . $target . '/${2}',
                $line,
                1,
                $count
            );
            if ($count === 1 && $replaced !== null) {
                $line = $replaced;
                $dirUpdated = true;
            }
        } elseif (preg_match('/define\s*\(\s*[\'"](DIR_LANGUAGE|DIR_TEMPLATE)[\'"]/', $line)) {
            $replaced = preg_replace(
                '/\/' . $quotedCurrent . '\//',
                '/' . $target . '/',
                $line,
                1
            );
            if ($replaced !== null) {
                $line = $replaced;
            }
        }
        $updatedLines[] = $line;
    }

    if (!$httpUpdated || !$dirUpdated) {
        fail('Could not update HTTP_SERVER and DIR_APPLICATION in ' . $oldConfig);
    }

    if (!rename($oldPath, $newPath)) {
        fail('Could not rename ' . $oldPath . ' to ' . $newPath);
    }

    $newConfig = $newPath . '/config.php';
    if (file_put_contents($newConfig, implode('', $updatedLines)) === false) {
        @rename($newPath, $oldPath);
        fail('Could not write updated ' . $newConfig);
    }
    chmod($newConfig, 0644);
    fwrite(STDOUT, 'Renamed admin directory from ' . $current . ' to ' . $target . PHP_EOL);
}

$command = $argv[1] ?? '';

switch ($command) {
    case 'configured':
        exit(store_configured() ? 0 : 1);
    case 'config-problem':
        $problem = config_problem();
        if ($problem !== '') {
            fwrite(STDOUT, $problem);
        }
        exit($problem === '' ? 0 : 1);
    case 'export':
        $target = $argv[2] ?? '';
        if ($target === '') {
            fail('export requires a destination path');
        }
        export_env($target);
        exit(0);
    case 'tables':
        exit(tables_exist() ? 0 : 1);
    case 'ping':
        try {
            connect(connection_settings(), false);
        } catch (Throwable $exception) {
            fail($exception->getMessage());
        }
        exit(0);
    case 'storage-path':
        fwrite(STDOUT, storage_path());
        exit(0);
    case 'admin-directory':
        fwrite(STDOUT, admin_directory());
        exit(0);
    case 'rename-admin':
        rename_admin_directory($argv[2] ?? '');
        exit(0);
    case 'version':
        fwrite(STDOUT, installed_version());
        exit(0);
    case 'check-version':
        check_version_compatibility($argv[2] ?? '');
        exit(0);
    case 'upgrade-if-needed':
        upgrade_if_needed();
        exit(0);
    case 'mark':
        mark_installed();
        exit(0);
    case 'apply-store':
        apply_store_settings($argv[2] ?? '', $argv[3] ?? '', $argv[4] ?? '');
        exit(0);
    case 'current':
        exit(marker_is_current() ? 0 : 1);
    case 'resume-modifications':
        resume_modifications();
        exit(0);
    case 'ensure-php8-repair':
        ensure_php8_repair_modification(($argv[2] ?? '') === 'fresh');
        exit(0);
    default:
        fail('Usage: opencart-maint.php configured|config-problem|export|tables|ping|storage-path|admin-directory|rename-admin|version|check-version|upgrade-if-needed|mark|apply-store|current|resume-modifications|ensure-php8-repair');
}
