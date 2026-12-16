<?php

// @phpcs:disable PSR1.Files.SideEffects.FoundWithSymbols
/**
 * Prerequisite check for the ProcessMaker package skeleton.
 *
 * Dependency-free on purpose: it runs before `composer install`, from the
 * `composer doctor` script and from `rename-project.php`.
 *
 * Usage:
 *   php setup/requirements.php           # print table, exit 1 when something is missing
 *   php setup/requirements.php --json    # machine-readable output for agents
 *
 * Node.js: 22 is the minimum because 20 is end-of-life and no longer receives security fixes.
 * The check also warns (never fails) when a newer patch of the installed Node.js line exists,
 * because security fixes ship as patch releases. Set PM_SKIP_NODE_PATCH_CHECK=1 to skip that
 * network lookup; it is also skipped silently when nodejs.org cannot be reached.
 */

const REQUIRED_PHP = '8.4.0';
const REQUIRED_NODE_MAJOR = 22;
const NODE_LATEST_PATCH_URL = 'https://nodejs.org/dist/latest-v%d.x/SHASUMS256.txt';
const REQUIRED_COMPOSER_MAJOR = 2;
const REQUIRED_EXTENSIONS = ['curl', 'json', 'mbstring', 'tokenizer', 'xmlwriter', 'simplexml'];

/**
 * Run a command and return its trimmed stdout, or null when it is not available.
 */
function requirementsRun(string $command): ?string
{
    $isWindows = DIRECTORY_SEPARATOR === '\\';
    $descriptors = [1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
    $process = @proc_open($command . ($isWindows ? '' : ' 2>/dev/null'), $descriptors, $pipes);
    if (!is_resource($process)) {
        return null;
    }
    $output = stream_get_contents($pipes[1]);
    stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $exitCode = proc_close($process);

    return $exitCode === 0 ? trim((string) $output) : null;
}

function requirementsExtractVersion(?string $text): ?string
{
    if ($text !== null && preg_match('/(\d+\.\d+(?:\.\d+)?)/', $text, $matches)) {
        return $matches[1];
    }

    return null;
}

/**
 * @return array{tool: string, required: string, found: string, ok: bool}
 */
function requirementsRow(string $tool, string $required, ?string $found, bool $ok): array
{
    return ['tool' => $tool, 'required' => $required, 'found' => $found ?? 'missing', 'ok' => $ok];
}

/**
 * @return list<array{tool: string, required: string, found: string, ok: bool}>
 */
function checkRequirements(): array
{
    $rows = [];

    $rows[] = requirementsRow('php', '>= ' . REQUIRED_PHP, PHP_VERSION, version_compare(PHP_VERSION, REQUIRED_PHP, '>='));

    $missingExtensions = array_values(array_filter(
        REQUIRED_EXTENSIONS,
        static fn (string $extension): bool => !extension_loaded($extension)
    ));
    $rows[] = requirementsRow(
        'php extensions',
        implode(', ', REQUIRED_EXTENSIONS),
        $missingExtensions === [] ? 'all loaded' : 'missing: ' . implode(', ', $missingExtensions),
        $missingExtensions === []
    );

    $composer = requirementsExtractVersion(requirementsRun('composer --version'));
    $rows[] = requirementsRow(
        'composer',
        (string) REQUIRED_COMPOSER_MAJOR . '.x',
        $composer,
        $composer !== null && (int) explode('.', $composer)[0] >= REQUIRED_COMPOSER_MAJOR
    );

    $node = requirementsExtractVersion(requirementsRun('node --version'));
    $rows[] = requirementsRow(
        'node',
        '>= ' . REQUIRED_NODE_MAJOR,
        $node,
        $node !== null && (int) explode('.', $node)[0] >= REQUIRED_NODE_MAJOR
    );

    // npx is no longer required: skills are installed through PM Studio MCP, not the `skills` CLI.
    $npm = requirementsExtractVersion(requirementsRun('npm --version'));
    $rows[] = requirementsRow('npm', 'installed', $npm, $npm !== null);

    $git = requirementsExtractVersion(requirementsRun('git --version'));
    $rows[] = requirementsRow('git', 'installed', $git, $git !== null);

    return $rows;
}

/**
 * @param list<array{tool: string, required: string, found: string, ok: bool}> $rows
 */
function requirementsPassed(array $rows): bool
{
    foreach ($rows as $row) {
        if (!$row['ok']) {
            return false;
        }
    }

    return true;
}

/**
 * @param list<array{tool: string, required: string, found: string, ok: bool}> $rows
 */
function printRequirementsTable(array $rows): void
{
    $widths = ['tool' => 14, 'required' => 52, 'found' => 24];
    foreach ($rows as $row) {
        $widths['tool'] = max($widths['tool'], strlen($row['tool']));
        $widths['required'] = max($widths['required'], strlen($row['required']));
        $widths['found'] = max($widths['found'], strlen($row['found']));
    }

    $line = static fn (string $status, array $row): string => sprintf(
        '  %-4s %-' . $widths['tool'] . 's  %-' . $widths['required'] . 's  %s',
        $status,
        $row['tool'],
        $row['required'],
        $row['found']
    );

    echo $line('', ['tool' => 'tool', 'required' => 'required', 'found' => 'found']) . "\n";
    foreach ($rows as $row) {
        echo $line($row['ok'] ? 'OK' : 'FAIL', $row) . "\n";
    }
}

/**
 * @param list<array{tool: string, required: string, found: string, ok: bool}> $rows
 * @return list<string> Names of the failing tools
 */
function failedRequirements(array $rows): array
{
    return array_values(array_map(
        static fn (array $row): string => $row['tool'],
        array_filter($rows, static fn (array $row): bool => !$row['ok'])
    ));
}

/**
 * Newest release of a Node.js major line, or null when it cannot be determined
 * (offline, timeout, unknown major, opted out, or no curl).
 */
function fetchLatestNodePatch(int $major): ?string
{
    $skip = strtolower((string) getenv('PM_SKIP_NODE_PATCH_CHECK'));
    if (in_array($skip, ['1', 'true', 'yes'], true) || !function_exists('curl_init')) {
        return null;
    }

    $curl = curl_init(sprintf(NODE_LATEST_PATCH_URL, $major));
    curl_setopt_array($curl, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_FAILONERROR => true,
        CURLOPT_CONNECTTIMEOUT => 2,
        CURLOPT_TIMEOUT => 3,
    ]);
    $body = curl_exec($curl);

    if (!is_string($body) || !preg_match('/node-v(\d+\.\d+\.\d+)-/', $body, $matches)) {
        return null;
    }

    return (int) explode('.', $matches[1])[0] === $major ? $matches[1] : null;
}

