<?php
declare(strict_types=1);
namespace DolibarrMcpSql;

/* Copyright (C) 2026 E-dem
 *
 * This program is free software; you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation; either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program. If not, see <https://www.gnu.org/licenses/>.
 */

use Exception;
use Throwable;
use mysqli;
use mysqli_result;

/**
 * \file    src/SqlGateway.php
 * \ingroup dolibarr-mcp-sql
 * \brief   Runs a validated read-only query on its own MySQL session.
 *
 * The connection uses Dolibarr's own database credentials, but opens a SEPARATE
 * mysqli session rather than reusing $db. That separation is not cosmetic: this
 * session sets a statement timeout, forces an SQL mode and opens a READ ONLY
 * transaction. Doing any of that on the application connection would leak into
 * Dolibarr's own work and could disturb a business transaction in flight.
 *
 * There is no dedicated SELECT-only account any more. Requiring one meant the
 * feature stayed switched off in practice, so the guarantee has moved into
 * software: SqlLexer and SqlReadOnlyValidator in the dolibarr-mcp-server
 * package decide what may run, and this class refuses anything that is not a
 * SELECT or WITH before it reaches the driver. See SqlReadOnlyHardeningTest in
 * that package for the payloads that must stay refused.
 *
 * Remaining defences here:
 *  - START TRANSACTION READ ONLY, so the engine itself refuses any DML;
 *  - one statement per mysqli_query call, so nothing can be smuggled after a ";";
 *  - a mandatory statement timeout, so a query cannot burn CPU indefinitely;
 *  - unbuffered reads with row and byte caps, so a huge result cannot exhaust memory.
 */
class SqlGateway
{
	/** @var mysqli|null */
	private $link = null;

	/** @var string */
	private $database = '';

	/** @var int */
	private $timeoutSeconds;

	/** @var int */
	private $maxRows;

	/** @var int */
	private $maxBytes;

	/**
	 * @param int $timeoutSeconds Statement timeout
	 * @param int $maxRows        Hard row cap applied while fetching
	 * @param int $maxBytes       Hard response size cap
	 */
	/** @var string */
	private $logPrefix;

	public function __construct($timeoutSeconds = 5, $maxRows = 200, $maxBytes = 262144, $logPrefix = '[MCPSQL]')
	{
		$this->timeoutSeconds = max(1, (int) $timeoutSeconds);
		$this->maxRows = max(1, (int) $maxRows);
		$this->maxBytes = max(1024, (int) $maxBytes);
		$this->logPrefix = (string) $logPrefix;
	}

