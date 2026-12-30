<?php

/**
 * Tests for FileLevelDocBlockFixer.
 *
 * Copyright 2026 The Horde Project (https://www.horde.org/)
 *
 * See the enclosed file LICENSE for license information (LGPL). If you
 * did not receive this file, see https://www.horde.org/licenses/lgpl21.
 *
 * @category Horde
 * @package  Components
 * @author   Ralf Lang <ralf.lang@ralf-lang.de>
 * @license  https://www.horde.org/licenses/lgpl21 LGPL 2.1
 */

declare(strict_types=1);

namespace Horde\Components\Test\Unit\PhpCsFixer;

use Horde\Components\PhpCsFixer\FileLevelDocBlockFixer;
use Horde\Components\Test\PhpCsFixerLoader;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use PhpCsFixer\Tokenizer\Tokens;
use FilesystemIterator;
use SplFileInfo;

#[CoversClass(FileLevelDocBlockFixer::class)]
#[Group('phpcsfixer')]
#[RunTestsInSeparateProcesses]
class FileLevelDocBlockFixerTest extends TestCase
{
    private FileLevelDocBlockFixer $fixer;

    protected function setUp(): void
    {
        PhpCsFixerLoader::load();
        if (!class_exists('PhpCsFixer\AbstractFixer')) {
            $this->markTestSkipped('PHP-CS-Fixer is not available.');
        }
        $this->fixer = new FileLevelDocBlockFixer();
    }

    public function testFixerName(): void
    {
        $this->assertSame('Horde/file_level_docblock', $this->fixer->getName());
    }

    public function testClassInterfaceAndTraitAreCandidates(): void
    {
        foreach (['class Foo {}', 'interface Foo {}', 'trait Foo {}'] as $declaration) {
            $this->assertTrue($this->fixer->isCandidate(Tokens::fromCode('<?php ' . $declaration)));
        }
        $this->assertFalse($this->fixer->isCandidate(Tokens::fromCode('<?php Foo::class;')));
    }

    public function testUpdatesCopyrightHolderYearAndHordeUrls(): void
    {
        $year = date('Y');
        $input = '<?php
/**
 * Copyright 2020-2022 Horde LLC (http://www.horde.org/)
 * Copyright ' . $year . ' The Horde Project (http://www.horde.org/)
 * See http://www.horde.org/licenses/custom and http://www.horde.org
 */
class Foo {}
';
        $expected = str_replace(
            ['2020-2022', 'Horde LLC', 'http://www.horde.org'],
            ['2020-' . $year, 'The Horde Project', 'https://www.horde.org'],
            $input
        );

        $this->assertSame($expected, $this->fix($input));
    }

    public function testMergesAndRemovesMisplacedFileLevelDocBlock(): void
    {
        $year = date('Y');
        $input = '<?php
/**
 * Copyright 2018 The Horde Project (http://www.horde.org/)
 */
declare(strict_types=1);

use Example\Thing;

/**
 * Copyright 2010-2025 Horde LLC (http://www.horde.org/)
 * @author   Legacy Author <legacy@example.org>
 * @license  http://www.horde.org/licenses/lgpl21 LGPL 2.1
 */

/**
 * Actual class documentation.
 */
class Foo {}
';

        $actual = $this->fix($input);
        $this->assertStringContainsString(
            "Copyright 2018-{$year} The Horde Project (https://www.horde.org/)",
            $actual
        );
        $this->assertStringContainsString(
            "Copyright 2010-{$year} The Horde Project (https://www.horde.org/)",
            $actual
        );
        $this->assertStringContainsString('@author   Legacy Author <legacy@example.org>', $actual);
        $this->assertSame(2, substr_count($actual, '* Copyright '));
        $this->assertSame(0, substr_count($actual, '@license  http://www.horde.org/licenses/lgpl21 LGPL 2.1'));
        $this->assertStringContainsString('* Actual class documentation.', $actual);
        $this->assertStringNotContainsString('Horde LLC', $actual);
    }

    public function testRemovesMisplacedDocBlockImmediatelyAboveClass(): void
    {
        $input = '<?php
/**
 * Copyright 2018 The Horde Project (https://www.horde.org/)
 */
declare(strict_types=1);
namespace Example;

/**
 * @author   Legacy Author <legacy@example.org>
 */
class Foo {}
';

        $actual = $this->fix($input);
        $this->assertStringContainsString('@author   Legacy Author <legacy@example.org>', $actual);
        $this->assertSame(1, substr_count($actual, '/**'));
        $this->assertStringNotContainsString('*/' . "\nclass Foo", $actual);
    }

    public function testCreatesHeaderUsingFirstCommitAndComponentMetadata(): void
    {
        $directory = sys_get_temp_dir() . '/file-level-docblock-' . bin2hex(random_bytes(6));
        mkdir($directory . '/src', 0o755, true);

        try {
            file_put_contents(
                $directory . '/.horde.yml',
                "authors:\n  - name: First Author\n    email: first@example.org\n  - name: Second Author\nlicense:\n  identifier: LGPL-2.1-only\n  uri: http://www.horde.org/licenses/custom\n"
            );
            $filePath = $directory . '/src/Foo.php';
            $source = "<?php\nnamespace Example;\n/**\n * Class description.\n */\nclass Foo {}\n";
            file_put_contents($filePath, $source);

            $this->runGit($directory, ['init', '-q']);
            $this->runGit($directory, ['add', '.']);
            $this->runGit(
                $directory,
                ['-c', 'user.name=Test', '-c', 'user.email=test@example.org', 'commit', '-q', '--date=2014-05-06', '-m', 'Initial'],
                ['GIT_COMMITTER_DATE' => '2014-05-06T12:00:00Z']
            );

            $actual = $this->fix($source, $filePath);
            $year = date('Y');
            $this->assertStringContainsString(
                "Copyright 2014-{$year} The Horde Project (https://www.horde.org/)",
                $actual
            );
            $this->assertStringContainsString('@author   First Author <first@example.org>', $actual);
            $this->assertStringContainsString(
                '@license  https://www.horde.org/licenses/custom LGPL-2.1-only',
                $actual
            );
            $this->assertStringContainsString('namespace Example;', $actual);
            $this->assertStringContainsString('* Class description.', $actual);
            $this->assertStringNotContainsString('Second Author', $actual);
        } finally {
            $this->removeDirectory($directory);
        }
    }

    private function fix(string $code, string $path = '/tmp/FileLevelDocBlockFixerTest.php'): string
    {
        $tokens = Tokens::fromCode($code);
        $this->fixer->fix(new SplFileInfo($path), $tokens);
        return $tokens->generateCode();
    }

    /**
     * @param list<string> $arguments
     * @param array<string, string> $environment
     */
    private function runGit(string $directory, array $arguments, array $environment = []): void
    {
        $process = proc_open(
            array_merge(['git', '-C', $directory], $arguments),
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            null,
            array_merge(getenv(), $environment)
        );
        self::assertIsResource($process);
        stream_get_contents($pipes[1]);
        $error = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        self::assertSame(0, proc_close($process), (string) $error);
    }

    private function removeDirectory(string $directory): void
    {
        foreach (new FilesystemIterator($directory) as $entry) {
            if ($entry->isDir()) {
                $this->removeDirectory($entry->getPathname());
                continue;
            }
            unlink($entry->getPathname());
        }
        rmdir($directory);
    }
}
