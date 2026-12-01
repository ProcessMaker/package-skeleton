---
name: upsert-screen-yaml
description: Create, update, or fetch a ProcessMaker screen by title from YAML under projects/{slug}/screens/. Uses the MCP Studio plugin: the `upsert-screen` MCP tool when connected, otherwise its deploy API through the CLI.
---

# Upsert or fetch screen YAML

Title = YAML basename. Auth via package root `.env` (`PM_BASE_URL`, `PM_SYNC_TOKEN`).

**Precondition:** every `@/projects/...` key in the YAML `components` exists in this package under `resources/js/projects/{camelSlug}/`, is listed in `resources/js/designer/public-screen-components.json`, and the package was built (`npm run prod`) and published (`vendor:publish --tag={package-name} --force`). See root `AGENTS.md` §4.1–4.2. Never create these components in `package-plg`.

## Push

`POST /api/1.0/deploy-screen` — body: `name`, `yml_content`, and on **update** required `version_name` (maps to `package-versions` **Version History** `subject`, same as the UI “Version Name” on publish)

Top-level metadata (deployed on create/update): `description` (string, required for Designer), `category` or `screen_category_name` (defaults to **Uncategorized** on the host when omitted).

The YAML must include `preview_presets`. Each item is `title` and `data`, and `data` is a quoted JSON string so `{}` stays a string:

```yaml
preview_presets:
  - title: Empty / start
    data: '{}'
  - title: Happy path
    data: '{"field":"value"}'
```

Deploy writes that list onto the screen and its published version. `get-screen.php` returns it. Without this key the screen is saved with no Preview presets.

**Provided by MCP Studio.** The deploy API and the matching MCP tools come from the MCP Studio plugin, which must be installed and enabled on the instance (a 404 from the CLI usually means it is not). With `processmaker-mcp-studio` connected, prefer the `upsert-screen` and `get-screen-yaml` tools: pass the file's full content, no token needed. The CLI below needs `PM_SYNC_TOKEN` and is the fallback for scripts and CI. Creating needs the `create-screens` permission and updating needs `edit-screens`.

```bash
php .agents/skills/upsert-screen-yaml/scripts/upsert-screen.php projects/{slug}/screens/{title}.yaml
```

## Pull

`GET /api/1.0/screen-yaml?name={title}`

```bash
php .agents/skills/upsert-screen-yaml/scripts/get-screen.php projects/{slug}/screens/{title}.yaml
```

Every item in the pulled YAML carries `inspector: []` (the export drops the inspector metadata and adds the empty list back), so a pulled screen can be pushed again without editing.

## Titles with `/`

The YAML basename is the screen title, and a file name cannot contain `/`. For a converter title such as `PD.01 / DT.13 / Totals v1.0`, use `PD.01 - DT.13 - Totals v1.0` as the file name and push it. That creates a screen with the new title; the original keeps its old title, so point the task's `${screen:...}` ref to the new one. Do not use look-alike Unicode slashes.

## Local HTTPS and updates

- A local instance with a self-signed certificate fails with `SSL certificate problem`. Pass `--insecure` (or set `PM_INSECURE=1`) for local development only, or set `PM_CA_BUNDLE=/path/to/ca.pem` (or `CURL_CA_BUNDLE`) to keep verification on. Using `http://` for a local host also works.
- Updating an asset that already exists needs `--version-name "short change summary"`. Without it the API returns 422 and the CLI prints a hint.

Publish **after** scripts, **before** process BPMN.
