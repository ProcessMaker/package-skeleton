# Agentic development with ProcessMaker MCP

Use an AI coding agent (Cursor, VS Code, Claude Code, OpenCode, Codex, …) against a ProcessMaker 4 instance. The plugin lives in git; MCP helps you author processes, screens, data connectors, and flow genies on the server.

## Requirements

| Need | Notes |
| --- | --- |
| GitHub account | To store and sync your project |
| Empty repository for the plugin | **repo name must equal the package name** |
| Node.js | ≥ 22 (24 recommended; see `.nvmrc`) |
| PHP | ≥ 8.4 with `curl`, `json`, `mbstring`, `tokenizer`, `xmlwriter`, `simplexml` |
| Composer | 2.x |
| ProcessMaker 4 server | Target instance with plugin install + MCP endpoints |

## Setup (from ProcessMaker Admin)

1. On your machine, create a folder for the project and open it in your editor/agent.
2. Sign in to the ProcessMaker server → **Admin › Plugins** → **+ Plugin**.
3. Set the repository URL.
4. Choose the project type:
   - **PM4 only** — greenfield ProcessMaker 4 plugin
   - **PM3 → PM4 migration** — migrate an existing PM3 process (same MCP + `.env` setup)
5. Click **Copy Prompt**, then paste and run that prompt in the agent.
6. When the prompt finishes, in ProcessMaker set the branch to `main` and click **Save** (installs the plugin from git).
7. Create an API token (**Admin › Users** → your user → **API Tokens**) and set it in the package `.env` as `PM_SYNC_TOKEN` (with `PM_BASE_URL`). Required for `upsert-*`; not used by MCP.
8. Authorize the ProcessMaker MCP servers with **OAuth** in your IDE (see below).
9. Start a **new** agent conversation with MCP enabled and begin developing.

Alternative: scaffold with `composer create-project` as described in [README.md](README.md). The post-install wizard writes the same MCP configs and `.env`.

## MCP servers

The wizard writes four HTTP MCP servers (URL prefix = your ProcessMaker base URL):

| Server | Path | Use for |
| --- | --- | --- |
| `processmaker-processes` | `/mcp/processes` | Processes / BPMN authoring |
| `processmaker-screens` | `/mcp/screens` | Screens authoring |
| `processmaker-data-connectors` | `/mcp/data-connectors` | Data connectors |
| `processmaker-flow-genies` | `/mcp/flow-genies` | Flow Genies |

Config files written by the wizard:

- Claude Code: `.mcp.json`
- Cursor: `.cursor/mcp.json`
- VS Code: `.vscode/mcp.json`
- OpenCode: `opencode.json`
- Codex: run the `codex mcp add` / `codex mcp login` commands printed by the wizard

**Auth:** MCP uses OAuth in the IDE. `PM_SYNC_TOKEN` is only for the deploy CLIs (`upsert-script-php`, `upsert-screen-yaml`, `upsert-process-bpmn`).

## After setup

1. `npm install && npm run prod` — build and **commit `public/`** (ProcessMaker never runs `npm` on install).
2. Push the repo, then install/update the plugin from **Admin › Plugins**.
3. Follow [AGENTS.md](AGENTS.md) for project layout, screens, scripts, and BPMN.
4. Prefer git → instance sync with the `upsert-*` skills unless you explicitly want MCP-only publish.

MCP authoring does not replace versioned YAML/BPMN/PHP under `projects/`. Keep those files as the source of truth in git.
