<?php

/**
 * Horde\Components\Runner\Github:: runner for github operations.
 *
 * PHP Version 8.2+
 *
 * @category Horde
 * @package  Components
 * @author   Ralf Lang <ralf.lang@ralf-lang.de>
 * @license  http://www.horde.org/licenses/lgpl21 LGPL 2.1
 */

declare(strict_types=1);

namespace Horde\Components\Runner;

use Horde\Components\ConfigProvider\EffectiveConfigProvider;
use Horde\Components\Auth\AuthenticationFactory;
use Horde\Components\Exception;
use Horde\Components\Release\BranchRoles;
use RuntimeException;
use Horde\Components\Helper\Git as GitHelper;
use Horde\Components\Output;
use Horde\Components\Runner\GithubSync;
use Horde\GithubApiClient\GithubApiConfig;
use Horde\GithubApiClient\GithubOrganizationId;
use Horde\GithubApiClient\GithubRepository;
use Horde\Components\RuntimeContext\GitCheckoutDirectory;
use JsonException;

/**
 * Horde\Components\Runner\Github:: runner for github operations.
 *
 * Copyright 2020-2026 Horde LLC (http://www.horde.org/)
 *
 * See the enclosed file LICENSE for license information (LGPL). If you
 * did not receive this file, see http://www.horde.org/licenses/lgpl21.
 *
 * @category Horde
 * @package  Components
 * @author   Ralf Lang <ralf.lang@ralf-lang.de>
 * @license  http://www.horde.org/licenses/lgpl21 LGPL 2.1
 */
class Github
{
    /**
     * The repo base url.
     */
    private readonly string $gitRepoBase;

    /**
     * Where do we store local checkouts.
     */
    private readonly string $localCheckoutDir;

    /**
     * Constructor.
     *
     * @param EffectiveConfigProvider $config Configuration provider
     * @param array $arguments CLI arguments
     * @param array $options CLI options
     * @param Output $output The output handler
     * @param GitHelper $gitHelper Git helper for operations
     * @param AuthenticationFactory $authentication GitHub authentication
     * @param GitCheckoutDirectory $gitCheckoutDirectory Default checkout directory
     */
    public function __construct(
        private readonly EffectiveConfigProvider $config,
        private readonly array $arguments,
        private readonly array $options,
        private readonly Output $output,
        private readonly GitHelper $gitHelper,
        private readonly AuthenticationFactory $authentication,
        private readonly GitCheckoutDirectory $gitCheckoutDirectory
    ) {
        // Try new name first, then fall back to old name for backwards compatibility
        $this->gitRepoBase = $this->config->hasSetting('scm.repo.base')
            ? $this->config->getSetting('scm.repo.base')
            : ($this->config->hasSetting('git_repo_base')
                ? $this->config->getSetting('git_repo_base')
                : 'https://github.com/horde/');

        $localCheckoutDir = $this->config->hasSetting('checkout.dir')
            ? (string) $this->config->getSetting('checkout.dir')
            : (string) $this->gitCheckoutDirectory;
        $this->localCheckoutDir = rtrim($localCheckoutDir, '/') ?: '/';
    }

