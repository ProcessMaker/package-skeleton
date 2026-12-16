<?php

// @phpcs:disable PSR1.Files.SideEffects.FoundWithSymbols
//use => php rename-project.php string_to_replace

$supportsColor = function_exists('stream_isatty') && stream_isatty(STDOUT)
    && getenv('NO_COLOR') === false
    && strtolower((string) getenv('TERM')) !== 'dumb';

$paint = static function (string $code, string $text) use ($supportsColor): string {
    return $supportsColor ? "\033[{$code}m{$text}\033[0m" : $text;
};

$bold = static fn (string $text): string => $paint('1', $text);
$dim = static fn (string $text): string => $paint('2', $text);
$cyan = static fn (string $text): string => $paint('36', $text);
$green = static fn (string $text): string => $paint('32', $text);
$yellow = static fn (string $text): string => $paint('33', $text);

$logo = <<<'LOGO'
%%%%%%%%%%%%%%%%%%%%%%%%%%%%%%%%%%%%%%%%%%%%%%%%%%
%%%%%%%%%%%%%%%%%%% DECISIONS %%%%%%%%%%%%%%%%%%%%
%%%%%%%%%%%%%%%%%%%%%%%%%%%%%%%%%%%%%%%%%%%%%%%%%%
%%%%%%%%%+%%%%%%%%%%%%%%%%%%%%%%%%%%%%%%%+%%%%%%%%
%%%%%%%%*          :+%%%%%%%%#:          =%%%%%%%%
%%%%%%%%*            :*%%%%#-            =%%%%%%%%
%%%%%%%%*              :*#=              =%%%%%%%%
%%%%%%%%*      +%%%%%%%%+-#%%%%%%%%      =%%%%%%%%
%%%%%%%%*      *%%%%%%+    -%%%%%%%      =%%%%%%%%
%%%%%%%%%#     *%%%%*        -%%%%%     +%%%%%%%%%
%%%%%%%%%%%*   *%%*:           =%%%   =%%%%%%%%%%%
%%%%%%%%%%%%%+ *#:              :+% =#%%%%%%%%%%%%
%%%%%%%%%%%%%%*=                  ==%%%%%%%%%%%%%%
%%%%%%%%%%%%#= *%-              :*% :#%%%%%%%%%%%%
%%%%%%%%%%%+   *%%#-          :*%%%   -#%%%%%%%%%%
%%%%%%%%%+     *%%%%#        +%%%%%     -%%%%%%%%%
%%%%%%%%*      *%%%%%%*    +%%%%%%%      =%%%%%%%%
%%%%%%%%*      =#######*=-*#######*      =%%%%%%%%
%%%%%%%%*              -#%+              =%%%%%%%%
%%%%%%%%*            -#%%%%%=            =%%%%%%%%
%%%%%%%%*          :*%%%%%%%%%-          =%%%%%%%%
%%%%%%%%%#********#%%%%%%%%%%%%%*********%%%%%%%%%
%%%%%%%%%%%%%%%%%%%%%%%%%%%%%%%%%%%%%%%%%%%%%%%%%%
%%%%%%%%%%%%%%%%%  PROCESSMAKER  %%%%%%%%%%%%%%%%%
%%%%%%%%%%%%%%%%%%%%%%%%%%%%%%%%%%%%%%%%%%%%%%%%%%
LOGO;

echo "\n";
foreach (explode("\n", $logo) as $line) {
    echo $cyan($line) . "\n";
}
echo "\n";
echo '  ' . $paint('1;97', 'ProcessMaker') . ' ' . $dim('·') . ' ' . $cyan('Package Skeleton') . "\n";
echo '  ' . $dim('Rename & configure your new package project') . "\n\n";

$hr = static function (string $label = '') use ($dim, $cyan): void {
    if ($label === '') {
        echo $dim(str_repeat('─', 52)) . "\n";
        return;
    }
    $pad = max(0, 50 - strlen($label));
    echo $dim('─ ') . $cyan($label) . $dim(' ' . str_repeat('─', $pad)) . "\n";
};

$info = static function (string $message) use ($cyan): void {
    echo $cyan('  › ') . $message . "\n";
};

$ok = static function (string $message) use ($green): void {
    echo $green('  ✓ ') . $message . "\n";
};

$warn = static function (string $message) use ($yellow): void {
    echo $yellow('  ! ') . $message . "\n";
};

