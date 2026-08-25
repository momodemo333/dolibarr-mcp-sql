# Changelog

## [1.0.0] - 2026-08-25

Initial release, extracted from emMCP 1.2.0 so that emMCP and Dalfred share one
implementation.

### Added
- `SqlConfig` — per-host parameterization (module slug, table prefix, constant
  prefix), so both modules can be installed side by side.
- `SqlPermissions` — the four-condition access chain, each refusing on its own.
- `SqlGateway` — validated queries on a separate read-only mysqli session, with
  a mandatory statement timeout, a pinned SQL mode and row/byte caps.
- `SqlAudit` — records every attempt, allowed or refused; never results.
- `SqlCapability` — the object the MCP runtime asks for; its absence keeps the
  SQL tools out of discovery entirely.

### Changed from emMCP 1.2.0
- **The dedicated SELECT-only MySQL account is gone.** It had to be created by
  hand and its grants were verified at every connection, which in practice meant
  the feature was never switched on. Queries now run on Dolibarr's own
  credentials, and the read-only guarantee rests on the lexer, the parser and
  the policy in `dolibarr-mcp-server`, backed by its hardening suite.
