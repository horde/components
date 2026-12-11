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
 * MySQL or MariaDB with one database per lane.
 *
 * @category Horde
 * @package  Components
 * @author   Ralf Lang <ralf.lang@ralf-lang.de>
 * @license  http://www.horde.org/licenses/lgpl21 LGPL 2.1
 */
class MysqlBackend extends ServerDatabaseBackend
{
    protected function label(): string
    {
        return 'MySQL';
    }

    protected function prefix(): string
    {
        return 'DB_MYSQL';
    }

    protected function defaultPort(): string
    {
        return '3306';
    }

    protected function defaultUser(): string
    {
        return 'root';
    }

    protected function installServer(string $passwordFile): array
    {
        return SudoHelper::setupMysql($passwordFile);
    }

    protected function clientCommand(array $c, string $sql): array
    {
        return [
            'command' => [
                'mysql', '--protocol=TCP', '-h', $c['host'], '-P', $c['port'],
                '-u', $c['user'], '-e', $sql,
            ],
            'env' => ['MYSQL_PWD' => $c['pass']],
        ];
    }

    protected function createDatabaseSql(string $database): array
    {
        return [
            "DROP DATABASE IF EXISTS `{$database}`",
            "CREATE DATABASE `{$database}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci",
        ];
    }
}