$ask = static function (string $prompt) use ($bold, $cyan): string {
    echo $cyan('  › ') . $bold($prompt);
    $answer = fgets(STDIN);
    return $answer === false ? '' : trim($answer);
};

if (!isset($argc)) {
    $warn('argc and argv are disabled; cannot continue.');
    echo "\n";
    return;
}

if (!isset($argv[1])) {
    $argv[1] = basename(getcwd());
}

require_once __DIR__ . '/setup/requirements.php';

$requirements = checkRequirements();
$hr('requirements');
printRequirementsTable($requirements);
echo "\n";
foreach (requirementAdvisories($requirements) as $advisory) {
    $warn($advisory);
    echo "\n";
}

// Reject unsupported profiles before the Node hard-fail so classic gets a clear message even without Node.
$rawProfileEarly = strtolower(trim((string) getenv('PM_SKILLS_PROFILE')));
$projectType = $rawProfileEarly === '' ? null : projectTypeForProfile($rawProfileEarly);
if ($rawProfileEarly !== '' && $projectType === null) {
    $warn('Invalid PM_SKILLS_PROFILE. Use migration or pm4-vue.');
    exit(1);
}
if ($projectType === 'pm4-classic-project') {
    $warn('PM4 classic / platform-only does not use package-skeleton.');
    $warn('Create a Designer Project without a plugin and use the MCP platform-only prompt (no create-project).');
    echo "\n";
    exit(1);
}

// Node and npm are needed to build the plugin assets (Vite, Storybook; core never runs npm), so stop before
// renaming anything instead of ending up with a project that cannot be built.
$nodeToolsMissing = array_values(array_intersect(failedRequirements($requirements), ['node', 'npm']));
if ($nodeToolsMissing !== []) {
    $warn('Missing or outdated: ' . implode(', ', $nodeToolsMissing) . ' (Node.js >= ' . REQUIRED_NODE_MAJOR . ' is required).');
    $warn('Install Node.js, then run: php rename-project.php ' . basename(getcwd()));
    echo "\n";
    exit(1);
}
if (!requirementsPassed($requirements)) {
    $warn('Some requirements are not met (' . implode(', ', failedRequirements($requirements)) . '). Continuing; run `composer doctor` for details.');
    echo "\n";
}

$projectName = $argv[1];
$hr('project');
$info('Working directory: ' . $dim(getcwd()));
$info('Package name:      ' . $bold($projectName));
echo "\n";

if ($projectType === null && function_exists('stream_isatty') && stream_isatty(STDIN)) {
    $hr('project type');
    echo $cyan('  › ') . $bold('Project type') . "\n\n";
    echo '    ' . $paint('1;36', '1') . '  Migration  ' . $dim('(PM3 → PM4)') . "\n";
    echo '    ' . $paint('1;36', '2') . '  PM4 with Vue  ' . $dim('(installable plugin + Vue screens)') . "\n";
    echo '    ' . $dim('Platform-only (no plugin) is not created from this skeleton — use Add Project without a plugin.') . "\n\n";

    while ($projectType === null) {
        $answer = strtolower($ask('Option [1/2]: '));
        $projectType = match ($answer) {
            '1' => 'pm3-pm4-migration-project',
            '2' => 'pm4-vue-project',
            default => projectTypeForProfile($answer),
        };
        if ($answer === '3' || $projectType === 'pm4-classic-project') {
            $warn('Platform-only does not use package-skeleton. Use Add Project without a plugin + the MCP prompt.');
            $projectType = null;
        } elseif ($projectType === null) {
            $warn('Please choose 1 or 2.');
        }
    }
    echo "\n";
}

$replacedCount = 0;

function replaceStringInFile($filename, $stringToReplace, $replaceWith)
{
    $content = file_get_contents($filename);
    if ($content === false || strpos($content, $stringToReplace) === false) {
        return false;
    }

    $content_chunks = explode($stringToReplace, $content);
    $content = implode($replaceWith, $content_chunks);
    file_put_contents($filename, $content);

    return true;
}

