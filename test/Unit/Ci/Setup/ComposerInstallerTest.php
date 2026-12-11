<?php

/**
 * Copyright 2026 Horde LLC (http://www.horde.org/)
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

namespace Horde\Components\Test\Unit\Ci\Setup;

use Horde\Components\Ci\Setup\ComposerInstaller;
use Horde\Components\Output;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Tests for Composer installation and error classification.
 */
#[CoversClass(ComposerInstaller::class)]
class ComposerInstallerTest extends TestCase
{
    /** @return iterable<string, array{?string, string}> */
    public static function rootVersions(): iterable
    {
        yield 'declared prerelease overrides inherited version' => ['3.1.0-alpha', '3.1.0-alpha'];
        yield 'without metadata preserves inherited version' => [null, 'inherited-version'];
    }

    #[DataProvider('rootVersions')]
    public function testInstallScopesRootVersionToComposer(?string $version, string $expected): void
    {
        $dir = sys_get_temp_dir() . '/horde-composer-test-' . uniqid();
        mkdir($dir);
        $path = getenv('PATH');
        $rootVersion = getenv('COMPOSER_ROOT_VERSION');
        try {
            file_put_contents($dir . '/composer.json', '{"name":"horde/date"}');
            if ($version !== null) {
                file_put_contents($dir . '/.horde.yml', "version:\n  release: {$version}\n");
            }
            file_put_contents(
                $dir . '/composer',
                '<?php file_put_contents(__DIR__ . "/observed-version", getenv("COMPOSER_ROOT_VERSION"));'
            );
            chmod($dir . '/composer', 0o755);
            putenv('PATH=' . $dir . ':' . $path);
            putenv('COMPOSER_ROOT_VERSION=inherited-version');

            $installer = new ComposerInstaller($this->createStub(Output::class));
            $this->assertTrue($installer->install($dir, PHP_BINARY, 'dev'));
            $this->assertSame($expected, file_get_contents($dir . '/observed-version'));
            $this->assertSame('inherited-version', getenv('COMPOSER_ROOT_VERSION'));
        } finally {
            putenv($path === false ? 'PATH' : 'PATH=' . $path);
            putenv($rootVersion === false ? 'COMPOSER_ROOT_VERSION' : 'COMPOSER_ROOT_VERSION=' . $rootVersion);
            foreach (['composer.json', '.horde.yml', 'composer', 'observed-version'] as $file) {
                if (is_file($dir . '/' . $file)) {
                    unlink($dir . '/' . $file);
                }
            }
            rmdir($dir);
        }
    }

    public function testClassifyStabilityGate(): void
    {
        $msg = 'horde/mime[v3.0.0alpha4] require horde/listheaders ^2 '
            . '-> found horde/listheaders[2.0.0alpha1] but it does not '
            . 'match your minimum-stability.';
        $this->assertSame('stability_gate', ComposerInstaller::classifyError($msg));
    }

    public function testClassifyPlatformMissingPreResolution(): void
    {
        // Composer's pre-resolution rejection: a require key flagged
        // missing before the dependency tree is even examined.
        $msg = 'horde/mapi require ext-bcmath * -> it is missing from your system.';
        $this->assertSame('platform_missing', ComposerInstaller::classifyError($msg));
    }

    public function testClassifyPlatformMissingPostResolution(): void
    {
        // The longer post-resolution variant that suggests polyfills.
        $msg = "PHP's bcmath extension is missing from your system. "
            . "Install or enable PHP's bcmath extension.";
        $this->assertSame('platform_missing', ComposerInstaller::classifyError($msg));
    }

    public function testClassifyPhpVersionConflict(): void
    {
        $msg = 'horde/mapi[2.0.0alpha1] require php ^7 -> '
            . 'your php version (8.2.31) does not satisfy that requirement.';
        $this->assertSame('php_version', ComposerInstaller::classifyError($msg));
    }

    public function testClassifyUnknownFallsThrough(): void
    {
        $msg = 'No idea what this error means; some random failure.';
        $this->assertSame('unknown', ComposerInstaller::classifyError($msg));
    }

    public function testClassifyHandlesWorkflowCommandEscapedNewlines(): void
    {
        // GitHub-Actions-escaped newlines arrive as %0A.
        $msg = 'horde/listheaders -> found at alpha%0Abut it does not '
            . 'match your minimum-stability.';
        $this->assertSame('stability_gate', ComposerInstaller::classifyError($msg));
    }
}
