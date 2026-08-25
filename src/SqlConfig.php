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
 * \file    src/SqlConfig.php
 * \ingroup dolibarr-mcp-sql
 * \brief   Per-host-module parameterization.
 *
 * Both emMCP and Dalfred can be installed on the same Dolibarr at the same
 * time, so nothing here may be shared between them at runtime: each host owns
 * its own tables, its own constants and its own Dolibarr permission. This
 * object carries the three prefixes that keep them apart.
 */
final class SqlConfig
{
    /**
     * @param string $module      module slug, e.g. 'dalfred' — used for the Dolibarr
     *                            right ($user->rights->{module}->sqlquery->read) and
     *                            the audit source column
     * @param string $tablePrefix table prefix WITHOUT MAIN_DB_PREFIX, e.g. 'dalfred_'
     *                            — yields llx_dalfred_sql_permissions / _sql_audit
     * @param string $constPrefix constant prefix, e.g. 'DALFRED' — yields
     *                            DALFRED_SQL_ENABLED, DALFRED_SQL_MAX_ROWS, …
     */
    public function __construct(
        public readonly string $module,
        public readonly string $tablePrefix,
        public readonly string $constPrefix,
    ) {
    }

    /** Name of a module constant, e.g. const('MAX_ROWS') === 'DALFRED_SQL_MAX_ROWS'. */
    public function const(string $suffix): string
    {
        return $this->constPrefix . '_SQL_' . $suffix;
    }

    /** Fully qualified table name, e.g. table('permissions') === 'llx_dalfred_sql_permissions'. */
    public function table(string $name): string
    {
        return MAIN_DB_PREFIX . $this->tablePrefix . 'sql_' . $name;
    }

    /** Prefix used for this module's syslog lines, e.g. '[DALFRED]'. */
    public function logPrefix(): string
    {
        return '[' . $this->constPrefix . ']';
    }
}