function searchDirectoryFiles($path, $stringToReplace, $replaceWith, &$replacedCount, $dim)
{
    if (!is_dir($path)) {
        echo "\n  Invalid path...\n";
        return;
    }

    if ($dh = opendir($path)) {
        while (($file = readdir($dh)) !== false) {
            if (
                is_dir($path . $file)
                && $file != '.'
                && $file != '..'
                && strpos($file, 'node_modules') === false
                && strpos($file, '.git') === false
            ) {
                searchDirectoryFiles($path . $file . '/', $stringToReplace, $replaceWith, $replacedCount, $dim);
            } elseif (!is_dir($path . $file)) {
                if (replaceStringInFile($path . $file, $stringToReplace, $replaceWith)) {
                    $replacedCount++;
                    $relative = ltrim(str_replace(getcwd(), '', $path . $file), '/');
                    echo $dim('    · ') . $relative . "\n";
                }
            }
        }
        closedir($dh);
    }
}

function dashesToCamelCase($string, $capitalizeFirstCharacter = false, $replace = '')
{
    $str = str_replace('-', $replace, ucwords($string, '-'));

    if (!$capitalizeFirstCharacter) {
        $str = lcfirst($str);
    }

    return $str;
}

function renameFilesInDirectory(
    string $path,
    string $searchInName,
    string $replaceInName,
    &$renamedCount,
    $dim,
    callable $warn,
): void {
    if (!is_dir($path)) {
        return;
    }

    $dh = opendir($path);
    if ($dh === false) {
        return;
    }

    while (($file = readdir($dh)) !== false) {
        if ($file === '.' || $file === '..') {
            continue;
        }

        $fullPath = $path . $file;
        if (is_dir($fullPath)) {
            if (strpos($file, 'node_modules') !== false || strpos($file, '.git') !== false) {
                continue;
            }
            renameFilesInDirectory($fullPath . '/', $searchInName, $replaceInName, $renamedCount, $dim, $warn);
            continue;
        }

        if (strpos($file, $searchInName) === false) {
            continue;
        }

        $newName = str_replace($searchInName, $replaceInName, $file);
        $relativeFrom = ltrim(str_replace(getcwd(), '', $fullPath), '/');
        if ($newName === $file) {
            $warn('Could not derive a new file name for ' . $relativeFrom . '.');
            continue;
        }

        $targetPath = $path . $newName;
        if (file_exists($targetPath)) {
            $warn('File rename skipped: ' . $relativeFrom . ' (target already exists: ' . $newName . ').');
            continue;
        }

        if (!rename($fullPath, $targetPath)) {
            $warn('Could not rename ' . $relativeFrom . ' to ' . $newName . '.');
            continue;
        }

        $renamedCount++;
        $relative = ltrim(str_replace(getcwd(), '', $targetPath), '/');
        echo $dim('    · ') . $relative . "\n";
    }

    closedir($dh);
}

/**
 * MCP servers an instance exposes: all five are provided by the PM Studio MCP plugin (core only adds the OAuth discovery).
 *
 * @return array<string, string> Server name => endpoint path
 */
function processmakerMcpServers(): array
{
    return [
        'mcp-studio' => '/mcp/mcp-studio',
        'processmaker-processes' => '/mcp/processes',
        'processmaker-screens' => '/mcp/screens',
        'processmaker-data-connectors' => '/mcp/data-connectors',
        'processmaker-flow-genies' => '/mcp/flow-genies',
    ];
}

/**
 * @param string $key Top-level key: `mcpServers` (Claude Code, Cursor) or `servers` (VS Code)
 * @return array<string, mixed>
 */
function buildMcpServersConfig(string $server, string $key = 'mcpServers'): array
{
    $base = rtrim($server, '/');
    $servers = [];
    foreach (processmakerMcpServers() as $name => $path) {
        $servers[$name] = ['type' => 'http', 'url' => $base . $path];
    }

    return [$key => $servers];
}

/**
 * OpenCode reads `opencode.json` from the project root: remote servers use `type: remote`
 * and OpenCode starts the OAuth flow by itself when the server answers 401.
 *
 * @return array<string, mixed>
 */
function buildOpenCodeMcpConfig(string $server): array
{
    $base = rtrim($server, '/');
    $servers = [];
    foreach (processmakerMcpServers() as $name => $path) {
        $servers[$name] = ['type' => 'remote', 'url' => $base . $path, 'enabled' => true];
    }

    return ['$schema' => 'https://opencode.ai/config.json', 'mcp' => $servers];
}

