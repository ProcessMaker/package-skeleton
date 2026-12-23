# Processmaker Package Skeleton
This package provides the necessary base code to start the developing a package in ProcessMaker 4.

## Requirements

| Tool | Version | Used for |
| --- | --- | --- |
| PHP | >= 8.4 with `curl`, `json`, `mbstring`, `tokenizer`, `xmlwriter`, `simplexml` | the setup wizard, `upsert-*` deploy scripts, code style tools |
| Composer | 2.x | `create-project`, `composer cs` |
| Node.js + npm | >= 22 (24 recommended, see `.nvmrc`) | Vite, Storybook (`npm run prod`) |
| Git | any recent | pushing the plugin; ProcessMaker installs plugins from a git URL |
| Git host CLI | `gh` (GitHub), `glab` (GitLab), Git Credential Manager (Bitbucket, Azure DevOps) | signing in to the plugin repository from your own terminal and browser, so no token is ever pasted anywhere. Not needed for a host you sign in to another way (SSH) |

Node.js 20 is end-of-life and no longer receives security fixes, so it is rejected. Keep Node.js on the latest patch of its line: security fixes ship as patch releases. The check below prints a warning (it never fails) when a newer patch of your Node.js line exists; set `PM_SKIP_NODE_PATCH_CHECK=1` to skip that lookup (it is also skipped silently when nodejs.org is unreachable).

Pushing the plugin needs git credentials on your machine. With the host's CLI you sign in once through the browser (`gh auth login --web && gh auth setup-git`, `glab auth login --web --setup-git-credential-helper`, or Git Credential Manager, which opens a browser on the first push) and the token stays in your system keychain. The setup wizard prints a warning, never an error, when `PM_PLUGIN_REPO` points to a host whose CLI is missing. It also drops any `user:token@` pasted into that URL, so a credential is never printed or stored in `.git/config`.

Check them with `composer doctor` (or `composer run-script doctor` / `php setup/requirements.php`; the last also supports `--json`). It exits with a non-zero code when something is missing.

Package PHP tests normally run inside ProcessMaker core: `./vendor/bin/phpunit storage/plugins/{package-name}/tests/{test_path}`. The setup wizard integration test runs independently: `php tests/setup/project-context-wizard-test.php`.

## Create project (recommended)

```bash
composer create-project --stability=dev processmaker/package-skeleton:dev-feature/FOUR-34328 my-package
```

The post-install wizard checks the requirements (it stops if Node.js is missing), asks for **Migration** or **PM4 with Vue**, then **ProcessMaker URL**, **API token** (optional), writes the MCP config for Claude Code (`.mcp.json`), Cursor (`.cursor/mcp.json`), VS Code (`.vscode/mcp.json`) and OpenCode (`opencode.json`) with the 5 ProcessMaker MCP servers (mcp-studio, processes, screens, data-connectors, flow-genies), writes `.env.example`, and writes a short `AGENTS.md` instructing agents to call `get-project-context` with the selected `project_type`. **Platform-only (PM4 classic) does not use this skeleton** — create a Designer Project without a plugin and use the MCP platform-only prompt. **The wizard does not install skills and needs no GitHub access for them**: the first agent session installs them through the `mcp-studio` server. Authorize the MCP servers with OAuth in your IDE. For Codex, the wizard prints the `codex mcp add` / `codex mcp login` commands to run. The target must have PM Studio MCP installed and expose `/mcp/mcp-studio`. The wizard does not itself call the MCP tool; the agent calls it when working on the project.

Asset publish, in order. With `processmaker-mcp-studio` connected the agent uses the `upsert-*` MCP tools (no token). The CLI scripts below call the PM Studio MCP deploy API and need `PM_BASE_URL` / `PM_SYNC_TOKEN`; the PM Studio MCP plugin must be installed and enabled on the instance. The scripts come from the PM Studio MCP skills catalog, not from this repository: the first agent session installs them with the profile, so they do not exist right after `composer create-project`:

```bash
php .agents/skills/upsert-script-php/scripts/upsert-script.php projects/{slug}/scripts/my-script.php
php .agents/skills/upsert-screen-yaml/scripts/upsert-screen.php projects/{slug}/screens/my-screen.yaml
php .agents/skills/upsert-process-bpmn/scripts/sync-process.php upsert projects/{slug}/bpmn/my-process.xml
```

