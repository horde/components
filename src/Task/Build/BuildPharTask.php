<?php

/**
 * Copyright 2024-2026 Horde LLC (http://www.horde.org/)
 *
 * See the enclosed file LICENSE for license information (LGPL). If you
 * did not receive this file, see http://www.horde.org/licenses/lgpl21.
 *
 * @author   Ralf Lang <ralf.lang@ralf-lang.de>
 * @category Horde
 * @license  http://www.horde.org/licenses/lgpl21 LGPL 2.1
 * @package  Components
 */

declare(strict_types=1);

namespace Horde\Components\Task\Build;

use DirectoryIterator;
use Horde\Components\Helper\Shell as ShellHelper;
use Horde\Components\Output;
use Horde\Components\Task\AbstractTask;
use Horde\Components\Task\Context;
use Horde\Components\Task\Result;
use Exception;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * Build a PHAR archive using Box.
 *
 * Copies the component to a temporary clean room, runs composer install there and
 * compiles with box. The PHAR is delivered to the location specified in box.json.dist
 * (e.g., 'build/horde-components.phar') of the original component directory
 * and uploads to GitHub with basename only (e.g., 'horde-components.phar'). Skips if
 * box.json.dist doesn't exist.
 *
 * Optional Options:
 * - phar_name (string) - Override PHAR filename
 *
 * Emitted Facts:
 * - phar.built (bool) - True if PHAR built
 * - phar.file_path (string) - Absolute path to PHAR file on disk
 * - phar.file_name (string) - Basename for GitHub upload (no directory prefix)
 * - phar.file_size (int) - PHAR size in bytes
 *
 * @author    Ralf Lang <ralf.lang@ralf-lang.de>
 * @category  Horde
 * @copyright 2024-2026 Horde LLC
 * @license   http://www.horde.org/licenses/lgpl21 LGPL 2.1
 * @package   Components
 */
class BuildPharTask extends AbstractTask
{
    public function __construct(
        Output $output,
        private readonly ShellHelper $shellHelper,
        bool $pretend = false
    ) {
        parent::__construct($output, $pretend);
    }

    public function shouldSkip(Context $context): bool
    {
        // Skip if no box.json.dist (not a PHAR-enabled component)
        $componentPath = $context->getComponentPath();
        return !file_exists($componentPath . '/box.json.dist');
    }


    public function getName(): string
    {
        return "Build Phar";
    }
    public function run(Context $context): Result
    {
        $componentPath = $context->getComponentPath();
        $boxConfig = $componentPath . '/box.json.dist';

        // Validate box.json.dist exists
        if (!file_exists($boxConfig)) {
            throw new Exception('box.json.dist not found');
        }

        // Check box utility available, falling back to box.phar
        $boxBin = null;
        foreach (['box', 'box.phar'] as $candidate) {
            if ($this->shellHelper->run('which ' . $candidate, $componentPath)->getReturnValue() === 0) {
                $boxBin = $candidate;
                break;
            }
        }
        if ($boxBin === null) {
            throw new Exception(
                "Box utility not found in PATH (tried box, box.phar). Install with: \ncomposer global require humbug/box\nor\nphive install box"
            );
        }

        // Determine PHAR file locations
        $overrideName = $context->getOption('phar_name');

        if ($overrideName === null) {
            // Read from box.json.dist
            $boxJson = json_decode(file_get_contents($boxConfig), true);
            $localPharFilename = $boxJson['output'] ?? 'dist.phar';
            $localPath = $componentPath . '/' . $localPharFilename;
            $uploadedFileName = basename($localPharFilename);
        } else {
            $localPath = $componentPath . '/' . $overrideName;
            $localPharFilename = $overrideName;
            $uploadedFileName = basename($overrideName);
        }

        // Build PHAR in a clean room so the bundled vendor/ tree is always
        // a fresh composer install, never whatever happens to be checked out.
        if (!$this->pretend) {
            $cleanRoom = sys_get_temp_dir() . '/horde-phar-' . bin2hex(random_bytes(6));
            try {
                $this->prepareCleanRoom($componentPath, $cleanRoom);

                if (file_exists($cleanRoom . '/composer.json')) {
                    $this->output->info('Running composer install in clean room');
                    $result = $this->shellHelper->run(
                        'composer install --no-dev --prefer-dist --optimize-autoloader --no-interaction 2>&1',
                        $cleanRoom
                    );
                    if ($result->getReturnValue() !== 0) {
                        throw new Exception('composer install failed: ' . $result->getOutputString());
                    }
                }

                // Box does not follow symlinks (e.g. path repositories).
                $resolvedSymlinks = $this->resolveVendorSymlinks($cleanRoom);
                if ($resolvedSymlinks) {
                    $this->output->info(
                        'Resolved ' . count($resolvedSymlinks) . ' vendor symlink(s) for PHAR build'
                    );
                }

                $result = $this->shellHelper->run($boxBin . ' compile', $cleanRoom);
                if ($result->getReturnValue() !== 0) {
                    throw new Exception('Failed to build PHAR: ' . $result->getOutputString());
                }

                $builtPath = $cleanRoom . '/' . $localPharFilename;
                if (!file_exists($builtPath)) {
                    throw new Exception("PHAR not found after build: {$builtPath}");
                }

                // Deliver the artifact to the original component's build dir
                if (!is_dir(dirname($localPath)) && !mkdir(dirname($localPath), 0o755, true)) {
                    throw new Exception('Cannot create output directory: ' . dirname($localPath));
                }
                if (!copy($builtPath, $localPath)) {
                    throw new Exception("Cannot copy PHAR to {$localPath}");
                }

                // Quick sanity check: PHAR is valid
                $result = $this->shellHelper->run('php ' . escapeshellarg($localPath) . ' version 2>&1', $componentPath);
                if ($result->getReturnValue() !== 0) {
                    throw new Exception('Built PHAR is not valid/executable');
                }
            } finally {
                if (is_dir($cleanRoom)) {
                    $this->removeDirectory($cleanRoom);
                }
            }
        }

        $pharSize = $this->pretend ? 0 : filesize($localPath);

        // Emit facts
        $context->setFact('phar.built', true);
        $context->setFact('phar.file_path', $localPath);
        $context->setFact('phar.file_name', $uploadedFileName);
        $context->setFact('phar.file_size', $pharSize);

        $action = $this->pretend ? 'Would build' : 'Built';
        $sizeInfo = $this->pretend ? '' : ' (' . $this->formatBytes($pharSize) . ')';

        return Result::success(
            "{$action} PHAR: {$uploadedFileName}{$sizeInfo}",
            [
                'phar_path' => $localPath,
                'phar_name' => $uploadedFileName,
                'phar_size' => $pharSize,
            ]
        );
    }