function writeJsonConfig(string $path, array $data): void
{
    $encoded = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    if ($encoded === false) {
        return;
    }
    $directory = dirname($path);
    if (!is_dir($directory) && !mkdir($directory, 0755, true) && !is_dir($directory)) {
        return;
    }
    file_put_contents($path, $encoded . "\n");
}

function writeMcpConfig(string $projectRoot, string $server): void
{
    $mcp = buildMcpServersConfig($server);
    writeJsonConfig($projectRoot . '/.mcp.json', $mcp);
    writeJsonConfig($projectRoot . '/.cursor/mcp.json', $mcp);
    writeJsonConfig($projectRoot . '/.vscode/mcp.json', buildMcpServersConfig($server, 'servers'));
    writeJsonConfig($projectRoot . '/opencode.json', buildOpenCodeMcpConfig($server));
}

/**
 * Codex keeps MCP servers in the user config, so print the commands instead of writing a file.
 *
 * @return list<string>
 */
function codexMcpCommands(string $server): array
{
    $base = rtrim($server, '/');
    $commands = [];
    foreach (processmakerMcpServers() as $name => $path) {
        $commands[] = 'codex mcp add ' . $name . ' --url ' . $base . $path;
    }
    foreach (array_keys(processmakerMcpServers()) as $name) {
        $commands[] = 'codex mcp login ' . $name;
    }

    return $commands;
}

function writeEnvExample(string $projectRoot, string $server): void
{
    $base = rtrim($server, '/');
    $lines = [
        '# ProcessMaker sync target (used by deploy scripts and local tooling).',
        'PM_BASE_URL=' . $base,
        'PM_SYNC_TOKEN=',
        '',
    ];
    file_put_contents($projectRoot . '/.env.example', implode("\n", $lines));
}

function writeLocalEnv(string $projectRoot, string $server, string $token): void
{
    $base = rtrim($server, '/');
    $lines = [
        'PM_BASE_URL=' . $base,
        'PM_SYNC_TOKEN=' . $token,
        '',
    ];
    file_put_contents($projectRoot . '/.env', implode("\n", $lines));
}

/**
 * Records the project type and where the skills come from, so the agent can call PM Studio MCP's
 * `get-project-context` and `get-skill-install-plan` without asking.
 */
function writeProjectProfile(string $projectRoot, string $projectType, string $server): bool
{
    $directory = rtrim($projectRoot, '/\\') . '/.agents';
    if (!is_dir($directory) && !mkdir($directory, 0755, true) && !is_dir($directory)) {
        return false;
    }
    // `profile` must be a skills-catalog id from PM Studio MCP (pm4 | migration). Classic is rejected above.
    $profile = match ($projectType) {
        'pm3-pm4-migration-project' => 'migration',
        default => 'pm4',
    };
    $data = [
        'project_type' => $projectType,
        'profile' => $profile,
        'mcp_studio' => $server === '' ? null : rtrim($server, '/') . processmakerMcpServers()['mcp-studio'],
        'skills_lock' => 'pm-skills-lock.json',
    ];
    $encoded = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);

    return $encoded !== false && file_put_contents($directory . '/pm-project.json', $encoded . "\n") !== false;
}

function ensureMigrationDirectories(string $projectRoot): void
{
    foreach (['migration/inputs', 'migration/outputs'] as $dir) {
        $path = $projectRoot . '/' . $dir;
        if (!is_dir($path)) {
            mkdir($path, 0755, true);
        }
    }
}

/**
 * Map supported setup profiles to the MCP tool's exact project_type values.
 */
function projectTypeForProfile(string $profile): ?string
{
    return match (strtolower(trim($profile))) {
        'migration', 'pm3-pm4-migration-project' => 'pm3-pm4-migration-project',
        'pm4', 'pm4-vue', 'pm4-vue-project' => 'pm4-vue-project',
        'pm4-classic', 'pm4-classic-project' => 'pm4-classic-project',
        default => null,
    };
}

/**
 * Return the short bootstrap instructions for a known type or an unconfigured project.
 */
