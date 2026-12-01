#!/usr/bin/env php
<?php

const DEPLOY_ENDPOINT = '/api/1.0/deploy-process';
const GET_ENDPOINT = '/api/1.0/process-bpmn';

$projectRoot = dirname(__DIR__, 4);
$envPath = $projectRoot . '/.env';

[$command, $target, $options] = parseArguments(array_slice($argv, 1));
if (!in_array($command, ['upsert', 'get'], true) || $target === null) {
    usage();
}

$env = loadDotEnv($envPath);
$host = firstNonEmpty(
    $options['host'],
    $env['PM_BASE_URL'] ?? null,
    getenv('PM_BASE_URL') ?: null
);
$token = firstNonEmpty(
    $options['token'],
    $env['PM_SYNC_TOKEN'] ?? null,
    getenv('PM_SYNC_TOKEN') ?: null
);

if ($host === '') {
    fail("PM_BASE_URL is required. Set it in {$envPath} or pass --host.");
}
if ($token === '') {
    fail("PM_SYNC_TOKEN is required. Set it in {$envPath} or pass --token.");
}
if (!function_exists('curl_init')) {
    fail('The PHP cURL extension is required.');
}

if ($command === 'upsert') {
    upsertProcess($target, $host, $token, $options);
}

getProcess($target, $host, $token, $options['output']);

function upsertProcess(string $file, string $host, string $token, array $options): never
{
    $path = resolvePath($file);
    if (!is_file($path)) {
        fail("BPMN file not found: {$path}");
    }

    $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));
    if (!in_array($extension, ['bpmn', 'xml'], true)) {
        fail("File must be .bpmn or .xml: {$path}");
    }

    $bpmn = file_get_contents($path);
    if ($bpmn === false) {
        fail("Could not read BPMN file: {$path}");
    }

    $description = resolveProcessDescription($path, $options['description'] ?? null);

    $payload = [
        'name' => pathinfo($path, PATHINFO_FILENAME),
        'bpmn' => $bpmn,
    ];
    if ($description !== null) {
        $payload['description'] = $description;
    }
    $categoryName = resolveProcessCategoryName($path, $options['category'] ?? null);
    if ($categoryName !== null) {
        $payload['process_category_name'] = $categoryName;
    }
    $versionName = $options['version-name'] ?? null;
    if (is_string($versionName) && $versionName !== '') {
        $payload['version_name'] = $versionName;
    }
    $payload += resolveAlternativePayload($options);

    $response = request(
        'POST',
        rtrim($host, '/') . DEPLOY_ENDPOINT,
        $token,
        $payload
    );

    echo json_encode($response, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . PHP_EOL;
    exit(0);
}

/**
 * @return array<string, mixed>
 */
function resolveAlternativePayload(array $options): array
{
    $alternative = strtoupper((string) ($options['alternative'] ?? ''));
    $publish = (bool) $options['publish'];

    if ($alternative !== '' && !in_array($alternative, ['A', 'B'], true)) {
        fail('--alternative must be A or B.');
    }
    if ($publish && $alternative !== 'B') {
        fail('--publish is only valid with --alternative B.');
    }
    if ($alternative !== 'B') {
        return [];
    }

    return ['alternative' => 'B', 'publish' => $publish];
}

function getProcess(
    string $name,
    string $host,
    string $token,
    ?string $output
): never {
    $url = rtrim($host, '/') . GET_ENDPOINT . '?' . http_build_query(
        ['name' => $name],
        '',
        '&',
        PHP_QUERY_RFC3986
    );
    $response = request('GET', $url, $token);
    $bpmn = $response['bpmn'] ?? null;

    if (!is_string($bpmn)) {
        fail('The API response did not contain BPMN.');
    }

    if ($output === null) {
        echo $bpmn;
        if (!str_ends_with($bpmn, PHP_EOL)) {
            echo PHP_EOL;
        }
        exit(0);
    }

    $path = resolvePath($output);
    $directory = dirname($path);
    if (!is_dir($directory) && !mkdir($directory, 0755, true) && !is_dir($directory)) {
        fail("Could not create output directory: {$directory}");
    }
    if (file_put_contents($path, $bpmn) === false) {
        fail("Could not write BPMN file: {$path}");
    }

    fwrite(STDOUT, "Wrote {$path}" . PHP_EOL);
    exit(0);
}

function request(
    string $method,
    string $url,
    string $token,
    ?array $payload = null
): array {
    $handle = curl_init($url);
    $options = [
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 60,
        CURLOPT_HTTPHEADER => [
            'Accept: application/json',
            'Content-Type: application/json',
            'Authorization: Bearer ' . $token,
        ],
    ];

    if ($payload !== null) {
        $encoded = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($encoded === false) {
            fail('Could not encode the request payload.');
        }
        $options[CURLOPT_POSTFIELDS] = $encoded;
    }

    curl_setopt_array($handle, tlsOptions() + $options);
    $body = curl_exec($handle);
    $status = (int) curl_getinfo($handle, CURLINFO_HTTP_CODE);
    $error = curl_error($handle);

    if ($body === false) {
        fail("Request failed: {$error}");
    }

    $data = json_decode($body, true);
    if (
        $status < 200
        || $status >= 300
        || !is_array($data)
        || empty($data['success'])
    ) {
        fwrite(STDERR, "HTTP {$status} from {$url}" . PHP_EOL);
        fwrite(STDERR, $body . PHP_EOL);
        printVersionNameHint((string) $body);
        printMissingEndpointHint($status, (string) $body, $url);
        exit(1);
    }

    return $data;
}

