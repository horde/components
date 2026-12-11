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
use Horde\Components\Exception;
use Horde\Components\Output;

/**
 * Rootless 389 Directory Server on loopback and high ports.
 *
 * Port of the 389ds scripts from horde-support. Only the package
 * installation needs root and goes through the sudo helper. The directory
 * server itself lives in a private DS root below the CI work dir.
 * Exports the HORDE_LDAP_TEST_* variables of horde/Ldap.
 *
 * @category Horde
 * @package  Components
 * @author   Ralf Lang <ralf.lang@ralf-lang.de>
 * @license  http://www.horde.org/licenses/lgpl21 LGPL 2.1
 */
class Ldap389dsBackend implements IntegrationBackend
{
    /**
     * Package skeleton published by the sudo helper (install-389ds).
     */
    public const SKELETON = '/var/lib/horde-ci/389ds-skeleton';

    private const INSTANCE = 'horde-test';
    private const SUFFIX = 'dc=example,dc=org';
    private const ADMIN_DN = 'cn=Directory Manager';
    private const ADMIN_PW = 'hordetest-admin';
    private const BULK_ENTRIES = 250;

    private readonly string $skeleton;

    /**
     * @param Output $output Output handler
     * @param CommandRunner $runner Command runner
     * @param (callable(): array{success: bool, output: string, exitCode: int})|null $packageInstaller
     *        Installs 389-ds-base; defaults to the sudo helper
     * @param (callable(): int)|null $portFinder Returns a free high port
     * @param string|null $dataDir Directory with the bundled 389ds files
     * @param string|null $skeleton Package skeleton directory
     */
    public function __construct(
        private readonly Output $output,
        private readonly CommandRunner $runner = new CommandRunner(),
        private $packageInstaller = null,
        private $portFinder = null,
        private readonly ?string $dataDir = null,
        ?string $skeleton = null,
    ) {
        $this->skeleton = $skeleton ?? (getenv('HORDE_CI_389DS_SKELETON') ?: self::SKELETON);
    }

    /**
     * {@inheritDoc}
     */
    public function start(string $baseDir): array
    {
        $dir = $baseDir . '/389ds';
        $root = $dir . '/root';
        $bin = $dir . '/bin';
        $env = ['PATH' => $bin . ':' . (getenv('PATH') ?: '/usr/bin:/bin')];

        $this->ensurePackages();

        if (!is_dir($dir) && !mkdir($dir, 0o755, true) && !is_dir($dir)) {
            throw new Exception("Cannot create directory: {$dir}");
        }
        $script = $this->copyDataFile('ds-root-from-skeleton.py', $dir);
        $seed = $this->copyDataFile('seed.ldif', $dir);

        $this->output->info('Creating rootless 389ds root...');
        $this->exec(['python3', $script, $this->skeleton, $root, $bin], $env, 'DS root creation');

        $port = $this->freePort();
        $securePort = $this->freePort($port);
        $this->output->info("Creating 389ds instance on 127.0.0.1:{$port}...");
        $inf = $dir . '/instance.inf';
        $this->writePrivate($inf, $this->renderInf($port, $securePort));
        try {
            $this->exec([$bin . '/dscreate', 'from-file', $inf], $env, 'dscreate');
        } finally {
            @unlink($inf);
        }
        // dscreate binds all interfaces by default. Restrict to loopback.
        $this->exec(
            [
                $bin . '/dsconf', self::INSTANCE, 'config', 'replace',
                'nsslapd-listenhost=127.0.0.1', 'nsslapd-securelistenhost=127.0.0.1',
            ],
            $env,
            'dsconf listenhost'
        );
        $this->exec([$bin . '/dsctl', self::INSTANCE, 'restart'], $env, 'dsctl restart');

        $uri = "ldap://127.0.0.1:{$port}";
        $this->waitUntilAnswering($uri);

        $this->ldapAdd($uri, $seed, 'seed data');
        $bulk = $dir . '/bulk.ldif';
        file_put_contents($bulk, $this->renderBulk(self::BULK_ENTRIES));
        $this->ldapAdd($uri, $bulk, 'bulk data');
        @unlink($bulk);

        $this->output->ok("389ds ready on {$uri} (suffix " . self::SUFFIX . ')');

        return [
            'HORDE_LDAP_TEST_HOST' => '127.0.0.1',
            'HORDE_LDAP_TEST_PORT' => (string) $port,
            'HORDE_LDAP_TEST_BASE_DN' => self::SUFFIX,
            'HORDE_LDAP_TEST_BIND_DN' => self::ADMIN_DN,
            'HORDE_LDAP_TEST_BIND_PW' => self::ADMIN_PW,
            'HORDE_LDAP_TEST_TLS' => 'none',
        ];
    }