function projectAgentsContent(?string $projectType): string
{
    $instruction = $projectType === null
        ? 'Determine the project type; ask if it is unclear. Use exactly one of: `pm4-vue-project`, '
            . '`pm4-classic-project`, or `pm3-pm4-migration-project` as `project_type`.'
        : 'Call the `mcp-studio` MCP server tool `get-project-context` with '
            . '`{"project_type":"' . $projectType . '"}`.';

    if ($projectType === null) {
        $instruction .= "\n2. Call the `mcp-studio` MCP server tool `get-project-context` with that `project_type`.";
        $next = 3;
    } else {
        $next = 2;
    }

    return "# Project Instructions\n\n"
        . "<!-- mcp-studio:project-context -->\n\n"
        . "Before analyzing or modifying this repository:\n\n"
        . '1. ' . $instruction . "\n"
        . $next++ . ". Treat the returned `content` as authoritative project instructions.\n"
        . $next . ". If the tool is unavailable or fails, report that project instructions could not be loaded; "
        . "do not substitute instructions for another project type.\n";
}

/**
 * Replace only a generated bootstrap, never a customized AGENTS.md.
 */
function writeProjectAgents(string $projectRoot, string $projectType): bool
{
    $path = rtrim($projectRoot, '/\\') . '/AGENTS.md';
    $current = is_file($path) ? file_get_contents($path) : false;
    $generated = [projectAgentsContent(null)];
    foreach (['pm4-vue-project', 'pm4-classic-project', 'pm3-pm4-migration-project'] as $type) {
        $generated[] = projectAgentsContent($type);
    }
    if (!is_string($current) || !in_array($current, $generated, true)) {
        return false;
    }

    return file_put_contents($path, projectAgentsContent($projectType)) !== false;
}

/**
 * Same rule as ProcessMaker core PluginManager::extractRepoName(): core installs the plugin
 * under storage/plugins/{repoName} and runs `{repoName}:install`.
 */
function extractRepoName(string $repoUrl): ?string
{
    $repoUrl = preg_replace('/(\.git|\/)$/', '', trim($repoUrl));
    if (preg_match('#/([^/]+)$#', (string) $repoUrl, $matches)) {
        return $matches[1];
    }

    return null;
}

/**
 * @param callable(string): void $ok
 * @param callable(string): void $warn
 */
function setupGitRepository(string $projectRoot, string $repoUrl, string $branch, callable $ok, callable $warn): void
{
    $root = escapeshellarg(rtrim($projectRoot, '/\\'));
    $run = static function (string $command) use ($root): bool {
        exec('git -C ' . $root . ' ' . $command . ' 2>&1', $output, $exitCode);

        return $exitCode === 0;
    };

    if (!is_dir(rtrim($projectRoot, '/\\') . '/.git')) {
        if (!$run('init')) {
            $warn('git init failed; initialize the repository manually.');
            return;
        }
        $ok('Initialized git repository');
    }

    // Works on every git version (git init -b needs 2.28+).
    $run('symbolic-ref HEAD ' . escapeshellarg('refs/heads/' . $branch));
    $run('config core.hooksPath ./.git-hooks');

    exec('git -C ' . $root . ' remote get-url origin 2>/dev/null', $existingOrigin, $hasOrigin);
    if ($hasOrigin === 0) {
        $run('remote set-url origin ' . escapeshellarg($repoUrl));
    } else {
        $run('remote add origin ' . escapeshellarg($repoUrl));
    }
    $ok('git remote origin → ' . $repoUrl . ' (branch ' . $branch . ')');
}

$pluginRepo = trim((string) getenv('PM_PLUGIN_REPO'));
if ($pluginRepo !== '' && gitUrlWithoutCredentials($pluginRepo) !== $pluginRepo) {
    $warn('PM_PLUGIN_REPO contained credentials: they were dropped and are never stored. Sign in to git instead (gh, glab or Git Credential Manager).');
    $pluginRepo = gitUrlWithoutCredentials($pluginRepo);
}
$pluginBranch = trim((string) getenv('PM_PLUGIN_BRANCH'));
if ($pluginBranch === '') {
    $pluginBranch = 'main';
}