/**
 * Warning text when a newer patch of the installed Node.js line exists, else null.
 */
function nodePatchAdvisory(string $installed, ?string $latest): ?string
{
    if ($latest === null || version_compare($installed, $latest, '>=')) {
        return null;
    }

    return sprintf(
        'Node.js v%s: a newer patch (%s) of the %d.x line is available. Security fixes ship as patch releases, please update Node.js.',
        $installed,
        $latest,
        (int) explode('.', $installed)[0]
    );
}

/**
 * Non-failing notes about the checked tools (they never change the exit code).
 *
 * @param list<array{tool: string, required: string, found: string, ok: bool}> $rows
 * @return list<string>
 */
function requirementAdvisories(array $rows): array
{
    foreach ($rows as $row) {
        if ($row['tool'] !== 'node' || !$row['ok']) {
            continue;
        }
        $advisory = nodePatchAdvisory($row['found'], fetchLatestNodePatch((int) explode('.', $row['found'])[0]));

        return $advisory === null ? [] : [$advisory];
    }

    return [];
}

/**
 * Host name of a plugin repository URL, lower case. The account in an ssh URL and any
 * `user:token@` pasted into an https URL are dropped: only the host is ever used or printed.
 */
function gitHostOf(string $repoUrl): string
{
    $url = trim($repoUrl);
    if (preg_match('#^(?:https?|ssh|git)://([^/]*)#i', $url, $matches)) {
        $parts = explode('@', $matches[1]);
        $authority = $parts[array_key_last($parts)];

        return strtolower(explode(':', $authority)[0]);
    }
    if (preg_match('#^[^@/\s:]+@([^:/\s]+):(?!//)#', $url, $matches)) {
        return strtolower($matches[1]);
    }

    return '';
}

/**
 * The URL without a `user:token@` in front of the host, so a credential pasted into an https URL is
 * never printed or written to `.git/config`. An ssh account (`git@host:`) is not a secret and is kept.
 */
