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

/**
 * Base for MySQL and PostgreSQL backends.
 *
 * In `github` mode the distro server package is installed through the sudo
 * helper and a CI user is created. In `local` mode nothing is installed and
 * the server must be preconfigured with connection settings from the
 * `DB_<TYPE>_HOST/PORT/USER/PASS` variables. The suite is skipped with
 * a message if it is not reachable. Every lane gets its own freshly
 * created database.
 *
 * Uses the command line clients to avoid PDO dependencies.
 *
 * @category Horde
 * @package  Components
 * @author   Ralf Lang <ralf.lang@ralf-lang.de>
 * @license  http://www.horde.org/licenses/lgpl21 LGPL 2.1
 */
abstract class ServerDatabaseBackend implements IntegrationBackend
{
    public const CI_USER = 'horde-ci-user';

    /**
     * @var array{host: string, port: string, user: string, pass: string}|null
     */
    private ?array $connection = null;

    /**
     * @param Output $output Output handler
     * @param CommandRunner $runner Command runner
     * @param string $mode `github` installs the server, `local` expects it
     * @param (callable(string): array{success: bool, output: string, exitCode: int})|null $installer
     *        Installs the server and creates the CI user with the password in the
     *        given file. Defaults to the sudo helper
     */
    public function __construct(
        protected readonly Output $output,
        protected readonly CommandRunner $runner = new CommandRunner(),
        private readonly string $mode = 'github',
        private $installer = null,
    ) {}

    /**
     * Product name for messages, e.g. "MySQL".
     */
    abstract protected function label(): string;

    /**
     * Environment variable prefix, e.g. "DB_MYSQL".
     */
    abstract protected function prefix(): string;

    abstract protected function defaultPort(): string;

    abstract protected function defaultUser(): string;

    /**
     * Install the server and prepare the CI user through the sudo helper.
     *
     * @param string $passwordFile File holding the CI user's password
     * @return array{success: bool, output: string, exitCode: int}
     */
    abstract protected function installServer(string $passwordFile): array;

    /**
     * Command line running $sql with the client program.
     *
     * @param array{host: string, port: string, user: string, pass: string} $c
     * @return array{command: list<string>, env: array<string,string>}
     */
    abstract protected function clientCommand(array $c, string $sql): array;

    /**
     * Statements (run one by one) creating an empty database.
     *
     * @return list<string>
     */
    abstract protected function createDatabaseSql(string $database): array;

    /**
     * {@inheritDoc}
     */
    public function start(string $baseDir): array
    {
        $label = $this->label();
        $p = $this->prefix();

        if ($this->mode === 'github') {
            $this->output->info("Installing {$label} server...");
            // Random per run, handed to the root helper through a private file
            // so it never appears in a command line.
            $password = bin2hex(random_bytes(16));
            $passwordFile = $baseDir . '/' . strtolower($p) . '.pass';
            if (file_put_contents($passwordFile, $password) === false || !chmod($passwordFile, 0o600)) {
                throw new Exception("Cannot write {$passwordFile}");
            }
            try {
                $result = $this->installer !== null
                    ? ($this->installer)($passwordFile)
                    : $this->installServer($passwordFile);
            } finally {
                unlink($passwordFile);
            }
            if (!$result['success']) {
                throw new Exception(
                    "Failed to install {$label} (exit {$result['exitCode']}):\n" . $result['output']
                );
            }
            $connection = [
                'host' => '127.0.0.1',
                'port' => $this->defaultPort(),
                'user' => self::CI_USER,
                'pass' => $password,
            ];
        } else {
            $connection = [
                'host' => getenv($p . '_HOST') ?: '127.0.0.1',
                'port' => getenv($p . '_PORT') ?: $this->defaultPort(),
                'user' => getenv($p . '_USER') ?: $this->defaultUser(),
                'pass' => (string) getenv($p . '_PASS'),
            ];
        }

        $probe = $this->query($connection, 'SELECT 1');
        if ($probe['exitCode'] !== 0) {
            $where = "{$connection['host']}:{$connection['port']}";
            if ($this->mode === 'github') {
                throw new Exception("{$label} not reachable at {$where}:\n" . $probe['output']);
            }
            throw new IntegrationUnavailableException(
                "{$label} is not reachable at {$where}. Start a server and set "
                . "{$p}_HOST/_PORT/_USER/_PASS if it is not the default."
            );
        }

        $this->connection = $connection;
        $this->output->ok("{$label} reachable at {$connection['host']}:{$connection['port']}");

        return [
            $p . '_HOST' => $connection['host'],
            $p . '_PORT' => $connection['port'],
            $p . '_USER' => $connection['user'],
            $p . '_PASS' => $connection['pass'],
        ];
    }

    /**
     * {@inheritDoc}
     */
    public function forLane(string $laneName, string $baseDir): array
    {
        if ($this->connection === null) {
            throw new Exception($this->label() . ' backend not started');
        }
        $database = 'horde_ci_' . strtolower((string) preg_replace('/[^A-Za-z0-9]+/', '_', $laneName));
        foreach ($this->createDatabaseSql($database) as $sql) {
            $result = $this->query($this->connection, $sql);
            if ($result['exitCode'] !== 0) {
                throw new Exception(
                    "{$this->label()}: could not create database {$database}:\n" . $result['output']
                );
            }
        }
        return [$this->prefix() . '_DB' => $database];
    }

    /**
     * @param array{host: string, port: string, user: string, pass: string} $connection
     * @return array{exitCode: int, output: string}
     */
    private function query(array $connection, string $sql): array
    {
        $call = $this->clientCommand($connection, $sql);
        return $this->runner->run($call['command'], $call['env']);
    }
}