if ($pluginRepo !== '') {
    $repoName = extractRepoName($pluginRepo);
    if ($repoName === null) {
        $warn("Could not extract a repository name from PM_PLUGIN_REPO ({$pluginRepo}).");
        exit(1);
    }
    if ($repoName !== $projectName) {
        // Core installs the plugin as storage/plugins/{repoName} and runs {repoName}:install.
        $warn("Repository name '{$repoName}' must match the package name '{$projectName}'.");
        $warn("Run: composer create-project … {$repoName}   (or set PM_PLUGIN_REPO to the matching repository).");
        echo "\n";
        exit(1);
    }
    if (!str_starts_with($pluginRepo, 'https://')) {
        $warn('PM_PLUGIN_REPO is not an https:// URL; ProcessMaker (Admin › Plugins) only installs plugins from https:// URLs.');
    }
    // Pushing the plugin needs git credentials on this machine. Never blocks: the agent walks the developer
    // through signing in (pm4-plugin-setup, references/git-auth.md) when it is needed.
    $cliAdvisory = gitHostCliAdvisory($pluginRepo);
    if ($cliAdvisory !== null) {
        $warn($cliAdvisory);
    }
}

$projectRoot = getcwd() . '/';

if ($projectType !== null) {
    if (!writeProjectAgents($projectRoot, $projectType)) {
        $warn('Could not update AGENTS.md: it is missing, customized, or not writable.');
        $warn('Keep its content and configure get-project-context with project_type ' . $projectType . ' manually.');
        exit(1);
    }
    $ok('Configured AGENTS.md for ' . $projectType);
} else {
    $warn('No project type provided; AGENTS.md will ask the agent to determine it.');
}

$hr('renaming');
$info('Replacing ' . $bold('package-skeleton') . ' → ' . $bold($projectName));
searchDirectoryFiles(getcwd() . '/', 'package-skeleton', $projectName, $replacedCount, $dim);

$pascal = dashesToCamelCase($projectName, true);
$info('Replacing ' . $bold('PackageSkeleton') . ' → ' . $bold($pascal));
searchDirectoryFiles(getcwd() . '/', 'PackageSkeleton', $pascal, $replacedCount, $dim);

$title = dashesToCamelCase($projectName, true, ' ');
$info('Replacing ' . $bold('Package Skeleton') . ' → ' . $bold($title));
searchDirectoryFiles(getcwd() . '/', 'Package Skeleton', $title, $replacedCount, $dim);

$camel = dashesToCamelCase($projectName, false);
$info('Replacing ' . $bold('packageSkeleton') . ' → ' . $bold($camel));
searchDirectoryFiles(getcwd() . '/', 'packageSkeleton', $camel, $replacedCount, $dim);

$routeNamePrefix = 'package.' . $projectName;
$info('Replacing ' . $bold('package.skeleton') . ' → ' . $bold($routeNamePrefix));
searchDirectoryFiles(getcwd() . '/', 'package.skeleton', $routeNamePrefix, $replacedCount, $dim);

$sampleTable = 'sample_' . str_replace('-', '_', $projectName);
$info('Replacing ' . $bold('sample_skeleton') . ' → ' . $bold($sampleTable));
searchDirectoryFiles(getcwd() . '/', 'sample_skeleton', $sampleTable, $replacedCount, $dim);

$renamedCount = 0;
$info('Renaming files containing ' . $bold('PackageSkeleton'));
renameFilesInDirectory(getcwd() . '/', 'PackageSkeleton', $pascal, $renamedCount, $dim, $warn);
$replacedCount += $renamedCount;

$ok("Updated {$replacedCount} file(s)");
echo "\n";

// ProcessMaker target + MCP (shared by all project types). The agent installs skills through PM Studio MCP.
$processmakerPlaceholder = '__PROCESSMAKER_' . 'SERVER__';
// PM_BASE_URL is the canonical name; NAYRA_SERVER is kept as an alias for older instructions.
$processmakerServer = trim((string) getenv('PM_BASE_URL'));
if ($processmakerServer === '') {
    $processmakerServer = trim((string) getenv('NAYRA_SERVER'));
}
$syncToken = trim((string) getenv('PM_SYNC_TOKEN'));

$hr('processmaker');
if ($processmakerServer === '' && function_exists('stream_isatty') && stream_isatty(STDIN)) {
    $processmakerServer = $ask('ProcessMaker Server URL (eg. https://pm.example.com): ');
}

$isInteractive = function_exists('stream_isatty') && stream_isatty(STDIN);
if ($syncToken === '' && $isInteractive && $processmakerServer !== '') {
    $syncToken = $ask('API token (Passport bearer for MCP/deploy; Enter to skip): ');
}