	/**
	 * Run an already-validated read-only query.
	 *
	 * @param  string $validatedSql Query that passed SqlReadOnlyValidator
	 * @return array{columns: string[], rows: array<int, array<string, mixed>>, row_count: int, truncated: bool, duration_ms: int, bytes: int}
	 * @throws Exception on connection or execution failure
	 */
	public function runSelect($validatedSql)
	{
		$this->assertLooksLikeARead($validatedSql);

		$link = $this->connect();
		$started = microtime(true);
		$result = null;

		try {
			// Engine-level read-only guarantee: any write attempt that slipped
			// past the validator fails here.
			if (!$link->query('START TRANSACTION READ ONLY')) {
				throw new Exception('Could not open a read-only transaction.');
			}

			// Unbuffered: MYSQLI_USE_RESULT streams rows instead of pulling the
			// whole result set into PHP memory first. With the buffered default
			// a query matching a million rows is fully materialised before the
			// row cap is ever consulted, so the cap protects the response while
			// the process has already paid for everything.
			$result = $link->real_query($validatedSql)
				? $link->use_result()
				: false;
			if ($result === false) {
				$result = null;
				throw new Exception('Query execution failed: '.$link->error);
			}

			$columns = array();
			$rows = array();
			$bytes = 0;
			$truncated = false;

			foreach ($result->fetch_fields() as $field) {
				$columns[] = $field->name;
			}

			while ($row = $result->fetch_assoc()) {
				if (count($rows) >= $this->maxRows) {
					$truncated = true;
					break;
				}
				$encoded = json_encode($row, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
				$bytes += is_string($encoded) ? strlen($encoded) : 0;
				if ($bytes > $this->maxBytes) {
					$truncated = true;
					break;
				}
				$rows[] = $row;
			}

			return array(
				'columns' => $columns,
				'rows' => $rows,
				'row_count' => count($rows),
				'truncated' => $truncated,
				// Kept fractional: rounded to an int, every fast query reported 0 ms,
				// which reads as a timer that was never wired.
				'duration_ms' => round((microtime(true) - $started) * 1000, 2),
				'bytes' => $bytes,
			);
		} finally {
			// Order matters and the cleanup must survive an exception thrown
			// mid-read. An unbuffered result holds the connection until it is
			// drained: issuing ROLLBACK first fails with "commands out of
			// sync" and would leave the transaction open.
			if ($result instanceof mysqli_result) {
				try {
					$result->free();
				} catch (Throwable $ignored) {
					// nothing useful to do; the close below releases it anyway
				}
			}
			try {
				@$link->query('ROLLBACK');
			} catch (Throwable $ignored) {
				// same
			}
			$this->disconnect();
		}
	}

	/**
	 * List readable tables and their columns.
	 *
	 * This is the only place information_schema is queried, and it is done with
	 * bound parameters rather than by interpolating caller input. Denylisted
	 * tables are filtered out by the caller through the shared policy.
	 *
	 * @param  string|null  $tableFilter    Optional table name or prefix
	 * @param  callable     $isTableAllowed Predicate applied to each table name
	 * @param  int          $maxTables      Cap on the number of described tables
	 * @return array{tables: array<string, array<int, array{name: string, type: string, nullable: bool, key: string}>>, truncated: bool}
	 * @throws Exception
	 */
	public function describeSchema($tableFilter, $isTableAllowed, $maxTables = 200)
	{
		$link = $this->connect();

		try {
			$sql = 'SELECT TABLE_NAME, COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE, COLUMN_KEY'
				.' FROM information_schema.COLUMNS'
				.' WHERE TABLE_SCHEMA = ?';
			$params = array($this->database);
			$types = 's';

			if (is_string($tableFilter) && $tableFilter !== '') {
				// An exact table name means that table, not everything starting
				// with it. Asking for "llx_facture" used to return llx_facture,
				// llx_facturedet, llx_facture_extrafields and a dozen more —
				// tens of thousands of characters for a one-table question, and
				// large enough to break a client's response limit.
				//
				// The prefix behaviour is kept for a name that matches nothing
				// exactly, which is what makes "llx_fact" still useful.
				if ($this->tableExistsExactly($link, $tableFilter)) {
					$sql .= ' AND TABLE_NAME = ?';
					$params[] = $tableFilter;
				} else {
					$sql .= ' AND TABLE_NAME LIKE ?';
					$params[] = $tableFilter.'%';
				}
				$types .= 's';
			}
			$sql .= ' ORDER BY TABLE_NAME ASC, ORDINAL_POSITION ASC';

			$stmt = $link->prepare($sql);
			if ($stmt === false) {
				throw new Exception('Could not prepare the schema query.');
			}
			$stmt->bind_param($types, ...$params);
			if (!$stmt->execute()) {
				throw new Exception('Could not read the schema.');
			}

			$result = $stmt->get_result();
			$tables = array();
			$truncated = false;

			while ($row = $result->fetch_assoc()) {
				$table = (string) $row['TABLE_NAME'];
				if (!call_user_func($isTableAllowed, $table)) {
					continue;
				}
				if (!isset($tables[$table]) && count($tables) >= $maxTables) {
					$truncated = true;
					continue;
				}
				$tables[$table][] = array(
					'name' => (string) $row['COLUMN_NAME'],
					'type' => (string) $row['COLUMN_TYPE'],
					'nullable' => ($row['IS_NULLABLE'] === 'YES'),
					'key' => (string) $row['COLUMN_KEY'],
				);
			}
			$stmt->close();

			return array('tables' => $tables, 'truncated' => $truncated);
		} finally {
			$this->disconnect();
		}
	}

	/**
	 * Names of every readable table, without their columns.
	 *
	 * Reads information_schema.TABLES rather than COLUMNS. Answering "what is in
	 * this database" through the columns view meant building ~380 KB and then
	 * cutting it at 200 tables in alphabetical order, so a caller asking the
	 * broad question got a silently incomplete answer that stopped in the "e"s.
	 * Names alone are a few kilobytes for a whole instance, so nothing needs
	 * truncating.
	 *
	 * @param  callable $isTableAllowed Predicate applied to each table name
	 * @return array<int, string>
	 * @throws Exception
	 */
	public function listTables($isTableAllowed)
	{
		$link = $this->connect();

		try {
			$stmt = $link->prepare(
				'SELECT TABLE_NAME FROM information_schema.TABLES'
				.' WHERE TABLE_SCHEMA = ? ORDER BY TABLE_NAME ASC'
			);
			if ($stmt === false) {
				throw new Exception('Could not prepare the table list query.');
			}
			$database = $this->database;
			$stmt->bind_param('s', $database);
			if (!$stmt->execute()) {
				throw new Exception('Could not list the tables.');
			}

			$result = $stmt->get_result();
			$tables = array();
			while ($row = $result->fetch_assoc()) {
				$name = (string) $row['TABLE_NAME'];
				if (call_user_func($isTableAllowed, $name)) {
					$tables[] = $name;
				}
			}
			$stmt->close();

			return $tables;
		} finally {
			$this->disconnect();
		}
	}

	/**
	 * Does a table with exactly this name exist?
	 *
	 * @param  mysqli $link  Open connection
	 * @param  string $table Candidate name
	 * @return bool
	 */
	private function tableExistsExactly($link, $table)
	{
		$stmt = $link->prepare(
			'SELECT 1 FROM information_schema.TABLES'
			.' WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? LIMIT 1'
		);
		if ($stmt === false) {
			return false;
		}
		$database = $this->database;
		$name = (string) $table;
		$stmt->bind_param('ss', $database, $name);
		if (!$stmt->execute()) {
			$stmt->close();

			return false;
		}
		$exists = $stmt->get_result()->fetch_row() !== null;
		$stmt->close();

		return $exists;
	}

	/**
	 * Column names of a single table, for SELECT * validation.
	 *
	 * Deliberately narrow and cheap: one prepared statement, bound parameters,
	 * names only. describeSchema() would work but returns types, nullability
	 * and keys for a whole prefix — far more than this question needs.
	 *
	 * @param  string $table Exact table name
	 * @return array<int, string>
	 * @throws Exception
	 */
	public function listColumns($table)
	{
		$link = $this->connect();

		try {
			$stmt = $link->prepare(
				'SELECT COLUMN_NAME FROM information_schema.COLUMNS'
				.' WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ?'
			);
			if ($stmt === false) {
				throw new Exception('Could not prepare the column query.');
			}
			$database = $this->database;
			$name = (string) $table;
			$stmt->bind_param('ss', $database, $name);
			if (!$stmt->execute()) {
				throw new Exception('Could not read the table columns.');
			}

			$result = $stmt->get_result();
			$columns = array();
			while ($row = $result->fetch_assoc()) {
				$columns[] = (string) $row['COLUMN_NAME'];
			}
			$stmt->close();

			return $columns;
		} finally {
			$this->disconnect();
		}
	}

	/**
	 * Last-resort guard before anything reaches the server.
	 *
	 * READ ONLY transactions stop DML but NOT DDL: CREATE, DROP and ALTER cause
	 * an implicit commit and run regardless — verified against MariaDB, where a
	 * CREATE TABLE issued inside a read-only transaction succeeds. The engine
	 * therefore does not, on its own, make this connection read-only.
	 *
	 * Requiring a SELECT-only MySQL account was the previous answer to that, and
	 * it is gone: asking a Dolistore customer to create one meant the feature
	 * simply stayed off. So this check is no longer a belt-and-braces extra —
	 * together with SqlReadOnlyValidator in the MCP package it IS the guarantee.
	 *
	 * The validator does the real work, with a lexer and a parse tree. This one
	 * ensures nothing but a read ever reaches the driver, including on a future
	 * call path that forgets to validate first.
	 *
	 * @param  string $sql Query about to run
	 * @return void
	 * @throws Exception
	 */
	private function assertLooksLikeARead($sql)
	{
		if (preg_match('/^\s*\(*\s*(SELECT|WITH)\b/i', (string) $sql) !== 1) {
			throw new Exception('Only SELECT and WITH statements can be executed by this gateway.');
		}
		// Second line of defence for the MySQL 8 row constructors the
		// validator's parser does not model (TABLE t, VALUES ROW()): they read
		// a table the policy never saw. Checked with literals and comments
		// blanked, so a value such as 'Table ronde' stays allowed.
		if (preg_match('/(?<![\w$`.])(TABLE|VALUES|HANDLER|LATERAL)(?![\w$`])/i', self::blankLiteralsAndComments((string) $sql)) === 1) {
			throw new Exception('This statement form is not allowed by this gateway.');
		}
	}

	/**
	 * Blank string literals, quoted identifiers and comments (same length).
	 *
	 * @param string $sql Statement
	 * @return string
	 */
	public static function blankLiteralsAndComments($sql)
	{
		$pattern = '/\'(?:[^\'\\\\]|\\\\.|\'\')*\'|"(?:[^"\\\\]|\\\\.|"")*"|`(?:[^`]|``)*`|\/\*.*?\*\/|(?:--|#)[^\n]*/s';

		return (string) preg_replace_callback($pattern, function ($m) {
			return str_repeat(' ', strlen($m[0]));
		}, $sql);
	}

	/**
	 * Open the reporting session.
	 *
	 * Dolibarr's own credentials, but a session of its own — see the class
	 * docblock for why reusing $db is not an option.
	 *
	 * @return mysqli
	 * @throws Exception
	 */
	private function connect()
	{
		global $dolibarr_main_db_host, $dolibarr_main_db_port, $dolibarr_main_db_name;
		global $dolibarr_main_db_user, $dolibarr_main_db_pass, $dolibarr_main_db_type;
		// Optional dedicated account (defence in depth), set in conf/conf.php:
		// $dolibarr_mcp_sql_user / $dolibarr_mcp_sql_pass. Kept in conf.php on
		// purpose, never in llx_const, which a SQL caller could try to read.
		global $dolibarr_mcp_sql_user, $dolibarr_mcp_sql_pass;

		if (!empty($dolibarr_main_db_type) && strpos($dolibarr_main_db_type, 'mysql') === false) {
			throw new Exception('Read-only SQL access requires MySQL or MariaDB.');
		}
		if (!class_exists('mysqli')) {
			throw new Exception('The mysqli extension is required for read-only SQL access.');
		}

		$port = !empty($dolibarr_main_db_port) ? (int) $dolibarr_main_db_port : 3306;
		$this->database = (string) $dolibarr_main_db_name;

		$dedicated = !empty($dolibarr_mcp_sql_user);
		$link = @new mysqli(
			$dolibarr_main_db_host,
			$dedicated ? (string) $dolibarr_mcp_sql_user : (string) $dolibarr_main_db_user,
			$dedicated ? (string) $dolibarr_mcp_sql_pass : (string) $dolibarr_main_db_pass,
			$this->database,
			$port
		);
		if ($link->connect_errno) {
			// The message can carry the host and user: log it, do not surface it.
			dol_syslog($this->logPrefix.' SQL gateway connection failed: '.$link->connect_error, LOG_ERR);
			throw new Exception('Could not open the reporting database connection.');
		}
		$link->set_charset('utf8mb4');
		$this->link = $link;

		// Both throw rather than degrade: a session without a timeout, or one
		// whose SQL mode invalidates the validator's reading of the statement,
		// must not run a query at all.
		try {
			$this->applySafeSqlMode($link);
			$this->applyStatementTimeout($link);
		} catch (Throwable $e) {
			$this->disconnect();
			throw $e;
		}

		return $link;
	}

	/**
	 * Install the statement timeout, or refuse to run at all.
	 *
	 * MariaDB and MySQL spell it differently and in different units. Failure
	 * used to be swallowed on the grounds that the row and byte caps still
	 * bounded the damage — which was simply wrong: those caps bound the
	 * *output*, and they are applied while fetching, i.e. after the server has
	 * done the work. A cartesian join or a sort over a large table can burn
	 * minutes of CPU before returning its first row. The timeout is the only
	 * bound on execution time, so a connection without one is refused.
	 *
	 * @param  mysqli $link Connection
	 * @return void
	 * @throws Exception
	 */
	private function applyStatementTimeout($link)
	{
		$isMariaDb = stripos((string) $link->server_info, 'mariadb') !== false;

		if ($isMariaDb) {
			$ok = $link->query('SET SESSION max_statement_time = '.((int) $this->timeoutSeconds));
		} else {
			$ok = $link->query('SET SESSION MAX_EXECUTION_TIME = '.((int) $this->timeoutSeconds * 1000));
		}

		if (!$ok) {
			dol_syslog($this->logPrefix.' Could not set the SQL statement timeout: '.$link->error, LOG_ERR);
			throw new Exception('Could not apply the query timeout; refusing to run without it.');
		}
	}

	/**
	 * Pin a SQL mode the lexer's assumptions actually hold under.
	 *
	 * The validator reads a statement the way a default MySQL session would.
	 * A session inheriting ANSI_QUOTES reads "api_key" as an identifier where
	 * the lexer saw a string literal, so a masked-out literal becomes a live
	 * column reference. NO_BACKSLASH_ESCAPES moves the string boundaries the
	 * lexer computed. Either one makes validation describe a different
	 * statement from the one that runs, so the mode is set explicitly and a
	 * failure to set it aborts.
	 *
	 * @param  mysqli $link Connection
	 * @return void
	 * @throws Exception
	 */
	private function applySafeSqlMode($link)
	{
		if (!$link->query("SET SESSION sql_mode = 'STRICT_ALL_TABLES'")) {
			dol_syslog($this->logPrefix.' Could not normalise sql_mode: '.$link->error, LOG_ERR);
			throw new Exception('Could not normalise the SQL mode; refusing to run.');
		}

		// Trust but verify: a proxy or a server-side hook could have altered it.
		$resql = $link->query('SELECT @@session.sql_mode AS mode');
		$row = $resql ? $resql->fetch_assoc() : null;
		if ($resql) {
			$resql->free();
		}
		$mode = strtoupper((string) ($row['mode'] ?? ''));

		if (strpos($mode, 'ANSI_QUOTES') !== false || strpos($mode, 'NO_BACKSLASH_ESCAPES') !== false) {
			dol_syslog($this->logPrefix.' Unsafe sql_mode still active: '.$mode, LOG_ERR);
			throw new Exception('The database session uses a SQL mode incompatible with query validation.');
		}
	}

	/**
	 * Effective session SQL mode, for the integration checks.
	 *
	 * @return string
	 * @throws Exception
	 */
	public function probeSessionSqlMode()
	{
		$link = $this->connect();
		try {
			$resql = $link->query('SELECT @@session.sql_mode AS mode');
			$row = $resql ? $resql->fetch_assoc() : null;
			if ($resql) {
				$resql->free();
			}

			return strtoupper((string) ($row['mode'] ?? ''));
		} finally {
			$this->disconnect();
		}
	}

	/**
	 * Effective statement timeout in seconds, for the integration checks.
	 *
	 * @return float
	 * @throws Exception
	 */
	public function probeStatementTimeout()
	{
		$link = $this->connect();
		try {
			$isMariaDb = stripos((string) $link->server_info, 'mariadb') !== false;
			$sql = $isMariaDb
				? 'SELECT @@session.max_statement_time AS t'
				: 'SELECT @@session.max_execution_time / 1000 AS t';
			$resql = $link->query($sql);
			$row = $resql ? $resql->fetch_assoc() : null;
			if ($resql) {
				$resql->free();
			}

			return (float) ($row['t'] ?? 0);
		} finally {
			$this->disconnect();
		}
	}

	/**
	 * @return void
	 */
	private function disconnect()
	{
		if ($this->link instanceof mysqli) {
			@$this->link->close();
			$this->link = null;
		}
	}
}
