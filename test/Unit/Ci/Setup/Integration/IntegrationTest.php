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

namespace Horde\Components\Test\Unit\Ci\Setup\Integration;

use Horde\Components\Ci\Setup\Integration\CommandRunner;
use Horde\Components\Ci\Setup\Integration\IntegrationBackend;
use Horde\Components\Ci\Setup\Integration\IntegrationManager;
use Horde\Components\Ci\Setup\Integration\IntegrationUnavailableException;
use Horde\Components\Ci\Setup\Integration\Ldap389dsBackend;
use Horde\Components\Ci\Setup\Integration\MysqlBackend;
use Horde\Components\Ci\Setup\Integration\PostgresqlBackend;
use Horde\Components\Ci\Setup\Integration\SqliteBackend;
use Horde\Components\Ci\Setup\LaneScriptGenerator;
use Horde\Components\Exception;
use Horde\Components\Output;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(IntegrationManager::class)]
#[CoversClass(Ldap389dsBackend::class)]
#[CoversClass(MysqlBackend::class)]
#[CoversClass(PostgresqlBackend::class)]
#[CoversClass(SqliteBackend::class)]
#[CoversClass(LaneScriptGenerator::class)]
class IntegrationTest extends TestCase
{
    private string $tmp;

    protected function setUp(): void
    {
        $this->tmp = sys_get_temp_dir() . '/horde-integration-test-' . uniqid();
        mkdir($this->tmp, 0o755, true);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->tmp));
    }

    public function testParseSuites(): void
    {
        $this->assertSame([], IntegrationManager::parseSuites(null));
        $this->assertSame([], IntegrationManager::parseSuites(['other' => 1]));
        $this->assertSame(
            ['integration' => ['ldap'], 'cached' => ['ldap']],
            IntegrationManager::parseSuites(
                ['phpunit' => ['integration' => 'ldap', 'cached' => ['ldap', 'ldap']]]
            )
        );
    }

    public function testParseSuitesRejectsUnknownBackend(): void
    {
        $this->expectException(Exception::class);
        IntegrationManager::parseSuites(['phpunit' => ['integration' => 'oracle']]);
    }

    public function testParseSuitesRejectsBadSuiteName(): void
    {
        $this->expectException(Exception::class);
        IntegrationManager::parseSuites(['phpunit' => ['a b; rm' => 'ldap']]);
    }

    public function testManagerStartsSharedBackendOnceAndWritesEnvFile(): void
    {
        $backend = $this->createMock(IntegrationBackend::class);
        $backend->expects($this->once())->method('start')
            ->willReturn(['FOO' => "it's"]);
        $manager = new IntegrationManager(
            $this->createMock(Output::class),
            fn(string $name): IntegrationBackend => $backend
        );

        $result = $manager->start(['integration' => ['ldap'], 'live' => ['ldap']], $this->tmp);

        $file = $this->tmp . '/integration/ldap.env';
        $this->assertSame([$file], $result['integration']['env_files']);
        $this->assertSame([$file], $result['live']['env_files']);
        $this->assertSame("export FOO='it'\\''s'\n", file_get_contents($file));
    }

    public function testManagerReportsBackendFailureWithoutThrowing(): void
    {
        $backend = $this->createMock(IntegrationBackend::class);
        $backend->method('start')->willThrowException(new Exception('no server'));
        $manager = new IntegrationManager(
            $this->createMock(Output::class),
            fn(string $name): IntegrationBackend => $backend
        );

        $result = $manager->start(['integration' => ['ldap']], $this->tmp);

        $this->assertSame([], $result['integration']['env_files']);
        $this->assertSame(['ldap: no server'], $result['integration']['errors']);
    }

    public function testLdapBackendBuildsRootInstanceAndEnvironment(): void
    {
        $skeleton = $this->tmp . '/skeleton';
        mkdir($skeleton . '/config', 0o755, true);
        mkdir($skeleton . '/schema', 0o755, true);

        $commands = [];
        $runner = $this->createMock(CommandRunner::class);
        $runner->method('run')->willReturnCallback(
            function (array $command) use (&$commands): array {
                $commands[] = $command;
                return ['exitCode' => 0, 'output' => ''];
            }
        );
        $ports = [40389, 40636];
        $backend = new Ldap389dsBackend(
            $this->createMock(Output::class),
            $runner,
            fn(): array => $this->fail('packages are present'),
            function () use (&$ports): int {
                return array_shift($ports);
            },
            dirname(__DIR__, 5) . '/data/ci/integration/389ds',
            $skeleton
        );

        $env = $backend->start($this->tmp);

        $this->assertSame('40389', $env['HORDE_LDAP_TEST_PORT']);
        $this->assertSame('127.0.0.1', $env['HORDE_LDAP_TEST_HOST']);
        $names = array_map(fn(array $c): string => basename($c[0]) . ' ' . ($c[1] ?? ''), $commands);
        $this->assertContains('python3 ' . $this->tmp . '/389ds/ds-root-from-skeleton.py', $names);
        $this->assertContains('dscreate from-file', $names);
        $this->assertContains('dsctl horde-test', $names);
        $this->assertFileDoesNotExist($this->tmp . '/389ds/instance.inf');
    }

    public function testLdapBackendInstallsPackagesWhenSkeletonMissing(): void
    {
        $runner = $this->createMock(CommandRunner::class);
        $runner->method('run')->willReturn(['exitCode' => 1, 'output' => '']);
        $backend = new Ldap389dsBackend(
            $this->createMock(Output::class),
            $runner,
            fn(): array => ['success' => false, 'output' => 'apt broke', 'exitCode' => 100],
            null,
            null,
            $this->tmp . '/missing'
        );

        $this->expectException(Exception::class);
        $this->expectExceptionMessage('apt broke');
        $backend->start($this->tmp);
    }

    public function testLaneScriptRunsIntegrationSuiteAfterDefaultOne(): void
    {
        $generator = new LaneScriptGenerator($this->createMock(Output::class));
        $script = $this->tmp . '/run-lane.sh';
        $generator->generate($script, [
            'lane_name' => 'php8.4-dev',
            'php_version' => '8.4',
            'php_binary' => '/usr/bin/php8.4',
            'tool_php_binary' => '/usr/bin/php',
            'stability' => 'dev',
            'component_dir' => $this->tmp . '/c',
            'tools_dir' => $this->tmp . '/t',
            'build_dir' => $this->tmp . '/c/build',
            'integration_suites' => [
                'integration' => [
                    'backends' => ['redis', 'ldap'],
                    'env_files' => ['/w/redis.env', '/w/ldap.env'],
                    'errors' => [],
                ],
                'live' => ['backends' => ['ldap'], 'env_files' => [], 'errors' => ['ldap: boom']],
            ],
        ]);
        $content = (string) file_get_contents($script);

        $this->assertLessThan(
            strpos($content, '--testsuite=\'integration\''),
            strpos($content, '=== Running PHPUnit ==='),
        );
        $this->assertStringContainsString(". '/w/redis.env'", $content);
        $this->assertStringContainsString(". '/w/ldap.env'", $content);
        $this->assertStringContainsString('INTEGRATION_EXIT=1', $content);
        $this->assertStringContainsString('exit "$INTEGRATION_EXIT"', $content);
        exec('bash -n ' . escapeshellarg($script), $out, $code);
        $this->assertSame(0, $code);
    }

    public function testMysqlInGithubModeInstallsServerAndCreatesLaneDatabase(): void
    {
        $commands = [];
        $runner = $this->createMock(CommandRunner::class);
        $runner->method('run')->willReturnCallback(
            function (array $command, array $env = []) use (&$commands): array {
                $commands[] = [$command, $env];
                return ['exitCode' => 0, 'output' => ''];
            }
        );
        $installed = 0;
        $password = null;
        $backend = new MysqlBackend(
            $this->createMock(Output::class),
            $runner,
            'github',
            function (string $passwordFile) use (&$installed, &$password): array {
                $installed++;
                $password = file_get_contents($passwordFile);
                return ['success' => true, 'output' => '', 'exitCode' => 0];
            }
        );

        $env = $backend->start($this->tmp);
        $laneEnv = $backend->forLane('php8.4-dev', $this->tmp);

        $this->assertSame(1, $installed);
        $this->assertSame('horde-ci-user', $env['DB_MYSQL_USER']);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $password);
        $this->assertSame($password, $env['DB_MYSQL_PASS']);
        $this->assertSame('3306', $env['DB_MYSQL_PORT']);
        $this->assertSame(['DB_MYSQL_DB' => 'horde_ci_php8_4_dev'], $laneEnv);
        $last = end($commands);
        $this->assertStringContainsString('CREATE DATABASE `horde_ci_php8_4_dev`', end($last[0]));
        $this->assertSame($password, $last[1]['MYSQL_PWD']);
    }

    public function testPostgresqlInLocalModeSkipsWhenNotReachable(): void
    {
        $runner = $this->createMock(CommandRunner::class);
        $runner->method('run')->willReturn(['exitCode' => 2, 'output' => 'refused']);
        $backend = new PostgresqlBackend(
            $this->createMock(Output::class),
            $runner,
            'local',
            fn(): array => $this->fail('local mode must not install anything')
        );

        $this->expectException(IntegrationUnavailableException::class);
        $this->expectExceptionMessage('DB_PGSQL_HOST');
        $backend->start($this->tmp);
    }

    public function testSqliteCreatesFreshFilePerLane(): void
    {
        $backend = new SqliteBackend();
        $first = $backend->forLane('php8.4-dev', $this->tmp)['DB_SQLITE_PATH'];
        file_put_contents($first, 'stale');
        $again = $backend->forLane('php8.4-dev', $this->tmp)['DB_SQLITE_PATH'];
        $other = $backend->forLane('php8.5-dev', $this->tmp)['DB_SQLITE_PATH'];

        $this->assertSame($first, $again);
        $this->assertSame(0, filesize($again));
        $this->assertNotSame($first, $other);
    }

    public function testManagerWritesLaneEnvAndSkipsUnavailableBackend(): void
    {
        $sqlite = new SqliteBackend();
        $missing = $this->createMock(IntegrationBackend::class);
        $missing->method('start')->willThrowException(new IntegrationUnavailableException('no mysql'));
        $manager = new IntegrationManager(
            $this->createMock(Output::class),
            fn(string $name): IntegrationBackend => $name === 'sqlite' ? $sqlite : $missing
        );

        $started = $manager->start(['db' => ['sqlite'], 'sql' => ['mysql']], $this->tmp);
        $lane = $manager->forLane($started, 'php8.4-dev', $this->tmp);

        $this->assertSame([], $started['db']['env_files']);
        $this->assertCount(1, $lane['db']['env_files']);
        $this->assertStringContainsString('DB_SQLITE_PATH', (string) file_get_contents($lane['db']['env_files'][0]));
        $this->assertSame(['mysql: no mysql'], $lane['sql']['skipped']);
        $this->assertSame([], $lane['sql']['errors']);
    }

    public function testLaneScriptSkipsSuiteOfUnavailableBackend(): void
    {
        $generator = new LaneScriptGenerator($this->createMock(Output::class));
        $script = $this->tmp . '/run-lane.sh';
        $generator->generate($script, [
            'lane_name' => 'php8.4-dev',
            'php_version' => '8.4',
            'php_binary' => '/usr/bin/php8.4',
            'tool_php_binary' => '/usr/bin/php',
            'stability' => 'dev',
            'component_dir' => $this->tmp . '/c',
            'tools_dir' => $this->tmp . '/t',
            'build_dir' => $this->tmp . '/c/build',
            'integration_suites' => [
                'sql' => [
                    'backends' => ['mysql'],
                    'env_files' => [],
                    'errors' => [],
                    'skipped' => ['mysql: not reachable'],
                ],
            ],
        ]);
        $content = (string) file_get_contents($script);

        $this->assertStringContainsString('Skipped, backend unavailable: mysql: not reachable', $content);
        $this->assertStringNotContainsString("--testsuite='sql'", $content);
        $this->assertStringNotContainsString('INTEGRATION_EXIT=1', $content);
    }
}
