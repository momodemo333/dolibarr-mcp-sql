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

use Throwable;

/**
 * \file    src/SqlCapability.php
 * \ingroup dolibarr-mcp-sql
 * \brief   The database capability the host grants to the MCP SQL tools.
 *
 * Shared by every MCP-enabled Dolibarr module. Everything host-specific —
 * table names, constant names, the Dolibarr right — comes from the injected
 * SqlConfig, so emMCP and Dalfred can run side by side on one instance
 * without sharing a row or a setting.
 */
class SqlCapability implements \DolibarrMcp\Sql\SqlCapabilityInterface
{
	/** @var DoliDB */
	private $db;

	/** @var Conf */
	private $conf;

	/** @var User */
	private $user;

	/** @var string */
	private $source;

	/** @var \DolibarrMcp\Sql\SqlPolicy */
	private $policy;

	/** @var SqlGateway */
	private $gateway;

	/** @var SqlAudit */
	private $audit;

	/**
	 * @param DoliDB $db     Database handler
	 * @param Conf   $conf   Dolibarr configuration
	 * @param User   $user   Authorised caller
	 * @param string $source 'mcp' or 'dalfred'
	 */
	/** @var SqlConfig */
	private $config;

	/**
	 * @param \DoliDB  $db     Database handler
	 * @param object   $conf   Dolibarr configuration
	 * @param object   $user   Authorised caller
	 * @param SqlConfig $config Host module parameterization
	 * @param string   $source Call path recorded in the audit trail, e.g. 'mcp'
	 */
	public function __construct($db, $conf, $user, SqlConfig $config, $source = 'mcp')
	{
		$this->db = $db;
		$this->conf = $conf;
		$this->user = $user;
		$this->config = $config;
		$this->source = $source;

		$this->policy = new \DolibarrMcp\Sql\SqlPolicy(MAIN_DB_PREFIX, array(
			'maxRows' => getDolGlobalInt($this->config->const('MAX_ROWS')) ?: 200,
			'timeoutSeconds' => getDolGlobalInt($this->config->const('TIMEOUT')) ?: 5,
			'maxBytes' => getDolGlobalInt($this->config->const('MAX_BYTES')) ?: 262144,
		));

		$this->gateway = new SqlGateway(
			$this->policy->timeoutSeconds(),
			$this->policy->maxRows(),
			$this->policy->maxBytes(),
			$config->logPrefix()
		);

		$this->audit = new SqlAudit($db, $conf, $config);
	}

	/**
	 * @return \DolibarrMcp\Sql\SqlPolicy
	 */
	public function getPolicy(): \DolibarrMcp\Sql\SqlPolicy
	{
		return $this->policy;
	}

	/**
	 * @param  string|null $tableFilter Optional table name or prefix
	 * @return array{tables: array<string, array<int, array{name: string, type: string, nullable: bool, key: string}>>, truncated: bool}
	 */
	public function describeSchema(?string $tableFilter = null): array
	{
		$policy = $this->policy;

		return $this->gateway->describeSchema(
			$tableFilter,
			static function ($table) use ($policy) {
				return $policy->isTableAllowed($table);
			}
		);
	}

	/**
	 * Names of every readable table, without their columns.
	 *
	 * @return array<int, string>
	 */
	public function listTables(): array
	{
		$policy = $this->policy;

		return $this->gateway->listTables(static function ($table) use ($policy) {
			return $policy->isTableAllowed($table);
		});
	}

	/**
	 * Real column names of one table, used to decide SELECT *.
	 *
	 * Returns an empty array for a table that does not exist or that the policy
	 * refuses: the caller only asks in order to find a forbidden column, and a
	 * refused table has already been rejected by then.
	 *
	 * @param  string $table Exact table name
	 * @return array<int, string>
	 */
	public function listColumns(string $table): array
	{
		if (!$this->policy->isTableAllowed($table)) {
			return array();
		}

		try {
			return $this->gateway->listColumns($table);
		} catch (\Throwable $e) {
			// Unknown columns must never read as "no forbidden column", so the
			// failure is surfaced rather than silently allowing the star.
			throw $e;
		}
	}

	/**
	 * Record an attempt refused before any database access.
	 *
	 * Metadata only, and never raises: the caller is already being refused, and
	 * a logging failure must not replace the reason with a different error.
	 *
	 * @param  string $sql       Statement as submitted
	 * @param  string $errorCode Stable reason
	 * @param  string $operation 'query' or 'schema'
	 * @return void
	 */
	public function auditRefusal(string $sql, string $errorCode, string $operation = 'query'): void
	{
		try {
			$this->audit->record(
				(int) $this->user->id,
				$sql,
				0,
				0,
				0,
				false,
				$errorCode,
				$this->source,
				$operation
			);
		} catch (Throwable $e) {
			dol_syslog($this->config->logPrefix().' Could not audit a refused SQL attempt: '.$e->getMessage(), LOG_ERR);
		}
	}

	/**
	 * Record a schema introspection: it reveals which modules an instance runs.
	 *
	 * The caller withholds the schema when this returns false, so the outcome
	 * is reported honestly rather than swallowed.
	 *
	 * @param  string|null $tableFilter Filter as submitted
	 * @param  int         $tableCount  Tables described
	 * @param  int         $durationMs  Duration
	 * @return bool                     True when the entry was written
	 */
	public function auditSchemaAccess(?string $tableFilter, int $tableCount, int $durationMs): bool
	{
		try {
			return (bool) $this->audit->record(
				(int) $this->user->id,
				'[schema] '.($tableFilter !== null && $tableFilter !== '' ? $tableFilter : '*'),
				$durationMs,
				$tableCount,
				0,
				true,
				null,
				$this->source,
				'schema'
			);
		} catch (Throwable $e) {
			dol_syslog($this->config->logPrefix().' Could not audit a schema introspection: '.$e->getMessage(), LOG_ERR);

			return false;
		}
	}

	/**
	 * @param  string $validatedSql Query that passed SqlReadOnlyValidator
	 * @return \DolibarrMcp\Sql\SqlExecutionResult
	 * @throws Exception
	 */
	public function runSelect(string $validatedSql): \DolibarrMcp\Sql\SqlExecutionResult
	{
		$started = microtime(true);

		try {
			$outcome = $this->gateway->runSelect($validatedSql);
		} catch (Throwable $e) {
			dol_syslog($this->config->logPrefix().' SQL query failed for user '.((int) $this->user->id).': '.$e->getMessage(), LOG_ERR);
			$this->audit->record(
				(int) $this->user->id,
				$validatedSql,
				(int) round((microtime(true) - $started) * 1000),
				0,
				0,
				false,
				'SQL_EXECUTION_ERROR',
				$this->source
			);

			throw $e;
		}

		// An untraceable query is worse than a refused one: if the trail cannot
		// be written, the result is not returned.
		// The audit column is an integer; only the answer to the caller keeps
		// the fractional milliseconds.
		$recorded = $this->audit->record(
			(int) $this->user->id,
			$validatedSql,
			(int) round($outcome['duration_ms']),
			$outcome['row_count'],
			$outcome['bytes'],
			true,
			null,
			$this->source
		);
		if (!$recorded) {
			throw new Exception('The audit trail could not be written; the query result is withheld.');
		}

		return new \DolibarrMcp\Sql\SqlExecutionResult(
			$outcome['columns'],
			$outcome['rows'],
			$outcome['row_count'],
			$outcome['truncated'],
			$outcome['duration_ms'],
			$outcome['bytes']
		);
	}
}
