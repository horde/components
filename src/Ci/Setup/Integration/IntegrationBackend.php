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
 * A live service an integration testsuite runs against.
 *
 * @category Horde
 * @package  Components
 * @author   Ralf Lang <ralf.lang@ralf-lang.de>
 * @license  http://www.horde.org/licenses/lgpl21 LGPL 2.1
 */
interface IntegrationBackend
{
    /**
     * Start an unprivileged instance of the service on a high port.
     *
     * @param string $baseDir Directory the backend may keep its state in
     * @return array<string,string> Environment variables the testsuite needs
     * @throws IntegrationUnavailableException If the service is not available and
     *         the suite should be skipped rather than failed
     * @throws Exception If the service could not be started
     */
    public function start(string $baseDir): array;

    /**
     * Prepare lane-private resources (database, file) once the service runs.
     *
     * @param string $laneName Lane name, e.g. "php8.4-dev"
     * @param string $baseDir Directory the backend may keep its state in
     * @return array<string,string> Additional environment variables for the lane
     * @throws Exception If the lane resources could not be created
     */
    public function forLane(string $laneName, string $baseDir): array;
}