### Non-interactive

```bash
PM_SKILLS_PROFILE=migration PM_BASE_URL=https://pm.example.com \
PM_PLUGIN_REPO=https://github.com/my-org/my-package.git PM_PLUGIN_BRANCH=main \
  composer create-project --no-interaction --stability=dev processmaker/package-skeleton:dev-feature/FOUR-34328 my-package
```

| Variable | Meaning |
| --- | --- |
| `PM_SKILLS_PROFILE` | `pm4-vue` (PM4 Vue) or `migration` (PM3 → PM4). `pm4` remains an alias for `pm4-vue`. Exact tool values `pm4-vue-project` and `pm3-pm4-migration-project` are also accepted. `pm4-classic` / `pm4-classic-project` are rejected (platform-only does not use this skeleton). An invalid value fails; without a value in non-interactive mode the agent must determine the type. Skills are installed through PM Studio MCP by the agent, not by the wizard. |
| `PM_BASE_URL` | ProcessMaker URL used for the MCP config and `.env`. `NAYRA_SERVER` is still accepted as an alias. |
| `PM_SYNC_TOKEN` | Optional. ProcessMaker API token for the `upsert-*` deploy scripts (create it at `<PM_BASE_URL>/admin/users` > your user > API Tokens). Written to `.env` (git-ignored). Only the CLI fallback needs it: the MCP tools (including the `upsert-*` ones) use OAuth. |
| `PM_PLUGIN_REPO` | `https://` URL of the plugin's git repository. The repository name **must equal the package name** (the wizard stops otherwise): ProcessMaker installs the plugin as `storage/plugins/{repo-name}` and runs `{repo-name}:install`. The wizard then runs `git init`, sets the branch and adds `origin`. |
| `PM_PLUGIN_BRANCH` | Branch to use with `PM_PLUGIN_REPO`. Defaults to `main`. |

## Install the plugin in ProcessMaker

ProcessMaker installs a plugin with `git clone`, `composer install` and `{package-name}:install` (which publishes the assets). It **never runs `npm`**, so build and commit the assets first:

```bash
npm install
npm run prod        # builds public/
git add -A && git commit -m "Initial plugin" && git push -u origin main
```

Then open **Admin › Plugins**, click **Plugin**, enter the repository URL and click **Save**. For a private repository also enter a **read-only** username and token in that dialog: ProcessMaker clones from its server, which does not have your git login, so this is a different credential from the one you used to push (ProcessMaker then installs the plugin). To update later, push your changes and use the plugin's update action in the same page.

The repository must contain the plugin (a `composer.json` at its root): installing an empty repository fails.

```

## Development
Prefer `composer create-project` above. To rename a local clone:

```
git clone https://github.com/ProcessMaker/package-skeleton.git my-package
cd my-package
php rename-project.php my-package
composer install
npm install
npm run prod
```

The rename wizard also updates Laravel **route names** (for example `package.skeleton.index` → `package.my-package.index`), menu route references, the sample table name, and controller filenames. Every plugin needs a unique route-name prefix so ProcessMaker can rebuild the route cache when more than one package is installed.

Storybook runs on port 7007 (`npm run storybook`, `npm run test-storybook`).

For PM4 Vue Screen Builder screens (YAML + Screen Builder's Vue component Editor, `VueRenderPreview`), place Vue SFCs under `resources/js/projects/{camelSlug}/{screenFolder}/` (shared pieces in `resources/js/projects/{camelSlug}/shared/` or plugin-wide `resources/js/projects/shared/`), register them in `resources/js/designer/public-screen-components.json`, then `npm run prod` and publish assets on ProcessMaker. See the instructions returned by `get-project-context` and [ai-docs/screen-builder.md](ai-docs/screen-builder.md).

## Navigation and testing
* Navigate to administration tab in your ProcessMaker 4
* Select `Skeleton Package` from the administrative sidebar

## Uninstall
* Delete the plugin in **Admin › Plugins**, or run `php artisan package-skeleton:uninstall`
* Use `composer remove processmaker/package-skeleton` to remove the package completely
