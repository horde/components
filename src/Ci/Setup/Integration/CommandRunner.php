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

/**
 * Runs an external command without a shell and captures its output.
 *
 * Separate class so backends can be tested without touching the system.
 *
 * @category Horde
 * @package  Components
 * @author   Ralf Lang <ralf.lang@ralf-lang.de>
 * @license  http://www.horde.org/licenses/lgpl21 LGPL 2.1
 */
class CommandRunner
{
    /**
     * @param list<string> $command Program and arguments
     * @param array<string,string> $env Variables added to the inherited environment
     * @return array{exitCode: int, output: string} Combined stdout/stderr
     */
    public function run(array $command, array $env = []): array
    {
        $process = @proc_open(
            $command,
            [1 => ['pipe', 'w'], 2 => ['redirect', 1]],
            $pipes,
            null,
            $env === [] ? null : array_merge(getenv(), $env)
        );
        if (!is_resource($process)) {
            return ['exitCode' => 127, 'output' => 'Could not execute ' . $command[0]];
        }

        $output = (string) stream_get_contents($pipes[1]);
        fclose($pipes[1]);

        return ['exitCode' => proc_close($process), 'output' => $output];
    }
}
