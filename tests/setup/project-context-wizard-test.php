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
    mkdir($path . '/src', 0700, true);
    file_put_contents($path . '/src/PackageServiceProvider.php', "<?php\n");
    file_put_contents($path . '/composer.json', "{\"name\":\"processmaker/package-skeleton\"}\n");
    file_put_contents($path . '/package.json', "{\"name\":\"package-skeleton\"}\n");
    mkdir($path . '/projects', 0700, true);
    return $path;
}

/** @return array{int, string} */
function runWizard(string $fixture, string $bin, ?string $profile, ?string $repo = null, ?string $cliBin = null): array
{
    $env = getenv();
    foreach (['PM_SKILLS_PROFILE', 'PM_PLUGIN_REPO', 'PM_PLUGIN_BRANCH', 'PM_SYNC_TOKEN', 'NAYRA_SERVER'] as $key) {
        unset($env[$key]);
    }
    $env['PATH'] = ($cliBin !== null ? $cliBin . PATH_SEPARATOR : '') . $bin . PATH_SEPARATOR . ($env['PATH'] ?? '/usr/bin:/bin');
    $env['PM_SKIP_NODE_PATCH_CHECK'] = '1';
    $env['PM_BASE_URL'] = 'https://pm.example.test';
    $env['MCP_STUDIO_TEST_NPX_LOG'] = $fixture . '/npx.log';
    if ($profile !== null) {
        $env['PM_SKILLS_PROFILE'] = $profile;
    }
    if ($repo !== null) {
        $env['PM_PLUGIN_REPO'] = $repo;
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
    'migration' => 'pm3-pm4-migration-project',
    'pm4' => 'pm4-vue-project',
    'pm4-vue-project' => 'pm4-vue-project',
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
    if ($type === 'pm3-pm4-migration-project') {
        verify(is_dir($path . '/migration/inputs') && is_dir($path . '/migration/outputs'), 'Migration directories missing.');
    }
    [$rerun] = runWizard($path, $bin, $profile);
    verify($rerun === 0 && file_get_contents($path . '/AGENTS.md') === $agents, "Rerun changed {$profile} bootstrap");
}

foreach (['pm4-classic', 'pm4-classic-project'] as $classicProfile) {
    $path = fixture($source, $root, 'reject-' . $classicProfile);
    [$exit, $output] = runWizard($path, $bin, $classicProfile);
    verify($exit !== 0, "Classic profile {$classicProfile} must be rejected.");
    verify(
        str_contains($output, 'does not use package-skeleton') || str_contains($output, 'platform-only'),
        "Classic rejection message missing for {$classicProfile}: {$output}"
    );
    verify(is_dir($path . '/src'), "Classic rejection must not mutate the workspace ({$classicProfile}).");
    verify(is_file($path . '/composer.json'), "Classic rejection must not prune composer.json ({$classicProfile}).");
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
[$exit] = runWizard($custom, $bin, 'pm4-vue');
verify($exit !== 0 && file_get_contents($custom . '/AGENTS.md') === "# Custom instructions\n", 'Customized AGENTS.md must be preserved.');

// Git host CLI: a non-blocking warning, decided by the repository's host. Deterministic: the stubs shadow any real CLI.
/** @return string directory holding stub gh / glab / git-credential-manager / git that are all usable ('present') or all unusable ('missing') */
function cliStubs(string $root, string $mode): string
{
    $dir = $root . '/cli-' . $mode;
    if (is_dir($dir)) {
        return $dir;
    }
    mkdir($dir, 0700);
    $usable = $mode === 'present';
    $body = [
        'gh' => $usable ? "#!/bin/sh\nexit 0\n" : "#!/bin/sh\nexit 1\n",
        'glab' => $usable ? "#!/bin/sh\necho '  --web --setup-git-credential-helper'\n" : "#!/bin/sh\necho '  --web'\n",
        'git-credential-manager' => $usable ? "#!/bin/sh\necho 2.6.1\n" : "#!/bin/sh\nexit 1\n",
        // Real git answers `git credential-manager` with "not a git command" (exit 1) when it is not installed.
        'git' => "#!/bin/sh\n[ \"\$1\" = credential-manager ] && exit " . ($usable ? '0' : '1') . "\nprintf 'git version 2.0.0\\n'\n",
    ];
    foreach ($body as $name => $script) {
        file_put_contents($dir . '/' . $name, $script);
        chmod($dir . '/' . $name, 0700);
    }

    return $dir;
}

$hostCases = [
    // [label, repo, mode, expected fragment in the output or null for no warning]
    ['github, no gh', 'https://github.com/acme/sample-package.git', 'missing', 'GitHub CLI (gh) is missing'],
    ['github, gh usable', 'https://github.com/acme/sample-package.git', 'present', null],
    ['gitlab self-managed, no glab', 'https://gitlab.acme.com/g/sample-package.git', 'missing', 'GitLab CLI (glab) is missing'],
    ['gitlab, glab too old', 'https://gitlab.com/g/sample-package.git', 'missing', 'gitlab.com needs you signed in'],
    ['gitlab, glab usable', 'https://gitlab.com/g/sample-package.git', 'present', null],
    ['bitbucket, no credential manager', 'https://bitbucket.org/acme/sample-package.git', 'missing', 'Git Credential Manager is missing'],
    ['azure, credential manager usable', 'https://dev.azure.com/o/p/_git/sample-package', 'present', null],
    ['unrecognised host gets no advice', 'https://git.acme.com/acme/sample-package.git', 'missing', null],
];
foreach ($hostCases as [$label, $repo, $mode, $expected]) {
    $path = fixture($source, $root, 'host-' . md5($label));
    [$exit, $output] = runWizard($path, $bin, 'pm4-vue', $repo, cliStubs($root, $mode));
    verify($exit === 0, "A missing git host CLI must never fail the wizard ({$label}): {$output}");
    if ($expected === null) {
        verify(!str_contains($output, 'missing or too old'), "No git host advice expected ({$label}): {$output}");
    } else {
        verify(str_contains($output, $expected), "Git host advice missing ({$label}): {$output}");
        verify(str_contains($output, 'never paste it'), "Advice must say the token is never pasted ({$label}).");
    }
}

$noRepo = fixture($source, $root, 'host-no-repo');
[$exit, $output] = runWizard($noRepo, $bin, 'pm4-vue', null, cliStubs($root, 'missing'));
verify($exit === 0 && !str_contains($output, 'missing or too old'), "Without a repository there is no git host advice: {$output}");

$secret = fixture($source, $root, 'host-credentials');
[$exit, $output] = runWizard($secret, $bin, 'pm4-vue', 'https://someone:ghp_secret123@github.com/acme/sample-package.git', cliStubs($root, 'present'));
verify($exit === 0, "A URL with credentials must still work: {$output}");
verify(!str_contains($output, 'ghp_secret123') && !str_contains($output, 'someone'), "A pasted credential must never be printed: {$output}");
verify(str_contains($output, 'credentials: they were dropped'), 'The wizard must say it dropped the credentials.');
verify(str_contains($output, 'git remote origin → https://github.com/acme/sample-package.git'), "The remote must be the clean URL: {$output}");

$renameFixture = fixture($source, $root, 'rename-identifiers');
mkdir($renameFixture . '/routes', 0700, true);
copy($source . '/routes/web.php', $renameFixture . '/routes/web.php');
copy($source . '/routes/api.php', $renameFixture . '/routes/api.php');
mkdir($renameFixture . '/src/Http/Controllers', 0700, true);
copy(
    $source . '/src/Http/Controllers/PackageSkeletonController.php',
    $renameFixture . '/src/Http/Controllers/PackageSkeletonController.php',
);
mkdir($renameFixture . '/src/Models', 0700, true);
copy($source . '/src/Models/Sample.php', $renameFixture . '/src/Models/Sample.php');
mkdir($renameFixture . '/src/Http/Middleware', 0700, true);
copy($source . '/src/Http/Middleware/AddToMenus.php', $renameFixture . '/src/Http/Middleware/AddToMenus.php');

[$renameExit, $renameOutput] = runWizard($renameFixture, $bin, 'pm4-vue');
verify($renameExit === 0, "Rename wizard failed: {$renameOutput}");

$renamedWebRoutes = file_get_contents($renameFixture . '/routes/web.php');
verify(
    !str_contains($renamedWebRoutes, 'package.skeleton'),
    'Route names must not keep the skeleton prefix after rename.',
);
verify(
    str_contains($renamedWebRoutes, 'package.sample-package.index'),
    'Route names must use the package slug after rename.',
);
$renamedApiRoutes = file_get_contents($renameFixture . '/routes/api.php');
verify(
    !str_contains($renamedApiRoutes, 'package.skeleton'),
    'API route names must not keep the skeleton prefix after rename.',
);
verify(
    str_contains($renamedApiRoutes, 'package.sample-package.fetch'),
    'API route names must use the package slug after rename.',
);
$renamedMenus = file_get_contents($renameFixture . '/src/Http/Middleware/AddToMenus.php');
verify(
    !str_contains($renamedMenus, 'package.skeleton'),
    'Menu route names must not keep the skeleton prefix after rename.',
);
verify(
    str_contains($renamedMenus, 'package.sample-package.tab.index')
    && str_contains($renamedMenus, 'package.sample-package.index'),
    'Menu entries must point at the renamed web route names.',
);
verify(
    str_contains($renamedMenus, "__('Sample Package')"),
    'Menu labels must use the package title after rename.',
);
verify(
    !is_file($renameFixture . '/src/Http/Controllers/PackageSkeletonController.php'),
    'The sample controller file must be renamed after rename.',
);
verify(
    is_file($renameFixture . '/src/Http/Controllers/SamplePackageController.php'),
    'The sample controller file must match the package PascalCase name.',
);
$renamedSample = file_get_contents($renameFixture . '/src/Models/Sample.php');
verify(
    str_contains($renamedSample, "'sample_sample_package'"),
    'The sample table name must be unique to the package slug.',
);

// The scaffold commit runs `git add -A`: local secrets and agent state must be ignored, shared agent files must not.
/** @return bool true when git ignores $path in $repository (tracked or not) */
function gitIgnores(string $repository, string $path): bool
{
    $process = proc_open(
        ['git', '-C', $repository, 'check-ignore', '--quiet', '--no-index', $path],
        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
    );
    verify(is_resource($process), 'Could not run git check-ignore.');
    $error = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $exit = proc_close($process);
    verify($exit === 0 || $exit === 1, "git check-ignore failed for {$path}: {$error}");

    return $exit === 0;
}

$ignoreRepository = $root . '/gitignore';
mkdir($ignoreRepository, 0700);
exec('git init --quiet ' . escapeshellarg($ignoreRepository), $initOutput, $initExit);
verify($initExit === 0, 'Could not create a git repository for the .gitignore checks.');
copy($source . '/.gitignore', $ignoreRepository . '/.gitignore');

$mustIgnore = [
    '.env',
    '.env.local',
    '.env.backup',
    '.pm-auth-a1b2c3',
    '.pm-oauth-a1b2c3',
    '.agents/.pm-skills-install.lock',
    '.agents/.pm-skills-stage-a1b2c3/new/skill/SKILL.md',
    '.pm-skills-lock-a1b2c3',
    'pm-skills-archive.json',
    'pm-skills-bootstrap.php',
    '.claude/settings.local.json',
    '.claude/worktrees/feature/README.md',
    '.codegraph/codegraph.db',
    '.opencode-home/config.json',
    '.DS_Store',
];
foreach ($mustIgnore as $path) {
    verify(gitIgnores($ignoreRepository, $path), "{$path} must be git-ignored so `git add -A` never commits it.");
}

$mustCommit = [
    '.env.example',
    '.agents/pm-project.json',
    '.agents/skills/upsert-script-php/SKILL.md',
    '.agents/skills/pm-analyze/bin/darwin-arm64/pm-analyze',
    'pm-skills-lock.json',
    '.processmaker/cli/pm-oauth.php',
    '.processmaker/cli/pm-auth.php',
    '.mcp.json',
    '.cursor/mcp.json',
    '.vscode/mcp.json',
    'opencode.json',
    '.claude/settings.json',
    'public/js/package.js',
];
foreach ($mustCommit as $path) {
    verify(!gitIgnores($ignoreRepository, $path), "{$path} must stay committed: skills and agents read it.");
}

echo "Project context wizard integration checks passed.\n";