    /**
     * Format bytes to human-readable size.
     */
    private function formatBytes(int $bytes): string
    {
        $units = ['B', 'KB', 'MB', 'GB'];
        $pow = floor(($bytes ? log($bytes) : 0) / log(1024));
        $pow = min($pow, count($units) - 1);

        $bytes /= (1 << (10 * $pow));

        return round($bytes, 2) . ' ' . $units[$pow];
    }

    /**
     * Replace symlinked vendor directories with real file copies.
     *
     * Box does not follow symlinks, so symlinked packages would be
     * silently excluded from the PHAR. This scans vendor/ for symlinked
     * directories two levels deep (vendor/org/package) and replaces each
     * with a recursive copy of the target.
     *
     * @return array<string, string> Map of link path => original target
     */
    private function resolveVendorSymlinks(string $componentPath): array
    {
        $vendorDir = $componentPath . '/vendor';
        $resolved = [];

        if (!is_dir($vendorDir)) {
            return $resolved;
        }

        foreach (new DirectoryIterator($vendorDir) as $org) {
            if ($org->isDot() || !$org->isDir()) {
                continue;
            }
            foreach (new DirectoryIterator($org->getPathname()) as $pkg) {
                if ($pkg->isDot() || !$pkg->isLink()) {
                    continue;
                }
                $linkPath = $pkg->getPathname();
                $target = realpath($linkPath);
                if ($target === false || !is_dir($target)) {
                    continue;
                }

                $resolved[$linkPath] = $target;
                unlink($linkPath);
                $this->copyDirectory($target, $linkPath);
            }
        }

        return $resolved;
    }

    /**
     * Copy the component into a fresh directory, leaving out vendor/ and
     * build/. .git is kept because box's git-version needs it.
     */
    private function prepareCleanRoom(string $componentPath, string $cleanRoom): void
    {
        if (!mkdir($cleanRoom, 0o700, true)) {
            throw new Exception("Cannot create clean room directory: {$cleanRoom}");
        }
        foreach (new DirectoryIterator($componentPath) as $item) {
            if ($item->isDot() || in_array($item->getFilename(), ['vendor', 'build'], true)) {
                continue;
            }
            $result = $this->shellHelper->run(
                'cp -a ' . escapeshellarg($item->getPathname()) . ' ' . escapeshellarg($cleanRoom . '/'),
                $componentPath
            );
            if ($result->getReturnValue() !== 0) {
                throw new Exception('Failed to copy ' . $item->getFilename() . ' to clean room');
            }
        }
    }

    /**
     * Recursively copy a directory, skipping dev-only subdirectories.
     *
     * Excludes .git, vendor, test, tests, and build directories since
     * Box would also exclude them from the PHAR.
     */
    private function copyDirectory(string $source, string $dest): void
    {
        $skip = ['.git', 'vendor', 'test', 'tests', 'build'];
        mkdir($dest, 0o755);

        foreach (new DirectoryIterator($source) as $item) {
            if ($item->isDot()) {
                continue;
            }
            $targetPath = $dest . '/' . $item->getFilename();
            if ($item->isDir()) {
                if (in_array($item->getFilename(), $skip, true)) {
                    continue;
                }
                $this->copyDirectory($item->getPathname(), $targetPath);
            } else {
                copy($item->getPathname(), $targetPath);
            }
        }
    }

    /**
     * Recursively remove a directory.
     */
    private function removeDirectory(string $dir): void
    {
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dir, RecursiveDirectoryIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );

        foreach ($iterator as $item) {
            if ($item->isDir()) {
                rmdir($item->getPathname());
            } else {
                unlink($item->getPathname());
            }
        }
        rmdir($dir);
    }
}
