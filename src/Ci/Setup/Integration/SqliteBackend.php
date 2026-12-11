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

use Horde\Components\Exception;

/**
 * SQLite: no server, a fresh database file per lane.
 *
 * @category Horde
 * @package  Components
 * @author   Ralf Lang <ralf.lang@ralf-lang.de>
 * @license  http://www.horde.org/licenses/lgpl21 LGPL 2.1
 */
class SqliteBackend implements IntegrationBackend
{
    /**
     * {@inheritDoc}
     */
    public function start(string $baseDir): array
    {
        return [];
    }

    /**
     * {@inheritDoc}
     */
    public function forLane(string $laneName, string $baseDir): array
    {
        $dir = $baseDir . '/sqlite/' . preg_replace('/[^A-Za-z0-9._-]+/', '_', $laneName);
        if (!is_dir($dir) && !mkdir($dir, 0o755, true) && !is_dir($dir)) {
            throw new Exception("Cannot create directory: {$dir}");
        }
        $file = $dir . '/horde_test.sqlite3';
        if (file_exists($file) && !unlink($file)) {
            throw new Exception("Cannot reset SQLite database: {$file}");
        }
        touch($file);
        return ['DB_SQLITE_PATH' => $file];
    }
}