/**
 * @return array{0: ?string, 1: ?string, 2: array{host: ?string, token: ?string, output: ?string, description: ?string, version-name: ?string, alternative: ?string, publish: bool}}
 */
function parseArguments(array $arguments): array
{
    $command = array_shift($arguments);
    $target = null;
    $options = [
        'host' => null,
        'token' => null,
        'output' => null,
        'description' => null,
        'category' => null,
        'version-name' => null,
        'alternative' => null,
    ];
    $flags = ['publish' => false];

    for ($index = 0; $index < count($arguments); $index++) {
        $argument = $arguments[$index];

        if ($argument === '--publish') {
            $flags['publish'] = true;
            continue;
        }

        if ($argument === '--insecure') {
            continue; // Read by tlsOptions().
        }

        foreach (array_keys($options) as $option) {
            if ($argument === "--{$option}") {
                $options[$option] = $arguments[++$index] ?? '';
                continue 2;
            }
            if (str_starts_with($argument, "--{$option}=")) {
                $options[$option] = substr($argument, strlen($option) + 3);
                continue 2;
            }
        }

        if ($target === null && !str_starts_with($argument, '--')) {
            $target = $argument;
            continue;
        }

        fail("Unknown argument: {$argument}");
    }

    return [$command, $target, $options + $flags];
}

function resolvePath(string $path): string
{
    return str_starts_with($path, '/') ? $path : getcwd() . '/' . $path;
}

/**
 * CLI --description, else projects/{slug}/process-description.txt when BPMN is under projects/{slug}/bpmn/.
 */
function resolveProcessCategoryName(string $bpmnPath, ?string $cliCategory): ?string
{
    if ($cliCategory !== null && trim($cliCategory) !== '') {
        return trim($cliCategory);
    }

    $canonical = realpath($bpmnPath) ?: $bpmnPath;
    $projectsDir = DIRECTORY_SEPARATOR . 'projects' . DIRECTORY_SEPARATOR;
    $parts = preg_match('#^(.*)' . preg_quote($projectsDir, '#') . '([^/]+)/bpmn/[^/]+$#', $canonical, $matches)
        ? [$matches[1], $matches[2]]
        : false;
    if ($parts === false) {
        return 'Uncategorized';
    }

    $categoryFile = $parts[0] . $projectsDir . $parts[1] . DIRECTORY_SEPARATOR . 'process-category.txt';
    if (!is_file($categoryFile)) {
        return 'Uncategorized';
    }

    $text = trim((string) file_get_contents($categoryFile));

    return $text === '' ? 'Uncategorized' : $text;
}

function resolveProcessDescription(string $bpmnPath, ?string $cliDescription): ?string
{
    if ($cliDescription !== null && $cliDescription !== '') {
        return $cliDescription;
    }

    $canonical = realpath($bpmnPath) ?: $bpmnPath;
    $projectsDir = DIRECTORY_SEPARATOR . 'projects' . DIRECTORY_SEPARATOR;
  /** @var array{0: string, 1: string}|false $parts */
    $parts = preg_match('#^(.*)' . preg_quote($projectsDir, '#') . '([^/]+)/bpmn/[^/]+$#', $canonical, $matches)
        ? [$matches[1], $matches[2]]
        : false;
    if ($parts === false) {
        return null;
    }

    $descriptionFile = $parts[0] . $projectsDir . $parts[1] . DIRECTORY_SEPARATOR . 'process-description.txt';
    if (!is_file($descriptionFile)) {
        return null;
    }

    $text = file_get_contents($descriptionFile);
    if ($text === false) {
        return null;
    }

    $text = trim($text);

    return $text === '' ? null : $text;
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

function loadDotEnv(string $path): array
{
    if (!is_file($path)) {
        return [];
    }

    $variables = [];
    $lines = file($path, FILE_IGNORE_NEW_LINES);
    if ($lines === false) {
        return [];
    }

    foreach ($lines as $line) {
        $line = trim($line);
        if ($line === '' || str_starts_with($line, '#') || !str_contains($line, '=')) {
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
        $variables[$key] = $value;
    }

    return $variables;
}

function usage(): never
{
    fwrite(STDERR, <<<TEXT
Usage:
  php sync-process.php upsert path/to/process.bpmn [--host URL] [--token TOKEN] [--description TEXT] [--version-name TEXT]
                                     [--alternative B [--publish]] [--insecure]
  php sync-process.php get process-name [--output path/to/process.bpmn] [--host URL] [--token TOKEN] [--insecure]

Local HTTPS with a self-signed certificate: --insecure (or PM_INSECURE=1), or PM_CA_BUNDLE=/path/ca.pem.
Updating an existing process needs --version-name.

TEXT);
    exit(1);
}

function fail(string $message): never
{
    fwrite(STDERR, $message . PHP_EOL);
    exit(1);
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
