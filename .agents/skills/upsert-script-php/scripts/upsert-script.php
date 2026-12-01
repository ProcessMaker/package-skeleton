#!/usr/bin/env php
<?php

/**
 * Create or update a ProcessMaker script by title using PHP file content.
 *
 * POST /api/1.0/deploy-script (MCP Studio plugin)
 *
 * Reads PM_BASE_URL, PM_SYNC_TOKEN and the optional PM_SCRIPT_EXECUTOR
 * (executor id or title) from the package root .env
 */

const ENDPOINT_PATH = '/api/1.0/deploy-script';

$projectRoot = dirname(__DIR__, 4);
$envPath = $projectRoot . '/.env';

[$phpFile, $hostOverride, $tokenOverride, $versionName, $executorOverride] = parseCliArgs(array_slice($argv, 1));

if ($phpFile === null) {
    fwrite(STDERR, "Usage: php upsert-script.php path/to/script.php [--host URL] [--token TOKEN] [--version-name TEXT] [--executor ID|TITLE] [--insecure]\n");
    exit(1);
}

$phpPath = resolvePath($phpFile, getcwd());
if (!is_file($phpPath)) {
    fwrite(STDERR, "PHP file not found: {$phpPath}\n");
    exit(1);
}

if (strtolower(pathinfo($phpPath, PATHINFO_EXTENSION)) !== 'php') {
    fwrite(STDERR, "File must be .php: {$phpPath}\n");
    exit(1);
}

$env = loadDotEnv($envPath);
$host = $hostOverride ?: firstNonEmpty(
    $env['PM_BASE_URL'] ?? null,
    getenv('PM_BASE_URL') ?: null
);
$token = $tokenOverride ?: firstNonEmpty(
    $env['PM_SYNC_TOKEN'] ?? null,
    getenv('PM_SYNC_TOKEN') ?: null
);

if ($host === '') {
    fwrite(STDERR, "PM_BASE_URL is required. Set it in {$envPath} or pass --host.\n");
    exit(1);
}
if ($token === '') {
    fwrite(STDERR, "PM_SYNC_TOKEN is required. Set it in {$envPath} or pass --token.\n");
    exit(1);
}

$executor = $executorOverride ?: firstNonEmpty(
    $env['PM_SCRIPT_EXECUTOR'] ?? null,
    getenv('PM_SCRIPT_EXECUTOR') ?: null
);

$name = pathinfo($phpPath, PATHINFO_FILENAME);
$code = file_get_contents($phpPath);
if ($code === false) {
    fwrite(STDERR, "Could not read PHP file: {$phpPath}\n");
    exit(1);
}

$url = rtrim($host, '/') . ENDPOINT_PATH;
$description = resolveSidecarText($phpPath, 'description');
$categoryName = resolveSidecarText($phpPath, 'category');

$body = [
    'name' => $name,
    'code' => $code,
];
if ($description !== null) {
    $body['description'] = $description;
}
if ($categoryName !== null) {
    $body['script_category_name'] = $categoryName !== '' ? $categoryName : 'Uncategorized';
}
if ($versionName !== null && $versionName !== '') {
    $body['version_name'] = $versionName;
}
if ($executor !== '') {
    // A number is an executor id, anything else is the executor title.
    $body[ctype_digit($executor) ? 'script_executor_id' : 'script_executor_title'] =
        ctype_digit($executor) ? (int) $executor : $executor;
}
$payload = json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

$ch = curl_init($url);
curl_setopt_array($ch, tlsOptions() + [
    CURLOPT_POST => true,
    CURLOPT_POSTFIELDS => $payload,
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_TIMEOUT => 60,
    CURLOPT_HTTPHEADER => [
        'Accept: application/json',
        'Content-Type: application/json',
        'Authorization: Bearer ' . $token,
    ],
]);

$body = curl_exec($ch);
$status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
$error = curl_error($ch);

if ($body === false) {
    fwrite(STDERR, "Request failed: {$error}\n");
    exit(1);
}

$data = json_decode($body, true);
if (!is_array($data) || empty($data['success'])) {
    fwrite(STDERR, "HTTP {$status} from {$url}\n");
    fwrite(STDERR, $body . "\n");
    printVersionNameHint((string) $body);
    printMissingEndpointHint($status, (string) $body, $url);
    exit(1);
}

echo json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";

if (preg_match('/^use\s+ProcessMaker\\\\Package\\\\/m', $code) === 1) {
    fwrite(STDERR, "Note: Nayra runs script code from the executor image on the server.\n");
    fwrite(STDERR, "Install this package on the instance and rebuild the PHP/Nayra executor if src/ classes changed.\n");
}

exit(0);

/**
 * @return array{0: ?string, 1: ?string, 2: ?string, 3: ?string, 4: ?string}
 */
