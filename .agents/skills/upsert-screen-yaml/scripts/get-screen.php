#!/usr/bin/env php
<?php

/**
 * Fetch the latest ProcessMaker screen YAML by title.
 *
 * GET /api/1.0/screen-yaml?name={title} (MCP Studio plugin)
 *
 * Reads PM_BASE_URL and PM_SYNC_TOKEN from the package-skeleton root .env
 *
 * Usage:
 *   php scripts/get-screen.php path/to/example-screen.yaml
 *   php scripts/get-screen.php --name example-screen
 *   php scripts/get-screen.php --name example-screen --out path/to/example-screen.yaml
 */

const ENDPOINT_PATH = '/api/1.0/screen-yaml';

$projectRoot = dirname(__DIR__, 4);
$envPath = $projectRoot . '/.env';

[$positional, $nameOverride, $outOverride, $hostOverride, $tokenOverride] = parseCliArgs(array_slice($argv, 1));

$outPath = $outOverride;
$name = $nameOverride;

if ($positional !== null) {
    $ext = strtolower(pathinfo($positional, PATHINFO_EXTENSION));
    if (in_array($ext, ['yaml', 'yml'], true)) {
        $resolved = resolvePath($positional, getcwd());
        $name = $name ?: pathinfo($resolved, PATHINFO_FILENAME);
        $outPath = $outPath ?: $resolved;
    } elseif ($name === null) {
        $name = $positional;
    }
}

if ($name === null || $name === '') {
    fwrite(STDERR, "Usage: php get-screen.php path/to/screen.yaml [--host URL] [--token TOKEN] [--insecure]\n");
    fwrite(STDERR, "       php get-screen.php --name screen-title [--out path/to/screen.yaml]\n");
    exit(1);
}

$env = loadDotEnv($envPath);
$host = $hostOverride ?: ($env['PM_BASE_URL'] ?? getenv('PM_BASE_URL') ?: '');
$token = $tokenOverride ?: ($env['PM_SYNC_TOKEN'] ?? getenv('PM_SYNC_TOKEN') ?: '');

if ($host === '') {
    fwrite(STDERR, "PM_BASE_URL is required. Set it in {$envPath} or pass --host.\n");
    exit(1);
}
if ($token === '') {
    fwrite(STDERR, "PM_SYNC_TOKEN is required. Set it in {$envPath} or pass --token.\n");
    exit(1);
}

$url = rtrim($host, '/') . ENDPOINT_PATH . '?name=' . rawurlencode($name);

$ch = curl_init($url);
curl_setopt_array($ch, tlsOptions() + [
    CURLOPT_HTTPGET => true,
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_TIMEOUT => 60,
    CURLOPT_HTTPHEADER => [
        'Accept: text/yaml, application/json',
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

if ($status !== 200) {
    fwrite(STDERR, "HTTP {$status} from {$url}\n");
    fwrite(STDERR, $body . "\n");
    printMissingEndpointHint($status, (string) $body, $url);
    exit(1);
}

if ($outPath) {
    $dir = dirname($outPath);
    if (!is_dir($dir) && !mkdir($dir, 0777, true) && !is_dir($dir)) {
        fwrite(STDERR, "Could not create directory: {$dir}\n");
        exit(1);
    }
    if (file_put_contents($outPath, $body) === false) {
        fwrite(STDERR, "Could not write YAML file: {$outPath}\n");
        exit(1);
    }
    fwrite(STDERR, "Wrote latest YAML for \"{$name}\" to {$outPath}\n");
} else {
    echo $body;
    if (!str_ends_with($body, "\n")) {
        echo "\n";
    }
}

exit(0);

/**
 * @return array{0: ?string, 1: ?string, 2: ?string, 3: ?string, 4: ?string}
 */
function parseCliArgs(array $args): array
{
    $positional = null;
    $name = null;
    $out = null;
    $host = null;
    $token = null;

    for ($i = 0; $i < count($args); $i++) {
        $arg = $args[$i];
        if ($arg === '--name') {
            $name = $args[++$i] ?? '';
            continue;
        }
        if ($arg === '--out') {
            $out = $args[++$i] ?? '';
            continue;
        }
        if ($arg === '--host') {
            $host = $args[++$i] ?? '';
            continue;
        }
        if ($arg === '--token') {
            $token = $args[++$i] ?? '';
            continue;
        }
        if (str_starts_with($arg, '--name=')) {
            $name = substr($arg, 7);
            continue;
        }
        if (str_starts_with($arg, '--out=')) {
            $out = substr($arg, 6);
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
        if ($positional === null && !str_starts_with($arg, '--')) {
            $positional = $arg;
        }
    }

    return [$positional, $name, $out, $host, $token];
}

function resolvePath(string $path, string $cwd): string
{
    if (str_starts_with($path, '/')) {
        return $path;
    }

    return $cwd . '/' . $path;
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
