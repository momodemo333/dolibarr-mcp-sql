# dolibarr-mcp-sql

Shared read-only SQL access layer for MCP-enabled Dolibarr modules
([emMCP](https://github.com/momodemo333/emmcp), Dalfred).

It provides the host side of the SQL tools exposed by
[dolibarr-mcp-server](https://github.com/momodemo333/dolibarr-mcp-server):
the permission chain, the database gateway, the audit trail, and the capability
object the MCP runtime asks for.

## Why a library

Both modules can be installed on the same Dolibarr at the same time, and both
must offer the same feature with the same guarantees. Keeping one copy of the
code means a security fix lands in both at once. Everything host-specific —
table names, constant names, the Dolibarr right — is injected through
`SqlConfig`, so the two modules never share a row or a setting.

```php
$config = new DolibarrMcpSql\SqlConfig('dalfred', 'dalfred_', 'DALFRED');
// llx_dalfred_sql_permissions, DALFRED_SQL_ENABLED, dalfred->sqlquery->read
```

## The guarantee

There is **no dedicated SELECT-only MySQL account**. Requiring one meant the
feature stayed switched off in practice, so the guarantee lives in software:

1. `SqlLexer` refuses multi-statement text and executable comments before
   anything is parsed. It is a state machine, so a write keyword inside a string
   literal (`WHERE label = 'update stock'`) is correctly read as data.
2. `SqlReadOnlyValidator` requires a real parse tree whose top-level clauses all
   belong to a whitelist. UNION, CTEs, subqueries, joins and aggregates pass;
   anything else does not.
3. `SqlPolicy` is applied to every table, column and function in the tree —
   credential columns are refused wherever they appear, whatever the alias.
4. `SqlGateway` refuses anything that is not a SELECT or WITH (and the MySQL 8
   `TABLE` / `VALUES` forms the parser does not model) before it reaches
   the driver, then runs it inside `START TRANSACTION READ ONLY`, on a session
   of its own, with a mandatory statement timeout and row/byte caps.

Steps 1–3 live in `dolibarr-mcp-server`, and its
`SqlReadOnlyHardeningTest` is the suite that must stay green: ~80 attack
payloads refused, and a matching set of complex legitimate queries accepted.

The gateway uses Dolibarr's credentials but a **separate mysqli session**, so
the timeout, the SQL mode and the read-only transaction never leak into the
application connection.

## Access chain

`SqlPermissions::denialCode()` returns null only when all of these hold:

| Condition | Constant / right |
|---|---|
| Feature enabled | `<PREFIX>_SQL_ENABLED` |
| Dolibarr right | `<module>->sqlquery->read` (granted to nobody by default) |
| Per-user opt-in | row in `llx_<prefix>sql_permissions` |
| Not multi-company | unless `<PREFIX>_SQL_ALLOW_MULTIENTITY` |

A missing capability is not a blocked call: the MCP runtime excludes the SQL
tools from discovery entirely, so they never appear in `tools/list`.

## License

GPL-3.0-or-later.

## Optional: a dedicated read-only account (defence in depth)

Not required, but recommended on MySQL 8 or wherever the SQL feature is open
to several users. Create an account that can only `SELECT` the tables you want
readable, then name it in `conf/conf.php` (never in a Dolibarr constant):

```sql
CREATE USER 'dolibarr_mcp_ro'@'localhost' IDENTIFIED BY '<long random password>';
GRANT SELECT ON dolibarr.llx_societe TO 'dolibarr_mcp_ro'@'localhost';
GRANT SELECT ON dolibarr.llx_facture TO 'dolibarr_mcp_ro'@'localhost';
-- ... one line per table; never llx_const, llx_user, llx_*oauth*, llx_*log*, llx_*audit*
```

```php
// conf/conf.php
$dolibarr_mcp_sql_user = 'dolibarr_mcp_ro';
$dolibarr_mcp_sql_pass = '<long random password>';
```

The gateway then opens its session with this account instead of Dolibarr's;
every software check above still applies.