function parseCliArgs(array $args): array
{
    $phpFile = null;
    $host = null;
    $token = null;
    $versionName = null;
    $executor = null;

    for ($i = 0; $i < count($args); $i++) {
        $arg = $args[$i];
        if ($arg === '--host') {
            $host = $args[++$i] ?? '';
            continue;
        }
        if ($arg === '--token') {
            $token = $args[++$i] ?? '';
            continue;
        }
        if ($arg === '--version-name') {
            $versionName = $args[++$i] ?? '';
            continue;
        }
        if ($arg === '--executor') {
            $executor = $args[++$i] ?? '';
            continue;
        }
        if (str_starts_with($arg, '--executor=')) {
            $executor = substr($arg, 11);
            continue;
        }
        if (str_starts_with($arg, '--host=')) {
            $host = substr($arg, 7);
            continue;
        }
        if (str_starts_with($arg, '--token=')) {
            $token = substr($arg, 8);
            continue;
        }
        if (str_starts_with($arg, '--version-name=')) {
            $versionName = substr($arg, 15);
            continue;
        }
        if ($phpFile === null && !str_starts_with($arg, '--')) {
            $phpFile = $arg;
        }
    }

    return [$phpFile, $host, $token, $versionName, $executor];
}

function resolvePath(string $path, string $cwd): string
{
    if (str_starts_with($path, '/')) {
        return $path;
    }

    return $cwd . '/' . $path;
}

function firstNonEmpty(?string ...$values): string
{
    foreach ($values as $value) {
        if ($value !== null && $value !== '') {
            return $value;
        }
    }

    return '';
}

function resolveSidecarText(string $phpPath, string $suffix): ?string
{
    $sidecar = preg_replace('/\.php$/i', '.' . $suffix . '.txt', $phpPath);
    if (!is_string($sidecar) || !is_file($sidecar)) {
        return $suffix === 'category' ? 'Uncategorized' : null;
    }
    $text = trim((string) file_get_contents($sidecar));

    return $text === '' ? null : $text;
}

function loadDotEnv(string $path): array
{
    if (!is_file($path)) {
        return [];
    }

    $vars = [];
    $lines = file($path, FILE_IGNORE_NEW_LINES);
    if ($lines === false) {
        return [];
    }

    foreach ($lines as $line) {
        $line = trim($line);
        if ($line === '' || str_starts_with($line, '#')) {
            continue;
        }
        if (!str_contains($line, '=')) {
            continue;
        }
        [$key, $value] = explode('=', $line, 2);
        $key = trim($key);
        $value = trim($value);
        if (
            (str_starts_with($value, '"') && str_ends_with($value, '"'))
            || (str_starts_with($value, "'") && str_ends_with($value, "'"))
        ) {
            $value = substr($value, 1, -1);
        }
        $vars[$key] = $value;
    }

    return $vars;
}

/**
 * TLS options for a local HTTPS instance with a self-signed or private CA.
 *
 * --insecure or PM_INSECURE=1 skips verification (local development only).
 * PM_CA_BUNDLE or CURL_CA_BUNDLE points to a CA file and keeps verification on.
 *
 * @return array<int, mixed>
 */
function tlsOptions(): array
{
    $env = loadDotEnv(dirname(__DIR__, 4) . '/.env');
    $flag = strtolower((string) ($env['PM_INSECURE'] ?? getenv('PM_INSECURE') ?: ''));
    if (in_array('--insecure', $GLOBALS['argv'] ?? [], true) || in_array($flag, ['1', 'true', 'yes'], true)) {
        fwrite(STDERR, "Warning: TLS verification is disabled (--insecure or PM_INSECURE).\n");

        return [CURLOPT_SSL_VERIFYPEER => false, CURLOPT_SSL_VERIFYHOST => 0];
    }

    $bundle = (string) ($env['PM_CA_BUNDLE'] ?? getenv('PM_CA_BUNDLE') ?: getenv('CURL_CA_BUNDLE') ?: '');

    return $bundle !== '' && is_file($bundle) ? [CURLOPT_CAINFO => $bundle] : [];
}

/**
 * Updating an existing asset needs a version name; say so instead of only printing the raw 422.
 */
function printVersionNameHint(string $body): void
{
    if (stripos($body, 'version name') !== false) {
        fwrite(STDERR, "Hint: this asset already exists, so an update needs --version-name \"short change summary\".\n");
    }
}

/**
 * The deploy endpoints are provided by the MCP Studio plugin. A 404/405 that is not one of the API's own JSON
 * answers (those carry "success") usually means the plugin is not installed on that instance.
 */
function printMissingEndpointHint(int $status, string $body, string $url): void
{
    $data = json_decode($body, true);
    if (($status === 404 || $status === 405) && !(is_array($data) && array_key_exists('success', $data))) {
        $parts = parse_url($url);
        $origin = ($parts['scheme'] ?? 'https') . '://' . ($parts['host'] ?? $url) . (isset($parts['port']) ? ':' . $parts['port'] : '');
        fwrite(STDERR, "Hint: this endpoint is provided by the MCP Studio plugin. Is MCP Studio installed and enabled on {$origin}?\n");
    }
}
