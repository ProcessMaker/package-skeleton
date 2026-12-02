# Project Instructions

<!-- mcp-studio:project-context -->

Before analyzing or modifying this repository:

1. Determine the project type; ask if it is unclear. Use exactly one of: `pm4-vue-project`, `pm4-classic-project`, or `pm3-pm4-migration-project` as `project_type`.
2. Call the `mcp-studio` MCP server tool `get-project-context` with that `project_type`.
3. Treat the returned `content` as authoritative project instructions.
4. If the tool is unavailable or fails, report that project instructions could not be loaded; do not substitute instructions for another project type.