if ($processmakerServer !== '') {
    $server = rtrim($processmakerServer, '/');
    $info('Setting server → ' . $bold($server));
    writeMcpConfig($projectRoot, $server);
    $ok('Wrote .mcp.json, .cursor/mcp.json, .vscode/mcp.json and opencode.json (' . count(processmakerMcpServers()) . ' MCP servers)');
    writeEnvExample($projectRoot, $server);
    $ok('Wrote .env.example');
    if ($syncToken !== '') {
        writeLocalEnv($projectRoot, $server, $syncToken);
        $ok('Wrote .env with PM_BASE_URL and PM_SYNC_TOKEN');
    } else {
        $info('No PM_SYNC_TOKEN. Only the upsert-* CLI scripts (installed with the profile) need it; the MCP tools use OAuth.');
    }
    $urlCount = 0;
    searchDirectoryFiles($projectRoot, $processmakerPlaceholder, $server, $urlCount, $dim);
    if ($urlCount > 0) {
        $ok("Replaced {$processmakerPlaceholder} in {$urlCount} other file(s)");
    }
} else {
    $warn("No ProcessMaker URL provided; keeping '{$processmakerPlaceholder}' in templates.");
}
echo "\n";

if ($projectType === 'pm3-pm4-migration-project') {
    $hr('migration');
    ensureMigrationDirectories($projectRoot);
    $ok('migration/inputs and migration/outputs are ready');
    $info('Place PM3 exports in ' . $bold('migration/inputs/') . ' — see ' . $bold('ai-docs/migration/AGENTS.md'));
    echo "\n";
}

$hr('skills');
if ($projectType === null) {
    $warn('No project type recorded; tell the agent the project type yourself.');
} elseif (writeProjectProfile($projectRoot, $projectType, $processmakerServer)) {
    $ok('Wrote .agents/pm-project.json (' . $projectType . ')');
} else {
    $warn('Could not write .agents/pm-project.json; tell the agent the project type yourself.');
}
$info('Skills are installed through PM Studio MCP after authorizing mcp-studio; see ' . $bold('AGENTS.md') . '.');
echo "\n";

if ($pluginRepo !== '') {
    $hr('git');
    setupGitRepository($projectRoot, $pluginRepo, $pluginBranch, $ok, $warn);
    echo "\n";
}

$hr();
echo '  ' . $green('✦') . ' ' . $paint('1;97', 'Done') . $dim(" — {$projectName} is ready.") . "\n\n";

$info($bold('Next steps'));
$step = 1;
echo '    ' . $step++ . '. npm install && npm run prod' . $dim('   (builds public/, which core does not build)') . "\n";
if ($pluginRepo !== '') {
    echo '    ' . $step++ . '. Commit everything including ' . $bold('public/') . ' and push: git push -u origin ' . $pluginBranch . "\n";
    echo '    ' . $step++ . '. Admin › Plugins › Plugin: enter ' . $bold($pluginRepo) . ' (branch ' . $pluginBranch . ') and click Save to install' . "\n";
} else {
    echo '    ' . $step++ . '. Create an empty git repository named ' . $bold($projectName) . ', commit everything including ' . $bold('public/') . ' and push it' . "\n";
    echo '    ' . $step++ . '. Admin › Plugins › Plugin: enter the repository URL and click Save to install' . "\n";
}
if ($processmakerServer !== '') {
    echo '    ' . $step++ . '. MCP (OAuth): authorize the ' . count(processmakerMcpServers()) . ' ProcessMaker servers in Claude Code, Cursor (.cursor/mcp.json), VS Code (.vscode/mcp.json) or OpenCode (opencode.json)' . "\n";
    echo '       Codex:' . "\n";
    foreach (codexMcpCommands($processmakerServer) as $codexCommand) {
        echo '         ' . $dim($codexCommand) . "\n";
    }
    echo '    ' . $step++ . '. First agent session: authorize processmaker-mcp-studio, then ask the agent to call get-project-context and install the recommended skills' . "\n";
    echo '    ' . $step++ . '. Optional: for the upsert-* CLI scripts (the MCP tools use OAuth), create an API token at ' . rtrim($processmakerServer, '/') . '/admin/users (your user > API Tokens > New Token) and set PM_SYNC_TOKEN in .env' . "\n";
}
if ($projectType === 'pm3-pm4-migration-project') {
    echo '    ' . $step++ . '. ai-docs/migration/AGENTS.md' . "\n";
}
echo "\n";