    public function run(): void
    {
        if ($this->arguments === ['git', 'prune-archived-repos']) {
            $this->runPruneArchivedRepos();
            return;
        }

        if (count($this->arguments) == 1 && $this->arguments[0] == 'github-clone-org') {
            // Check if --detect-differences flag is set
            // Argv converts dashes to underscores in option keys
            if (isset($this->options['detect_differences']) || isset($this->options['detect-differences'])) {
                $this->runDetectDifferences();
                return;
            }

            // Original github-clone-org behavior
            $rolesFile = $this->config->hasSetting('branches.roles_file')
                ? $this->config->getSetting('branches.roles_file')
                : null;
            $headBranch = BranchRoles::load($rolesFile)->releaseBranch();
            $this->output->ok('About the clone a complete github org.');
            $this->output->plain('Trying to get the catalog');
            $repoMeta = $this->authentication->withEnvironmentPatFallback(
                fn(GithubApiConfig $config) => $this->authentication->createClient($config)
                    ->listRepositoriesInOrganization(new GithubOrganizationId('horde')),
                $this->output
            );
            // TODO: Build a helper object for checking if repo dir exists
            if (!file_exists($this->localCheckoutDir)) {
                $this->output->plain('Trying to create local checkout directory: ' . $this->localCheckoutDir);
                $res = mkdir(directory: $this->localCheckoutDir, recursive: true);
            }
            if (!is_dir($this->localCheckoutDir)) {
                $this->output->plain('Local checkout directory missing and could not be created: ' . $this->localCheckoutDir);
                throw new RuntimeException('Local checkout directory missing and could not be created');
            }
            if (!is_writable($this->localCheckoutDir)) {
                $this->output->plain('Local checkout directory is not writable: ' . $this->localCheckoutDir);
                throw new RuntimeException('Local checkout directory is not writable');
            }
            $includeArchived = !empty($this->options['include_archived'])
                || !empty($this->options['include-archived']);
            $catalog = [];
            foreach ($repoMeta as $repo) {
                // TODO: Build a helper object for checking if repo dir exists and another for creating if not
                $this->output->plain('Checking ' . $repo->getFullName());
                $repoDir = $this->localCheckoutDir . DIRECTORY_SEPARATOR . $repo->getFullName();
                if (is_dir($repoDir . DIRECTORY_SEPARATOR . '.git')) {
                    $this->output->plain('Repo seems to be checked out already: ' . $repo->getFullName());
                    // Update the local component
                    $this->gitHelper->fetch($repoDir);
                    $this->gitHelper->workflowUpdate($this->output, $repoDir, branch: $headBranch, source: $headBranch);
                } else {
                    $this->output->plain('Repo needs to be cloned: ' . $repo->getFullName());
                    $res = mkdir(directory: $repoDir, recursive: true);
                    $this->gitHelper->workflowClone($this->output, $repo->getCloneUrl(), $repoDir);
                }
                if ($includeArchived || !$this->isArchived($repo)) {
                    $catalog[$repo->getFullName()] = ['path' => $this->localCheckoutDir];
                }
            }
            file_put_contents($this->localCheckoutDir . '/repos.json', json_encode($catalog, JSON_PRETTY_PRINT));
            return;
        } elseif (count($this->arguments) == 1) {
            $this->output->help('For usage help, run: horde-components help git');
            return;
        }
    }

