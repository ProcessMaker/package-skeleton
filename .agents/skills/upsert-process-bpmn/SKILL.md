---
name: upsert-process-bpmn
description: Create, update, or fetch a ProcessMaker process by name from portable BPMN under projects/{slug}/bpmn/. Uses the MCP Studio plugin: the `upsert-process` MCP tool when connected, otherwise its deploy API through the CLI.
---

# Upsert or get process BPMN

Process `name` = BPMN filename without extension. Git BPMN keeps `${screen:…}`, `${script:…}`, `${process:…}`.

## Push

`POST /api/1.0/deploy-process` — on **update**, required `version_name` → Version History `subject` (package-versions)

For `projects/{slug}/bpmn/*.xml`, the CLI loads `projects/{slug}/process-description.txt` when present (override with `--description`) and `process-category.txt` / `--category` for `process_category_name` (default **Uncategorized**).

**Provided by MCP Studio.** The deploy API and the matching MCP tools come from the MCP Studio plugin, which must be installed and enabled on the instance (a 404 from the CLI usually means it is not). With `processmaker-mcp-studio` connected, prefer the `upsert-process` and `get-process-bpmn` tools: pass the file's full content, no token needed; `alternative: "B"` and `publish` map to the CLI flags below. The CLI needs `PM_SYNC_TOKEN` and is the fallback for scripts and CI. Creating needs the `create-processes` permission and updating needs `edit-processes`.

```bash
php .agents/skills/upsert-process-bpmn/scripts/sync-process.php upsert projects/{slug}/bpmn/{name}.xml
```

## Alternative B

Add `--alternative B` to write the BPMN to **Alternative B** of an existing process. The live process (Alternative A) is never changed. Without `--publish` it saves the B draft; with `--publish` it publishes a B version and links it to the A/B record (`process_version_b_id`). Requires package-ab-testing and a process that already exists (deploy it as A first). `version_name` is not needed for B.

```bash
php .agents/skills/upsert-process-bpmn/scripts/sync-process.php upsert projects/{slug}/bpmn/{name}.xml --alternative B --publish
```

Publishing B does **not** route cases to it: A/B routing stays as configured. Check the routing expression before switching (see the `pm4-process-refactor` skill, "Run a case on B").

## Pull

```bash
php .agents/skills/upsert-process-bpmn/scripts/sync-process.php get {name} --output projects/{slug}/bpmn/{name}.xml
```

## Local HTTPS and updates

- A local instance with a self-signed certificate fails with `SSL certificate problem`. Pass `--insecure` (or set `PM_INSECURE=1`) for local development only, or set `PM_CA_BUNDLE=/path/to/ca.pem` (or `CURL_CA_BUNDLE`) to keep verification on. Using `http://` for a local host also works.
- Updating an asset that already exists needs `--version-name "short change summary"`. Without it the API returns 422 and the CLI prints a hint.

Order: upsert-script-php → upsert-screen-yaml → this skill.
