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

/**
 * \file    src/SqlAudit.php
 * \ingroup dolibarr-mcp-sql
 * \brief   Records every SQL attempt, allowed or refused.
 *
 * Shared by every MCP-enabled Dolibarr module. Everything host-specific —
 * table names, constant names, the Dolibarr right — comes from the injected
 * SqlConfig, so emMCP and Dalfred can run side by side on one instance
 * without sharing a row or a setting.
 */
class SqlAudit
{
	const SQL_TEXT_MAX_LENGTH = 2000;

	/** @var DoliDB */
	private $db;

	/** @var Conf */
	private $conf;

	/**
	 * @param DoliDB $db   Database handler
	 * @param Conf   $conf Dolibarr configuration
	 */
	/** @var SqlConfig */
	private $config;

	public function __construct($db, $conf, SqlConfig $config)
	{
		$this->db = $db;
		$this->conf = $conf;
		$this->config = $config;
	}

	/**
	 * Record one attempt, successful or not.
	 *
	 * @param  int         $userId     Caller
	 * @param  string      $sql        Query as submitted
	 * @param  int         $durationMs Wall-clock duration
	 * @param  int         $rowCount   Rows returned
	 * @param  int         $bytes      Response size
	 * @param  bool        $success    Outcome
	 * @param  string|null $errorCode  Stable error code on failure
	 * @param  string      $source     'mcp' or 'dalfred'
	 * @return bool                    False when the record could not be written
	 */
	public function record($userId, $sql, $durationMs, $rowCount, $bytes, $success, $errorCode = null, $source = 'mcp', $operation = 'query')
	{
		$entity = isset($this->conf->entity) ? (int) $this->conf->entity : 1;
		$hash = hash('sha256', $sql);

		$storeText = getDolGlobalInt($this->config->const('AUDIT_HASH_ONLY')) !== 1;
		$text = $storeText ? dol_trunc($sql, self::SQL_TEXT_MAX_LENGTH, 'right', 'UTF-8', 1) : null;

		$insert = "INSERT INTO ".$this->config->table('audit');
		$insert .= " (entity, fk_user, date_creation, sql_hash, sql_text, duration_ms, row_count, bytes, success, error_code, source, operation)";
		$insert .= " VALUES (";
		$insert .= ((int) $entity);
		$insert .= ", ".((int) $userId);
		$insert .= ", '".$this->db->escape($this->db->idate(dol_now()))."'";
		$insert .= ", '".$this->db->escape($hash)."'";
		$insert .= ", ".($text === null ? 'NULL' : "'".$this->db->escape($text)."'");
		$insert .= ", ".((int) $durationMs);
		$insert .= ", ".((int) $rowCount);
		$insert .= ", ".((int) $bytes);
		$insert .= ", ".($success ? 1 : 0);
		$insert .= ", ".($errorCode === null ? 'NULL' : "'".$this->db->escape($errorCode)."'");
		$insert .= ", '".$this->db->escape($source)."'";
		$insert .= ", '".$this->db->escape($operation)."'";
		$insert .= ")";

		$resql = $this->db->query($insert);
		if (!$resql) {
			dol_syslog($this->config->logPrefix().' Could not write the SQL audit record: '.$this->db->lasterror(), LOG_ERR);

			return false;
		}

		return true;
	}
}
