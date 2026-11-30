<?php

declare(strict_types=1);

namespace Horde\Components\Test\Unit\Ci\Init;

use Horde\Components\Ci\Init\InitCommand;
use Horde\Components\Output;
use Horde\Components\Release\Branch\BranchDefinition;
use Horde\Components\Release\Branch\BranchRoleMap;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(InitCommand::class)]
class InitCommandTest extends TestCase
{
    private string $componentPath;

    protected function setUp(): void
    {
        $this->componentPath = sys_get_temp_dir() . '/horde-ci-init-' . uniqid();
        mkdir($this->componentPath, 0o755, true);
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->componentPath);
    }

    public function testWorkflowBranchFiltersUseConfiguredBranchRoles(): void
    {
        $command = new InitCommand($this->createStub(Output::class));

        self::assertTrue($command->execute($this->componentPath, 'github', true));

        $workflow = file_get_contents(
            $this->componentPath . '/.github/workflows/ci.yml'
        );
        self::assertNotFalse($workflow);

        $branches = array_map(
            static fn(BranchDefinition $branch): string => $branch->name(),
            BranchRoleMap::load()->all()
        );
        $filter = 'branches: ' . json_encode($branches, JSON_THROW_ON_ERROR);

        self::assertSame(2, substr_count($workflow, $filter));
    }

    private function removeDirectory(string $directory): void
    {
        if (!is_dir($directory)) {
            return;
        }

        foreach (array_diff(scandir($directory), ['.', '..']) as $entry) {
            $path = $directory . '/' . $entry;
            is_dir($path) ? $this->removeDirectory($path) : unlink($path);
        }

        rmdir($directory);
    }
}
