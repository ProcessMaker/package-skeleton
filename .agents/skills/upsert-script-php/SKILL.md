---
name: upsert-script-php
description: Create, update, or fetch a ProcessMaker script by title using a PHP file under projects/{slug}/scripts/. Uses the MCP Studio plugin: the `upsert-script` MCP tool when connected, otherwise its deploy API through the CLI. Filename without .php is the script title.
---

# Upsert or fetch script PHP

Git PHP is the source of truth unless the user asked to **pull** from the instance. Lookup is by **title** (basename), never by id.

Auth: Bearer `PM_SYNC_TOKEN`, base `PM_BASE_URL` in package root `.env` (set by create-project wizard). `--host` / `--token` override.

## Push

`POST /api/1.0/deploy-script` — on **update**, required `version_name` → Version History `subject` (package-versions)

Body: `name` (title), `code` (full PHP), optional `description`, `script_category_name`, and `script_executor_id` or `script_executor_title` (a `php` executor; the id wins).

### Executor

Without an executor, a new script goes to the first `php` executor on the instance. A plugin that runs its own classes in a script (`use ProcessMaker\Package\...`) needs the **plugin executor** (the one built with this package), so pass it: `--executor 13` (id) or `--executor "my-executor"` (title), or set `PM_SCRIPT_EXECUTOR` in `.env`. The option also moves an existing script to that executor on update. An update without it keeps the current executor. A missing executor or one that is not `php` returns 422.

Sidecars (same basename as the script): `{name}.description.txt`, `{name}.category.txt` (default category **Uncategorized** when the category file is absent).

**Provided by MCP Studio.** The deploy API and the matching MCP tools come from the MCP Studio plugin, which must be installed and enabled on the instance (a 404 from the CLI usually means it is not). With `processmaker-mcp-studio` connected, prefer the `upsert-script` and `get-script-php` tools: pass the file's full content, no token needed. The CLI below needs `PM_SYNC_TOKEN` and is the fallback for scripts and CI. Creating needs the `create-scripts` permission and updating needs `edit-scripts`.

```bash
XDEBUG_MODE=off php .agents/skills/upsert-script-php/scripts/upsert-script.php projects/{slug}/scripts/{slug}-action.php
```

## Pull

`GET /api/1.0/script-php?name={title}`

```bash
XDEBUG_MODE=off php .agents/skills/upsert-script-php/scripts/get-script.php projects/{slug}/scripts/{slug}-action.php
```

```bash
XDEBUG_MODE=off php .agents/skills/upsert-script-php/scripts/get-script.php --name {slug}-action
```

Do not reimplement HTTP. Do not `git commit` unless asked.

## Local HTTPS and updates

- A local instance with a self-signed certificate fails with `SSL certificate problem`. Pass `--insecure` (or set `PM_INSECURE=1`) for local development only, or set `PM_CA_BUNDLE=/path/to/ca.pem` (or `CURL_CA_BUNDLE`) to keep verification on. Using `http://` for a local host also works.
- Updating an asset that already exists needs `--version-name "short change summary"`. Without it the API returns 422 and the CLI prints a hint.

## Compose

| Next step | Skill |
| --- | --- |
| Screens | [upsert-screen-yaml](../upsert-screen-yaml/SKILL.md) |
| Process BPMN | [upsert-process-bpmn](../upsert-process-bpmn/SKILL.md) |

## Workflow

```
Push:
- [ ] 1. File under projects/{slug}/scripts/*.php
- [ ] 2. basename == ProcessMaker script title
- [ ] 3. Run upsert-script.php
- [ ] 4. Confirm action created or updated and script_id
```
