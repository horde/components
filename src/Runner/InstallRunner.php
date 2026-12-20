<?php

declare(strict_types=1);

namespace Horde\Components\Runner;

use Horde\Components\Composer\InstallationDirectory;
use Horde\Components\Composer\PathRepositoryDefinition;
use Horde\Components\Composer\RootComposerJsonFile;
use Horde\Components\Helper\Git;
use Horde\Components\RuntimeContext\GitCheckoutDirectory;
use Horde\Components\Output;
use Horde\Components\Wrapper\HordeYml;
use Horde\Composer\RecursiveCopy;
use Horde\Components\Helper\Composer;
use stdClass;
use Exception;

class InstallRunner
{
    public function __construct(
        private GitCheckoutDirectory $gitCheckoutDirectory,
        private InstallationDirectory $installationDirectory,
        private readonly Output $output,
        private readonly Git $gitHelper,
    ) {}

    public function run(bool $runComposer = false): bool
    {
        $baseComponent = 'horde/bundle';
        if (!$this->gitCheckoutDirectory->exists() || $this->gitCheckoutDirectory->getGitDirs()->count() == 0) {
            $this->output->warn("The developer checkout directory is missing or empty: " . $this->gitCheckoutDirectory);
            $this->output->help("Run horde-components github-clone-org");
            return false;
        }
        $baseComponentGitDir = $this->gitCheckoutDirectory->getGitDir($baseComponent);
        $targetVersion = $this->developmentVersion((string) $baseComponentGitDir);
        $this->output->OK("Using Git Checkout Directory: " . $this->gitCheckoutDirectory);
        if (!$this->installationDirectory->exists()) {
            $this->output->info("Installation directory is missing: " . $this->installationDirectory);
            if (mkdir((string) $this->installationDirectory, recursive: true)) {
                $this->output->ok("Created installation directory: " . $this->installationDirectory);
            } else {
                $this->output->fail("Could not create installation directory: " . $this->installationDirectory);
                return false;
            }
        }
        $this->output->OK("Using Web Tree Directory: " . $this->installationDirectory);
        if (!$this->installationDirectory->hasComposerJson()) {

            $repository = new PathRepositoryDefinition(
                $this->gitCheckoutDirectory,
                (object) [
                    'url' => $this->gitCheckoutDirectory . DIRECTORY_SEPARATOR . $baseComponent,
                    'options' => (object) [
                        'symlink' => false,
                        'versions' => [
                            $baseComponent => $targetVersion,
                        ],
                    ],
                ]
            );
            /*
            $commandString = sprintf(
                "COMPOSER_ALLOW_SUPERUSER=1 composer create-project horde/bundle %s %s --no-install --keep-vcs --repository='%s'",
                $this->installationDirectory,
                $targetVersion,
                json_encode($repository->dumpStdClass(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR, 512) // TODO: Check if this is needed
            );
            // TODO: Hook into composer instead
            $outputString = $resultCode = null;
            print($commandString);
            exec($commandString, $outputString, $resultCode);
            */

        }
        // TODO: If the root bundle component from the git dir was already "installed" in situ, it might contain symlink garbage under /var or /web mixed with genuine package content
        $copyHelper = new RecursiveCopy(
            (string) $baseComponentGitDir,
            (string) $this->installationDirectory,
            filter: [
                'vendor',
                'composer.lock',
                'composer.json',
            ],
        );
        $copyHelper->copy();

        // Handle composer.json individually for idempotency
        if (!$this->installationDirectory->hasComposerJson()) {
            copy(
                $baseComponentGitDir . '/composer.json',
                $this->installationDirectory->getComposerJsonPath()
            );
            $this->output->ok('Copied composer.json from bundle');
        } else {
            $this->output->info('Existing composer.json found — merging bundle dependencies');
        }

        // Inject all horde apps as local sources.
        try {
            $composerJson = $this->installationDirectory->getComposerJson();
        } catch (Exception $e) {
            $this->output->fail('Could not read composer.json file from installation directory: ' . $this->installationDirectory);
            return false;
        }

        // Merge bundle's baseline sections into existing file (noop for fresh installs)
        $bundleJson = RootComposerJsonFile::loadFile($baseComponentGitDir . '/composer.json');
        $composerJson->mergeFrom($bundleJson);
        $composerJson->setDevelopmentBranch($targetVersion);
        foreach ($this->gitCheckoutDirectory->getHordeYmlDirs() as $hordeYmlDir) {
            $hordeYml = new HordeYml($hordeYmlDir);
            // Extensions require compilation (phpize/configure/make) — skip them as path repos
            if (($hordeYml['type'] ?? 'library') === 'extension') {
                continue;
            }
            try {
                $pathRepositoryOptions = [
                    'versions' => [
                        $hordeYml->getComposerName() => $this->developmentVersion((string) $hordeYmlDir),
                    ],
                ];
            } catch (Exception $e) {
                $this->output->warn('Skipping ' . $hordeYmlDir . ': ' . $e->getMessage());
                continue;
            }
            $composerJson->getRepositoryList()->ensurePresent(new PathRepositoryDefinition($hordeYmlDir, (object) $pathRepositoryOptions));
        }
        $composerJson->setPreferStable()->setMinimumStability('dev');
        $composerJson->writeFile($this->installationDirectory->getComposerJsonPath());
        $this->output->OK("Packages from git dir are set as local repositories. Only foreign packages are installed via packagist.");
        if (!$runComposer) {
            $this->output->info('Run composer install in the installation directory.');
            return true;
        }

        $composer = new Composer();
        try {
            $composerBin = $composer->detectComposerBin();
        } catch (Exception $e) {
            $this->output->fail('Composer is required for --composer: ' . $e->getMessage());
            return false;
        }

        $this->output->info('Running composer install...');
        $output = [];
        $returnCode = 0;
        exec(
            'cd ' . escapeshellarg((string) $this->installationDirectory)
            . ' && ' . escapeshellarg($composerBin) . ' install --no-interaction 2>&1',
            $output,
            $returnCode
        );
        foreach ($output as $line) {
            $this->output->plain($line);
        }
        if ($returnCode !== 0) {
            $this->output->fail("Composer install failed with exit code {$returnCode}.");
            return false;
        }

        $this->output->ok('Composer install completed');
        $this->reportRuntimeState();
        return true;
    }

    private function reportRuntimeState(): void
    {
        $installDir = (string) $this->installationDirectory;
        $checks = [
            'vendor/autoload.php' => is_file($installDir . '/vendor/autoload.php'),
            'var/config' => is_dir($installDir . '/var/config'),
            'web' => is_dir($installDir . '/web'),
        ];
        foreach ($checks as $path => $available) {
            if ($available) {
                $this->output->ok("Runtime path available: {$path}");
            } else {
                $this->output->warn("Runtime path missing: {$path}");
            }
        }

        $installed = $installDir . '/vendor/composer/installed.php';
        if (is_file($installed)) {
            $packages = require $installed;
            if (is_array($packages['versions'] ?? null)) {
                $this->output->info('Installed Composer packages: ' . count($packages['versions']));
            }
        }
    }

    private function developmentVersion(string $componentPath): string
    {
        $branch = $this->gitHelper->getCurrentBranch($componentPath);

        if ($branch === '' || $branch === 'HEAD') {
            throw new Exception('Could not determine a branch for ' . $componentPath);
        }

        return 'dev-' . $branch;
    }
}