    private function runPruneArchivedRepos(): void
    {
        if (!is_dir($this->localCheckoutDir)) {
            $this->output->info('Local checkout directory does not exist; nothing to prune.');
            return;
        }
        if (!is_writable($this->localCheckoutDir)) {
            throw new RuntimeException('Local checkout directory is not writable: ' . $this->localCheckoutDir);
        }

        $repositories = $this->authentication->withEnvironmentPatFallback(
            fn(GithubApiConfig $config) => $this->authentication->createClient($config)
                ->listRepositoriesInOrganization(new GithubOrganizationId('horde')),
            $this->output
        );

        $archivedRepos = [];
        foreach ($repositories as $repo) {
            if (!$this->isArchived($repo)) {
                continue;
            }
            $parts = explode('/', $repo->getFullName(), 2);
            $repoName = $repo->getName();
            if (strcasecmp($parts[0] ?? '', 'horde') !== 0
                || ($parts[1] ?? null) !== $repoName
                || $repoName === '.'
                || $repoName === '..'
                || str_contains($repoName, '/')
                || str_contains($repoName, '\\')) {
                throw new RuntimeException('Unexpected repository name from GitHub: ' . $repo->getFullName());
            }
            $archivedRepos[$repo->getFullName()] = $repoName;
        }

        $catalogPath = $this->localCheckoutDir . DIRECTORY_SEPARATOR . 'repos.json';
        $catalog = null;
        if (is_file($catalogPath)) {
            $catalogJson = file_get_contents($catalogPath);
            if ($catalogJson === false) {
                throw new RuntimeException('Could not read repository catalog: ' . $catalogPath);
            }
            try {
                $catalog = json_decode($catalogJson, true, flags: JSON_THROW_ON_ERROR);
            } catch (JsonException $e) {
                throw new RuntimeException('Could not parse repository catalog: ' . $catalogPath, 0, $e);
            }
            if (!is_array($catalog)) {
                throw new RuntimeException('Repository catalog must contain a JSON object: ' . $catalogPath);
            }
        }

        $orgDir = $this->localCheckoutDir . DIRECTORY_SEPARATOR . 'horde';
        $removed = [];
        if (is_dir($orgDir) && !is_link($orgDir)) {
            foreach ($archivedRepos as $fullName => $repoName) {
                $repoDir = $orgDir . DIRECTORY_SEPARATOR . $repoName;
                if (!file_exists($repoDir . DIRECTORY_SEPARATOR . '.git')
                    || (!is_dir($repoDir) && !is_link($repoDir))) {
                    continue;
                }
                $this->removeDirectory($repoDir);
                $removed[] = $fullName;
                $this->output->ok('Removed archived repository: ' . $fullName);
            }
        }

        if ($catalog !== null) {
            $catalogChanged = false;
            foreach (array_keys($archivedRepos) as $fullName) {
                if (array_key_exists($fullName, $catalog)) {
                    unset($catalog[$fullName]);
                    $catalogChanged = true;
                }
            }
            if ($catalogChanged) {
                try {
                    $catalogJson = json_encode($catalog, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR);
                } catch (JsonException $e) {
                    throw new RuntimeException('Could not encode repository catalog: ' . $catalogPath, 0, $e);
                }
                if (file_put_contents($catalogPath, $catalogJson) === false) {
                    throw new RuntimeException('Could not update repository catalog: ' . $catalogPath);
                }
            }
        }

        $this->output->ok(sprintf('Pruned %d archived repositories.', count($removed)));
    }

    private function isArchived(GithubRepository $repo): bool
    {
        $repoData = json_decode($repo->getJsonBody() ?? '{}', true);
        return is_array($repoData) && ($repoData['archived'] ?? false) === true;
    }

    private function removeDirectory(string $directory): void
    {
        if (is_link($directory) || !is_dir($directory)) {
            if (!unlink($directory)) {
                throw new RuntimeException('Could not remove archived repository path: ' . $directory);
            }
            return;
        }

        $entries = scandir($directory);
        if ($entries === false) {
            throw new RuntimeException('Could not read archived repository directory: ' . $directory);
        }
        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $directory . DIRECTORY_SEPARATOR . $entry;
            if (is_link($path) || !is_dir($path)) {
                if (!unlink($path)) {
                    throw new RuntimeException('Could not remove archived repository path: ' . $path);
                }
            } else {
                $this->removeDirectory($path);
            }
        }
        if (!rmdir($directory)) {
            throw new RuntimeException('Could not remove archived repository directory: ' . $directory);
        }
    }

    /**
     * Run detect-differences workflow.
     *
     * @return void
     */
    private function runDetectDifferences(): void
    {
        $sync = new GithubSync(
            $this->authentication,
            $this->gitCheckoutDirectory,
            $this->gitHelper,
            $this->output,
            'horde',
            $this->localCheckoutDir,
            $this->gitRepoBase
        );

        // Detect differences
        $report = $sync->detectDifferences();

        // Present report
        $sync->presentReport($report);

        // If --sync flag is set, clone missing repositories
        if (isset($this->options['sync']) && $report->hasRemoteOnly()) {
            $this->output->plain('');
            $sync->syncMissingRepositories($report->remoteOnly);
        }
    }
}