function gitUrlWithoutCredentials(string $repoUrl): string
{
    $url = trim($repoUrl);
    if (preg_match('#^(https?)://([^/]*)(.*)$#is', $url, $matches)) {
        $parts = explode('@', $matches[2]);

        return $matches[1] . '://' . $parts[array_key_last($parts)] . $matches[3];
    }

    return $url;
}

/**
 * github | gitlab | bitbucket | azure | unknown. A self-managed host is recognised by its first
 * label (github.acme.com, gitlab.acme.com); anything else is unknown and gets no advice.
 */
function gitHostPlatform(string $repoUrl): string
{
    $host = gitHostOf($repoUrl);
    if ($host === '') {
        return 'unknown';
    }
    if ($host === 'dev.azure.com' || str_ends_with($host, '.visualstudio.com')) {
        return 'azure';
    }
    if ($host === 'bitbucket.org') {
        return 'bitbucket';
    }
    $first = explode('.', $host)[0];

    return in_array($first, ['github', 'gitlab'], true) ? $first : 'unknown';
}

/**
 * Is the git host's CLI usable? Capability probes, not version numbers: gh must know
 * `auth setup-git`, glab must offer `--setup-git-credential-helper`, and Git Credential
 * Manager must answer `--version`.
 */
function gitHostCliUsable(string $cli): bool
{
    return match ($cli) {
        'gh' => requirementsRun('gh auth setup-git --help') !== null,
        'glab' => str_contains((string) requirementsRun('glab auth login --help'), '--setup-git-credential-helper'),
        'gcm' => requirementsRun('git-credential-manager --version') !== null
            || requirementsRun('git credential-manager --version') !== null,
        default => true,
    };
}

/**
 * A non-blocking note when the CLI that signs the developer in to the plugin repository's git host
 * is missing. Pushing the plugin needs git credentials on this machine; the CLI is how they are
 * obtained through the browser, so no token is ever pasted anywhere. Null when nothing is needed.
 *
 * @param null|callable(string): bool $usable receives gh | glab | gcm; defaults to the real probe
 */
function gitHostCliAdvisory(string $repoUrl, ?callable $usable = null): ?string
{
    $usable ??= 'gitHostCliUsable';
    $host = gitHostOf($repoUrl);
    $advice = match (gitHostPlatform($repoUrl)) {
        'github' => [
            'gh',
            'the GitHub CLI (gh)',
            'brew install gh | winget install --id GitHub.cli --source winget | https://github.com/cli/cli#installation',
            'gh auth login --web && gh auth setup-git',
        ],
        'gitlab' => [
            'glab',
            'the GitLab CLI (glab)',
            'brew install glab | winget install --id glab.glab -e | https://gitlab.com/gitlab-org/cli#installation',
            'glab auth login --web --setup-git-credential-helper',
        ],
        'bitbucket', 'azure' => [
            'gcm',
            'Git Credential Manager',
            'brew install --cask git-credential-manager | bundled with Git for Windows | https://github.com/git-ecosystem/git-credential-manager/blob/main/docs/install.md',
            'the first git push opens a browser window to sign in',
        ],
        default => null,
    };
    if ($advice === null || $host === '' || $usable($advice[0])) {
        return null;
    }
    [, $name, $install, $signIn] = $advice;

    return "{$name} is missing or too old, and {$host} needs you signed in to push the plugin. "
        . "Install it ({$install}), then sign in from your own terminal with: {$signIn}. "
        . 'Your token stays in your system keychain: never paste it in a chat, a prompt or a file.';
}

if (PHP_SAPI === 'cli' && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    $rows = checkRequirements();

    if (in_array('--json', $argv ?? [], true)) {
        echo json_encode(
            ['ok' => requirementsPassed($rows), 'requirements' => $rows, 'advisories' => requirementAdvisories($rows)],
            JSON_PRETTY_PRINT
        ) . "\n";
        exit(requirementsPassed($rows) ? 0 : 1);
    }

    echo "\n";
    printRequirementsTable($rows);
    echo "\n";

    foreach (requirementAdvisories($rows) as $advisory) {
        echo '  ! ' . $advisory . "\n\n";
    }

    if (!requirementsPassed($rows)) {
        fwrite(STDERR, '  Missing or outdated: ' . implode(', ', failedRequirements($rows)) . "\n");
        fwrite(STDERR, "  Install them (see README.md > Requirements) and run `composer doctor` again.\n\n");
        exit(1);
    }

    echo "  All requirements are satisfied.\n\n";
}