    /**
     * {@inheritDoc}
     */
    public function forLane(string $laneName, string $baseDir): array
    {
        // One server for all lanes. The integration suites clean up after themselves.
        return [];
    }

    /**
     * Install 389-ds-base and the LDAP tools unless already present.
     */
    private function ensurePackages(): void
    {
        $hasSkeleton = is_dir($this->skeleton . '/config') && is_dir($this->skeleton . '/schema');
        $hasClient = $this->runner->run(['which', 'ldapadd'])['exitCode'] === 0;
        if ($hasSkeleton && $hasClient) {
            return;
        }

        $this->output->info('Installing 389-ds-base...');
        $result = $this->packageInstaller !== null
            ? ($this->packageInstaller)()
            : SudoHelper::install389ds();
        if (!$result['success']) {
            throw new Exception(
                'Failed to install 389-ds-base (exit ' . $result['exitCode'] . "):\n" . $result['output']
            );
        }
    }

    /**
     * @param list<string> $command
     * @param array<string,string> $env
     */
    private function exec(array $command, array $env, string $what): string
    {
        $result = $this->runner->run($command, $env);
        if ($result['exitCode'] !== 0) {
            throw new Exception(
                "389ds: {$what} failed (exit {$result['exitCode']}):\n" . $result['output']
            );
        }
        return $result['output'];
    }

    private function ldapAdd(string $uri, string $file, string $what): void
    {
        $this->exec(
            [
                'ldapadd', '-x', '-H', $uri, '-D', self::ADMIN_DN, '-w', self::ADMIN_PW,
                '-f', $file,
            ],
            [],
            "loading {$what}"
        );
    }

    private function waitUntilAnswering(string $uri): void
    {
        for ($i = 0; $i < 30; $i++) {
            $result = $this->runner->run(
                ['ldapsearch', '-x', '-H', $uri, '-s', 'base', '-b', '', '-LLL', 'namingContexts']
            );
            if ($result['exitCode'] === 0) {
                return;
            }
            sleep(1);
        }
        throw new Exception("389ds did not answer on {$uri}");
    }

    private function freePort(int $not = 0): int
    {
        if ($this->portFinder !== null) {
            return ($this->portFinder)();
        }
        for ($i = 0; $i < 20; $i++) {
            $socket = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
            if ($socket === false) {
                break;
            }
            $port = (int) substr((string) strrchr((string) stream_socket_get_name($socket, false), ':'), 1);
            fclose($socket);
            if ($port > 1023 && $port !== $not) {
                return $port;
            }
        }
        throw new Exception('Could not find a free high port for 389ds');
    }

    private function renderInf(int $port, int $securePort): string
    {
        return sprintf(
            "[general]\nfull_machine_name = localhost\nstart = True\nstrict_host_checking = False\n\n"
            . "[slapd]\ninstance_name = %s\nport = %d\nsecure_port = %d\nroot_password = %s\n"
            . "self_sign_cert = True\n\n"
            . "[backend-userroot]\nsuffix = %s\ncreate_suffix_entry = True\nsample_entries = no\n",
            self::INSTANCE,
            $port,
            $securePort,
            self::ADMIN_PW,
            self::SUFFIX
        );
    }

    private function renderBulk(int $count): string
    {
        $ldif = '';
        for ($i = 1; $i <= $count; $i++) {
            $id = sprintf('%04d', $i);
            $ldif .= "dn: uid=bulk{$id},ou=bulk," . self::SUFFIX . "\n"
                . "objectClass: top\nobjectClass: person\nobjectClass: organizationalPerson\n"
                . "objectClass: inetOrgPerson\nuid: bulk{$id}\ncn: Bulk User {$id}\nsn: Bulk{$id}\n\n";
        }
        return $ldif;
    }

    private function writePrivate(string $file, string $content): void
    {
        touch($file);
        chmod($file, 0o600);
        file_put_contents($file, $content);
    }

    /**
     * Copy a bundled file out of data/ (possibly inside a PHAR) so external
     * programs can read it.
     */
    private function copyDataFile(string $name, string $targetDir): string
    {
        $source = ($this->dataDir ?? dirname(__DIR__, 4) . '/data/ci/integration/389ds') . '/' . $name;
        $content = @file_get_contents($source);
        if ($content === false) {
            throw new Exception("Bundled 389ds file not found: {$source}");
        }
        $target = $targetDir . '/' . $name;
        file_put_contents($target, $content);
        return $target;
    }
}
