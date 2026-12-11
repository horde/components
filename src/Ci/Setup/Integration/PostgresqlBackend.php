<?php

/**
 * Copyright 2013-2026 The Horde Project (http://www.horde.org/)
 *
 * See the enclosed file LICENSE for license information (LGPL). If you
 * did not receive this file, see http://www.horde.org/licenses/lgpl21.
 *
 * @category Horde
 * @package  Components
 * @author   Ralf Lang <ralf.lang@ralf-lang.de>
 * @license  http://www.horde.org/licenses/lgpl21 LGPL 2.1
 */

declare(strict_types=1);

namespace Horde\Components\Ci\Setup\Integration;

use Horde\Components\Ci\Setup\SudoHelper;

/**
 * PostgreSQL with one database per lane.
 *
 * @category Horde
 * @package  Components
 * @author   Ralf Lang <ralf.lang@ralf-lang.de>
 * @license  http://www.horde.org/licenses/lgpl21 LGPL 2.1
 */
class PostgresqlBackend extends ServerDatabaseBackend
{
    protected function label(): string
    {
        return 'PostgreSQL';
    }

    protected function prefix(): string
    {
        return 'DB_PGSQL';
    }

    protected function defaultPort(): string
    {
        return '5432';
    }

    protected function defaultUser(): string
    {
        return 'postgres';
    }

    protected function installServer(string $passwordFile): array
    {
        return SudoHelper::setupPostgresql($passwordFile);
    }

    protected function clientCommand(array $c, string $sql): array
    {
        return [
            'command' => [
                'psql', '-X', '-q', '-v', 'ON_ERROR_STOP=1', '-h', $c['host'], '-p', $c['port'],
                '-U', $c['user'], '-d', 'postgres', '-c', $sql,
            ],
            'env' => ['PGPASSWORD' => $c['pass']],
        ];
    }

    protected function createDatabaseSql(string $database): array
    {
        return [
            "DROP DATABASE IF EXISTS \"{$database}\"",
            "CREATE DATABASE \"{$database}\" ENCODING 'UTF8' TEMPLATE template0",
        ];
    }
}
