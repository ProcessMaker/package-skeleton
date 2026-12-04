<?php

declare(strict_types=1);

// Run with: php tests/setup/project-context-wizard-test.php

$source = dirname(__DIR__, 2);
$root = sys_get_temp_dir() . '/mcp-studio-wizard-test-' . bin2hex(random_bytes(6));
mkdir($root, 0700, true);

function removeFixture(string $path): void
{
    if (!is_dir($path)) {
        return;
    }
    foreach (new FilesystemIterator($path) as $item) {
        if ($item->isDir() && !$item->isLink()) {
            removeFixture($item->getPathname());
        } else {
            unlink($item->getPathname());
        }
    }
    rmdir($path);
}

register_shutdown_function(static fn () => removeFixture($root));

function verify(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$bin = $root . '/bin';
mkdir($bin, 0700);
foreach (['node' => 'v24.0.0', 'npm' => '10.0.0', 'composer' => 'Composer version 2.0.0', 'git' => 'git version 2.0.0'] as $name => $version) {
    file_put_contents($bin . '/' . $name, "#!/bin/sh\nprintf '%s\\n' " . escapeshellarg($version) . "\n");
    chmod($bin . '/' . $name, 0700);
}
file_put_contents($bin . '/npx', <<<'SH'
#!/bin/sh
if [ "$1" = "--version" ]; then
    printf '%s\n' '10.0.0'
    exit 0
fi
printf '%s\n' "$*" > "$MCP_STUDIO_TEST_NPX_LOG"
SH);
chmod($bin . '/npx', 0700);

function fixture(string $source, string $root, string $name): string
{
    $path = $root . '/' . $name;
    mkdir($path . '/setup', 0700, true);
    copy($source . '/rename-project.php', $path . '/rename-project.php');
    copy($source . '/setup/requirements.php', $path . '/setup/requirements.php');
    copy($source . '/AGENTS.md', $path . '/AGENTS.md');
    // Plugin-only stubs so classic pruning can be asserted.
    mkdir($path . '/src', 0700, true);
    file_put_contents($path . '/src/PackageServiceProvider.php', "<?php\n");
    file_put_contents($path . '/composer.json', "{\"name\":\"processmaker/package-skeleton\"}\n");
    file_put_contents($path . '/package.json', "{\"name\":\"package-skeleton\"}\n");
    mkdir($path . '/projects', 0700, true);
    return $path;
}

/** @return array{int, string} */
function runWizard(string $fixture, string $bin, ?string $profile): array
{
    $env = getenv();
    foreach (['PM_SKILLS_PROFILE', 'PM_PLUGIN_REPO', 'PM_PLUGIN_BRANCH', 'PM_SYNC_TOKEN', 'NAYRA_SERVER'] as $key) {
        unset($env[$key]);
    }
    $env['PATH'] = $bin . PATH_SEPARATOR . ($env['PATH'] ?? '/usr/bin:/bin');
    $env['PM_SKIP_NODE_PATCH_CHECK'] = '1';
    $env['PM_BASE_URL'] = 'https://pm.example.test';
    $env['MCP_STUDIO_TEST_NPX_LOG'] = $fixture . '/npx.log';
    if ($profile !== null) {
        $env['PM_SKILLS_PROFILE'] = $profile;
    }
    $process = proc_open(
        [PHP_BINARY, 'rename-project.php', 'sample-package'],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
        $fixture,
        $env,
    );
    verify(is_resource($process), 'Could not start the setup wizard.');
    fclose($pipes[0]);
    $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    return [proc_close($process), $output];
}

$profiles = [
    'pm4-vue' => 'pm4-vue-project',
    'pm4-classic' => 'pm4-classic-project',
    'migration' => 'pm3-pm4-migration-project',
    'pm4' => 'pm4-vue-project',
    'pm4-vue-project' => 'pm4-vue-project',
    'pm4-classic-project' => 'pm4-classic-project',
    'pm3-pm4-migration-project' => 'pm3-pm4-migration-project',
];

foreach ($profiles as $profile => $type) {
    $path = fixture($source, $root, $profile);
    [$exit, $output] = runWizard($path, $bin, $profile);
    verify($exit === 0, "Wizard failed for {$profile}: {$output}");
    $agents = file_get_contents($path . '/AGENTS.md');
    verify(str_contains($agents, '`{"project_type":"' . $type . '"}`'), "Wrong project_type for {$profile}");
    verify(str_contains($agents, 'get-project-context'), "Missing tool for {$profile}");
    verify(!str_contains($agents, '# What to do'), "Migration intro must not replace bootstrap for {$profile}");
    $projectProfile = json_decode(file_get_contents($path . '/.agents/pm-project.json'), true, 512, JSON_THROW_ON_ERROR);
    verify(($projectProfile['project_type'] ?? null) === $type, "Wrong pm-project.json type for {$profile}");
    $catalogProfile = match ($type) {
        'pm4-classic-project' => 'pm4-classic',
        'pm3-pm4-migration-project' => 'migration',
        default => 'pm4',
    };
    verify(($projectProfile['profile'] ?? null) === $catalogProfile, "Wrong catalog profile for {$profile}");
    foreach (['.mcp.json' => 'mcpServers', '.cursor/mcp.json' => 'mcpServers', '.vscode/mcp.json' => 'servers', 'opencode.json' => 'mcp'] as $file => $key) {
        $config = json_decode(file_get_contents($path . '/' . $file), true, 512, JSON_THROW_ON_ERROR);
        verify(($config[$key]['mcp-studio']['url'] ?? null) === 'https://pm.example.test/mcp/mcp-studio', "Wrong MCP URL in {$file}");
        verify(count($config[$key]) === 5, "Expected five servers in {$file}");
    }
    verify(!file_exists($path . '/npx.log'), "Wizard must not install skills via npx for {$profile}");
    if ($type === 'pm4-classic-project') {
        verify(!str_contains($output, 'Admin › Plugins'), 'Classic must not request project plugin installation.');
        // Plugin-only stubs created in the fixture must be pruned for classic.
        verify(!is_dir($path . '/src'), 'Classic must prune src/');
        verify(!is_file($path . '/composer.json'), 'Classic must prune composer.json');
        verify(!is_file($path . '/package.json'), 'Classic must prune package.json');
        verify(is_file($path . '/README.md') && str_contains(file_get_contents($path . '/README.md'), 'platform-only'), 'Classic README missing');
    }
    if ($type === 'pm3-pm4-migration-project') {
        verify(is_dir($path . '/migration/inputs') && is_dir($path . '/migration/outputs'), 'Migration directories missing.');
    }
    [$rerun] = runWizard($path, $bin, $profile);
    verify($rerun === 0 && file_get_contents($path . '/AGENTS.md') === $agents, "Rerun changed {$profile} bootstrap");
}

$unknown = fixture($source, $root, 'no-profile');
[$exit] = runWizard($unknown, $bin, null);
verify($exit === 0 && str_contains(file_get_contents($unknown . '/AGENTS.md'), 'ask if it is unclear'), 'Missing-profile behavior failed.');
verify(!file_exists($unknown . '/npx.log'), 'No profile should skip skills installation.');
verify(!is_file($unknown . '/.agents/pm-project.json'), 'No profile should skip pm-project.json.');

$invalid = fixture($source, $root, 'invalid-profile');
[$exit] = runWizard($invalid, $bin, 'invalid');
verify($exit !== 0 && !file_exists($invalid . '/npx.log'), 'Invalid profile must fail without installing skills.');

$custom = fixture($source, $root, 'custom-agents');
file_put_contents($custom . '/AGENTS.md', "# Custom instructions\n");
[$exit] = runWizard($custom, $bin, 'pm4-classic');
verify($exit !== 0 && file_get_contents($custom . '/AGENTS.md') === "# Custom instructions\n", 'Customized AGENTS.md must be preserved.');

echo "Project context wizard integration checks passed.\n";
