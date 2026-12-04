<?php

/**
 * Horde\Components\Runner\GitNeedsRelease:: Find branches with unreleased changes.
 *
 * PHP Version 8.2+
 *
 * @category Horde
 * @package  Components
 * @license  http://www.horde.org/licenses/lgpl21 LGPL 2.1
 */

declare(strict_types=1);

namespace Horde\Components\Runner;

use Horde\Components\ConventionalCommit;
use Horde\Components\GitCommit;
use Horde\Components\Helper\Git as GitHelper;
use Horde\Components\Helper\Version;
use Horde\Components\Output;
use Horde\Components\Release\Branch\BranchRoleMap;
use Throwable;

/**
 * Checks the release and supported branches of repositories for
 * conventional commits that warrant a release.
 *
 * A branch needs a release if, since its last "chore(release):" commit, it
 * has a conventional commit which is not a chore.
 *
 * If the last such marker
 * is a "chore(release): open ..." commit, it is not reported.
 *
 * This prevents noise in the early lifecycle of a component's latest release branch
 */
class GitNeedsRelease
{
    private const LEVELS = ['subpatch' => 'fix', 'patch' => 'fix', 'minor' => 'minor', 'major' => 'major'];
    private const RANK = ['fix' => 1, 'minor' => 2, 'major' => 3];

    public function __construct(
        private readonly BranchRoleMap $branches,
        private readonly GitHelper $git,
        private readonly Output $output
    ) {}

    /**
     * @param list<string> $repoPaths Local repository directories.
     *
     * @return list<array{component: string, branch: string, level: string, current: string, next: string, commits: int}>
     */
    public function run(array $repoPaths): array
    {
        $names = [];
        $release = $this->branches->release()->name();
        if ($release !== '') {
            $names[] = $release;
        }
        foreach ($this->branches->supported() as $definition) {
            $names[] = $definition->name();
        }

        $found = [];
        foreach ($repoPaths as $path) {
            foreach ($names as $branch) {
                try {
                    $result = $this->analyze($path, $branch);
                } catch (Throwable $e) {
                    $this->output->warn(basename(dirname($path)) . '/' . basename($path) . ' ' . $branch . ': ' . $e->getMessage());
                    continue;
                }
                if ($result !== null) {
                    $found[] = $result;
                }
            }
        }

        if ($found === []) {
            $this->output->ok('No component branches need a release.');
            return [];
        }
        $this->output->bold('Component branches needing a release:');
        foreach ($found as $row) {
            $this->output->plain(sprintf(
                '%-40s %-16s %-6s %s -> %s (%d commits)',
                $row['component'],
                $row['branch'],
                $row['level'],
                $row['current'],
                $row['next'],
                $row['commits']
            ));
        }
        return $found;
    }

    /**
     * @return array{component: string, branch: string, level: string, current: string, next: string, commits: int}|null
     */
    public function analyze(string $path, string $branch): ?array
    {
        $ref = $this->resolveRef($path, $branch);
        if ($ref === null) {
            return null;
        }

        $out = $this->git->run(
            'log ' . escapeshellarg($ref) . ' --pretty=format:%H%x1f%s%x1f%b%x1e',
            $path
        )->getOutputString();

        $worthy = [];
        foreach (explode("\x1e", $out) as $record) {
            $record = ltrim($record, "\n");
            if ($record === '') {
                continue;
            }
            [$hash, $subject, $body] = array_pad(explode("\x1f", $record, 3), 3, '');
            if (str_starts_with($subject, 'chore(release): open ')) {
                return null;
            }
            if (str_starts_with($subject, 'chore(release):')) {
                $marker = true;
                break;
            }
            $commit = ConventionalCommit::fromGitCommit(
                new GitCommit(commit: $hash, subject: $subject, body: $body)
            );
            if ($commit !== null && $commit->type !== 'chore') {
                $worthy[] = $commit;
            }
        }
        if (empty($marker) || $worthy === []) {
            return null;
        }

        $level = 'fix';
        $stability = 'unchanged';
        foreach ($worthy as $commit) {
            $commitLevel = self::LEVELS[$commit->severity] ?? 'fix';
            if (self::RANK[$commitLevel] > self::RANK[$level]) {
                $level = $commitLevel;
            }
        }
        // The newest stability-changing commit wins
        foreach ($worthy as $commit) {
            if ($commit->stability !== 'unchanged') {
                $stability = $commit->stability;
                break;
            }
        }

        $tag = trim($this->git->run('describe --tags --abbrev=0 ' . escapeshellarg($ref), $path)->getOutputString());
        if ($tag === '') {
            return null;
        }
        $current = Version::fromComposerString($tag);
        $next = $current->nextVersionObject($level === 'fix' ? 'patch' : $level, $stability);

        return [
            'component' => basename(dirname($path)) . '/' . basename($path),
            'branch' => $branch,
            'level' => $level,
            'current' => $current->toFullSemverV2(),
            'next' => $next->toFullSemverV2(),
            'commits' => count($worthy),
        ];
    }

    private function resolveRef(string $path, string $branch): ?string
    {
        foreach (['refs/heads/' . $branch, 'refs/remotes/origin/' . $branch] as $ref) {
            $result = $this->git->run('rev-parse --verify --quiet ' . escapeshellarg($ref), $path);
            if (trim($result->getOutputString()) !== '') {
                return $ref;
            }
        }
        return null;
    }
}
