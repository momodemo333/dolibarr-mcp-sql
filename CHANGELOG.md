# Changelog

## [1.1.2] - 2026-12-07

### Security
- The gateway also refuses the MySQL 8 `TABLE` and `VALUES` statement forms
  (and `HANDLER`, `LATERAL`), checked outside literals and comments: second
  line of defence behind the validator of dolibarr-mcp-server 2.9.0.
- Optional dedicated read-only database account, named in `conf/conf.php`
  (`$dolibarr_mcp_sql_user`, `$dolibarr_mcp_sql_pass`). Unset, nothing changes.

## [1.1.0] - 2026-08-26

### Added
- `SqlGateway::listTables()` / `SqlCapability::listTables()` — table names only,
  read from `information_schema.TABLES`. Answering "what is in this database"
  through the columns view meant building ~380 KB and truncating it, so the
  answer silently stopped part-way through the alphabet.
- `SqlGateway::listColumns()` / `SqlCapability::listColumns()` — the real
  columns of one table, which is what makes `SELECT *` decidable rather than
  refused on principle.

### Fixed
- **An exact table name now means that table.** `describeSchema('llx_facture')`
  matched as a prefix and returned llx_facture, llx_facturedet,
  llx_facture_extrafields and a dozen more — enough to break a client's
  response limit. Exact matches win; the prefix behaviour is kept for a name
  that matches no table.
- **`duration_ms` is fractional.** Rounded to an int, every fast query reported
  0 ms, which reads as a timer that was never wired. The audit column stays an
  integer.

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
