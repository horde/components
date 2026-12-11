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
use Horde\Components\Output;
use Throwable;

/**
 * Starts the live backends declared by `ci.phpunit` in .horde.yml.
 *
 * The mapping is `<phpunit suite name>: <backend>` or a list of backends,
 * e.g.
 *
 *     ci:
 *       phpunit:
 *         integration: ldap
 *         integration-cached: [redis, ldap]
 *
 * Each backend is started once however many suites use it. The environment
 * it needs is written to `<workDir>/integration/<backend>.env` files.
 * Data private to a lane (database name, file) goes to
 * `<workDir>/integration/lanes/<lane>/<backend>.env` and the lane scripts can
 * "source" them before running the suite. A backend whose service is unavailable
 * (see {@see IntegrationUnavailableException}) makes its suites skip.
 *
 * @category Horde
 * @package  Components
 * @author   Ralf Lang <ralf.lang@ralf-lang.de>
 * @license  http://www.horde.org/licenses/lgpl21 LGPL 2.1
 */
class IntegrationManager
{
    /**
     * Backend names accepted in .horde.yml.
     */
    public const BACKENDS = ['ldap', 'mysql', 'postgresql', 'sqlite'];

    /**
     * @param Output $output Output handler
     * @param (callable(string): IntegrationBackend)|null $backendFactory
     *        Creates a backend by name. Defaults to the built-in ones
     * @param string $mode CI mode: `github` installs services, `local` expects them
     */
    public function __construct(
        private readonly Output $output,
        private $backendFactory = null,
        private readonly string $mode = 'github',
    ) {}

    /**
     * Started backends by name.
     *
     * @var array<string,IntegrationBackend>
     */
    private array $backends = [];

    /**
     * Lane env files written so far keyed by "<lane>/<backend>".
     *
     * @var array<string,?string>
     */
    private array $laneFiles = [];

    /**
     * Validate and normalise the `ci.phpunit` mapping of a .horde.yml.
     *
     * @param mixed $ci Value of the `ci` key
     * @return array<string,list<string>> Suite name => backend names
     * @throws Exception On malformed suite names or unknown backends
     */
    public static function parseSuites(mixed $ci): array
    {
        $phpunit = is_array($ci) ? ($ci['phpunit'] ?? null) : null;
        if (!is_array($phpunit)) {
            return [];
        }

        $suites = [];
        foreach ($phpunit as $suite => $backends) {
            $suite = (string) $suite;
            if (!preg_match('/^[A-Za-z0-9_.-]+$/', $suite)) {
                throw new Exception("Invalid ci.phpunit suite name: {$suite}");
            }
            $backends = is_array($backends) ? array_values($backends) : [$backends];
            if ($backends === []) {
                throw new Exception("No backend for ci.phpunit.{$suite}");
            }
            foreach ($backends as $backend) {
                if (!is_string($backend) || !in_array($backend, self::BACKENDS, true)) {
                    throw new Exception(sprintf(
                        'Unknown backend for ci.phpunit.%s (supported: %s)',
                        $suite,
                        implode(', ', self::BACKENDS)
                    ));
                }
            }
            $suites[$suite] = array_values(array_unique($backends));
        }
        return $suites;
    }

    /**
     * Start the backends of all suites.
     *
     * A backend that fails to start does not abort the CI setup. The
     * affected suites are reported with the error.
     *
     * @param array<string,list<string>> $suites Suite name => backend names
     * @param string $workDir CI work directory
     * @return array<string,array{backends: list<string>, env_files: list<string>, errors: list<string>, skipped: list<string>}>
     *         Keyed by suite name
     */
    public function start(array $suites, string $workDir): array
    {
        $baseDir = $workDir . '/integration';
        $started = [];
        $result = [];
        foreach ($suites as $suite => $backends) {
            $entry = ['backends' => $backends, 'env_files' => [], 'errors' => [], 'skipped' => []];
            foreach ($backends as $backend) {
                $started[$backend] ??= $this->startBackend($backend, $baseDir);
                if ($started[$backend]['error'] !== null) {
                    $entry['errors'][] = $backend . ': ' . $started[$backend]['error'];
                } elseif ($started[$backend]['skipped'] !== null) {
                    $entry['skipped'][] = $started[$backend]['skipped'];
                } elseif ($started[$backend]['env_file'] !== null) {
                    $entry['env_files'][] = $started[$backend]['env_file'];
                }
            }
            $result[$suite] = $entry;
        }
        return $result;
    }

