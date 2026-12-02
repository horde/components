<?php

declare(strict_types=1);

namespace Horde\Components\Composer;

use Stringable;

/**
 * Represents the supposed root directory of a composer based horde installation
 */
class InstallationDirectory implements Stringable
{
    private string $installDir;

    public function __construct(string|Stringable $installDir)
    {
        $installDir = (string) $installDir;
        // Strip trailing slashes but keep a bare root "/"
        $this->installDir = $installDir === '' ? '' : (rtrim($installDir, '/') ?: '/');
    }

    public function exists()
    {
        return is_readable((string) $this->installDir);
    }

    public function __toString()
    {
        return (string) $this->installDir;
    }

    public function hasComposerJson(): bool
    {
        return is_readable($this->getComposerJsonPath());
    }

    public function getComposerJson(): RootComposerJsonFile
    {
        return RootComposerJsonFile::loadFile($this->getComposerJsonPath());
    }

    public function getComposerJsonPath(): string
    {
        return (string) $this->installDir . '/composer.json';
    }
}