    /**
     * Add the lane-private environment of each suite's backends.
     *
     * @param array<string,array{backends: list<string>, env_files: list<string>, errors: list<string>, skipped: list<string>}> $suites
     *        Result of {@see self::start()}
     * @param string $laneName Lane name, e.g. "php8.4-dev"
     * @param string $workDir CI work directory
     * @return array<string,array{backends: list<string>, env_files: list<string>, errors: list<string>, skipped: list<string>}>
     */
    public function forLane(array $suites, string $laneName, string $workDir): array
    {
        $baseDir = $workDir . '/integration';
        foreach ($suites as $suite => $entry) {
            if ($entry['errors'] !== [] || $entry['skipped'] !== []) {
                continue;
            }
            foreach ($entry['backends'] as $backend) {
                try {
                    $file = $this->laneFile($backend, $laneName, $baseDir);
                } catch (Throwable $e) {
                    $this->output->error("Integration backend {$backend} failed for {$laneName}: " . $e->getMessage());
                    $suites[$suite]['errors'][] = $backend . ': ' . $e->getMessage();
                    continue;
                }
                if ($file !== null) {
                    $suites[$suite]['env_files'][] = $file;
                }
            }
        }
        return $suites;
    }

    private function laneFile(string $backend, string $laneName, string $baseDir): ?string
    {
        $key = $laneName . '/' . $backend;
        if (array_key_exists($key, $this->laneFiles)) {
            return $this->laneFiles[$key];
        }
        $env = $this->backends[$backend]->forLane($laneName, $baseDir);
        $file = null;
        if ($env !== []) {
            $dir = $baseDir . '/lanes/' . preg_replace('/[^A-Za-z0-9._-]+/', '_', $laneName);
            if (!is_dir($dir) && !mkdir($dir, 0o755, true) && !is_dir($dir)) {
                throw new Exception("Cannot create directory: {$dir}");
            }
            $file = $dir . '/' . $backend . '.env';
            file_put_contents($file, self::renderEnv($env));
        }
        return $this->laneFiles[$key] = $file;
    }

    /**
     * @return array{env_file: ?string, error: ?string, skipped: ?string}
     */
    private function startBackend(string $name, string $baseDir): array
    {
        $this->output->info("Starting integration backend: {$name}");
        try {
            if (!is_dir($baseDir) && !mkdir($baseDir, 0o755, true) && !is_dir($baseDir)) {
                throw new Exception("Cannot create directory: {$baseDir}");
            }
            $backend = $this->createBackend($name);
            $env = $backend->start($baseDir);
            $this->backends[$name] = $backend;
            $file = null;
            if ($env !== []) {
                $file = $baseDir . '/' . $name . '.env';
                file_put_contents($file, self::renderEnv($env));
            }
            return ['env_file' => $file, 'error' => null, 'skipped' => null];
        } catch (IntegrationUnavailableException $e) {
            $this->output->warn("Integration backend {$name} unavailable, suites skipped: " . $e->getMessage());
            return ['env_file' => null, 'error' => null, 'skipped' => "{$name}: " . $e->getMessage()];
        } catch (Throwable $e) {
            $this->output->error("Integration backend {$name} failed: " . $e->getMessage());
            return ['env_file' => null, 'error' => $e->getMessage(), 'skipped' => null];
        }
    }

    private function createBackend(string $name): IntegrationBackend
    {
        if ($this->backendFactory !== null) {
            return ($this->backendFactory)($name);
        }
        return match ($name) {
            'ldap' => new Ldap389dsBackend($this->output),
            'mysql' => new MysqlBackend($this->output, new CommandRunner(), $this->mode),
            'postgresql' => new PostgresqlBackend($this->output, new CommandRunner(), $this->mode),
            'sqlite' => new SqliteBackend(),
            default => throw new Exception("Unknown integration backend: {$name}"),
        };
    }

    /**
     * @param array<string,string> $env
     */
    private static function renderEnv(array $env): string
    {
        $out = '';
        foreach ($env as $key => $value) {
            $out .= 'export ' . $key . '=' . escapeshellarg($value) . "\n";
        }
        return $out;
    }
}
