<?php

/**
 * Components_Module_Qc:: checks the component for quality.
 *
 * PHP Version 8.2+
 *
 * @category Horde
 * @package  Components
 * @author   Gunnar Wrobel <wrobel@pardus.de>
 * @license  http://www.horde.org/licenses/lgpl21 LGPL 2.1
 */

declare(strict_types=1);

namespace Horde\Components\Module;

use Horde\Argv\Option;
use Horde\Components\Component;
use Horde\Components\Component\ComponentDirectory;
use Horde\Components\Exception;
use Horde\Components\RuntimeContext\CurrentWorkingDirectory;
use Horde\Components\Runner\Qc as RunnerQc;
use Horde\Components\Output;
use Horde\Components\Qc\Tasks as QcTasks;

/**
 * Components_Module_Qc:: checks the component for quality.
 *
 * Copyright 2011-2026 Horde LLC (http://www.horde.org/)
 *
 * See the enclosed file LICENSE for license information (LGPL). If you
 * did not receive this file, see http://www.horde.org/licenses/lgpl21.
 *
 * @category Horde
 * @package  Components
 * @author   Gunnar Wrobel <wrobel@pardus.de>
 * @license  http://www.horde.org/licenses/lgpl21 LGPL 2.1
 */
class Qc extends Base
{
    public function getOptionGroupTitle(): string
    {
        return 'Package quality control';
    }

    public function getOptionGroupDescription(): string
    {
        return 'This module runs a quality control check for the specified package.';
    }

    public function getOptionGroupOptions(): array
    {
        return [
            new Option(
                '-Q',
                '--qc',
                ['action' => 'store_true', 'help' => 'Check the package quality.']
            ),
            new Option(
                '--fix-qc-issues',
                ['action' => 'store_true', 'help' => 'Automatically fix QC issues where possible.']
            ),
            new Option(
                '--tools-dir',
                [
                    'action' => 'store',
                    'help' => 'Directory containing QC tool binaries (PHPUnit, PHPStan, etc.)',
                ]
            ),
            new Option(
                '--prefer-config-from',
                [
                    'action' => 'store',
                    'help' => 'Config file preference: "tool" (horde-components), "uut" (component being tested), or path to specific config. Applies to PHP CS Fixer and PHPStan.',
                ]
            ),
            new Option(
                '--dump-native',
                [
                    'action' => 'store_true',
                    'help' => 'Persist the underlying tool\'s native JSON next to the summary (e.g. phpstan-native.json). Used by the CI lane runner so per-finding aggregation can read findings from disk; off by default for local invocations.',
                ]
            ),
            new Option(
                '--testsuite',
                [
                    'action' => 'store',
                    'help' => 'Run only this PHPUnit testsuite (qc unit). Results are written to phpunit-<suite>-results*.{xml,json} so they do not replace the default run\'s results.',
                ]
            ),
            new Option(
                '--php',
                [
                    'action' => 'store',
                    'help' => 'PHP binary to run tool phars under. When set, qc unit executes PHPUnit as a subprocess instead of loading the phar in-process; qc phpstan and qc phpcsfixer prefix their tool invocations with this binary. Omitted by default (in-process for phpunit; phar shebang for phpstan/phpcsfixer). CI lane scripts pass this so each lane\'s target PHP runs the tools while horde-components itself runs under a tool-compatible PHP.',
                ]
            ),
        ];
    }

    /**
     * Get the usage title for this module.
     *
     * @return string The title.
     */
    public function getTitle(): string
    {
        return 'qc';
    }

    /**
     * Get the usage description for this module.
     *
     * @return string The description.
     */
    public function getUsage(): string
    {
        return 'Check the package quality.';
    }

    /**
     * Get a short one-line description for command listings.
     *
     * @return string The short description.
     */
    public function getShortDescription(): string
    {
        return 'Run quality checks (linter, PHPStan, tests)';
    }

    /**
     * Return the action arguments supported by this module.
     *
     * @return array A list of supported action arguments.
     */
    public function getActions(): array
    {
        return ['qc'];
    }

    /**
     * Return the help text for the specified action.
     *
     * @param string $action The action.
     *
     * @return string The help text.
     */
    public function getHelp($action): string
    {
        return 'Run quality control checks for the component.

USAGE:
    horde-components qc [TASK1 TASK2 ...]

DESCRIPTION:
    The qc command executes automated quality control checks on the component.
    These checks are similar to those found on ci.horde.org and help ensure
    code quality before releases.

    When run without any task arguments, the DEFAULT pipeline is executed.
    When specific task names are provided as arguments, only those checks run.
    Multiple tasks can be specified to run them in sequence.

DEFAULT PIPELINE:
    When running "horde-components qc" without task names, these checks run:
    - gitignore (VCS configuration)
    - lint (syntax validation)
    - phpcsfixer (code style fixing)
    - unit (test suite)
    - phpstan (static analysis)
    - metrics (code quality metrics)

    Note: The "cs" (PHPCS), "md" (PHPMD), and "loc" (PHPLOC) checks must be
    explicitly requested.

AVAILABLE CHECKS:
    unit       Run the PHPUnit unit test suite
               Requires: PHPUnit installed globally or in vendor/bin/

    phpstan    Run PHPStan static analysis
               Requires: phpstan command available
               Checks: type errors, dead code, undefined variables, invalid types
               Levels: 0-9 (auto-detected from phpstan.neon or defaults to 4)
               Supports: baseline files for legacy code
               Outputs: JSON results to build/ directory
               Note: Default static analysis tool (PHPMD available via explicit call)

    md         Run PHP Mess Detector (PHPMD) to detect code quality issues
               Requires: phpmd command available
               Detects: unused code, suboptimal code, overcomplicated expressions
               Note: NOT in default pipeline - must be explicitly requested
               (PHPStan is the default static analysis tool)

    cs         Run PHP CodeSniffer (PHPCS) for code style analysis
               Requires: phpcs command available
               Checks: coding standards compliance
               Note: NOT in default pipeline - must be explicitly requested
               (phpcsfixer is the default code style tool)

    lint       Run PHP syntax check (php -l) on all PHP files
               Requires: PHP (always available)
               Checks: syntax errors, parse errors

    phpcsfixer Run PHP CS Fixer for code style fixing
               Requires: php-cs-fixer command available
               Fixes: code style issues automatically
               Supports: --fix-qc-issues to auto-fix (check mode by default)
               Outputs: JSON results to build/ directory

    loc        Run PHPLOC to analyze code size and structure (DEPRECATED)
               Requires: phploc command available
               Reports: lines of code, cyclomatic complexity, dependencies
               Status: Not in default pipeline (opt-in only)
               Note: PHPLOC is unmaintained, use metrics task instead

    metrics    Run PHPMetrics for modern code metrics analysis
               Requires: phpmetrics command available
               Reports: size, complexity, maintainability index, coupling, cohesion
               Outputs: HTML report to build/metrics/, JSON to build/metrics.json
               Status: In default pipeline
               Note: Modern replacement for deprecated LOC task

    gitignore  Check .gitignore file for required entries
               Requires: None (always available)
               Checks: /build/, /vendor/, IDE settings, tool caches
               Ignores: PHPStorm, VSCode, Claude, Cline, PHP-CS-Fixer, PHPStan
               Supports: --fix-qc-issues to auto-fix

BEHAVIOR:
    - Each check validates its requirements before running
    - Missing tools result in a warning and that check is skipped
    - Checks run sequentially in the order specified
    - The command exits after all checks complete
    - Each check reports its own error count

AUTO-FIX MODE:
    Use --fix-qc-issues to automatically fix issues where possible.
    Currently supported by:
    - gitignore: Creates or updates .gitignore with required entries
    - phpcsfixer: Fixes code style issues (runs in check mode without flag)

EXAMPLES:
    # Run default pipeline (gitignore, lint, phpcsfixer, unit, phpstan, metrics)
    horde-components qc

    # Run only syntax check (always works, no external tools needed)
    horde-components qc lint

    # Run only unit tests
    horde-components qc unit

    # Run only PHPStan static analysis
    horde-components qc phpstan

    # Run multiple specific checks
    horde-components qc unit lint
    horde-components qc phpstan md

    # Explicitly run PHPMD (not in default pipeline)
    horde-components qc md

    # Explicitly run PHPCS (not in default pipeline)
    horde-components qc cs

    # Explicitly run PHPLOC (not in default pipeline, deprecated)
    horde-components qc loc

    # Run modern metrics analysis (recommended over loc)
    horde-components qc metrics

    # Check code style (will not modify files)
    horde-components qc phpcsfixer

    # Fix code style issues
    horde-components qc phpcsfixer --fix-qc-issues

    # Check and fix .gitignore
    horde-components qc gitignore --fix-qc-issues

    # Run default pipeline with auto-fix
    horde-components qc --fix-qc-issues

    # Alternative: use the -Q flag (runs default pipeline)
    horde-components -Q

WORKING DIRECTORY:
    The qc command operates on the component in your current working directory.
    Make sure you are in a component directory (containing .horde.yml) before
    running quality checks.

EXIT STATUS:
    The command reports errors found by each check but continues running
    subsequent checks. Individual check results are displayed with:
    - [   OK   ] No problems found
    - [  WARN  ] N error(s) found

INSTALLING REQUIRED TOOLS:
    # Install PHPUnit
    composer require --dev phpunit/phpunit

    # Install PHPMD
    composer require --dev phpmd/phpmd

    # Install PHPCS
    composer require --dev squizlabs/php_codesniffer

    # Install PHPLOC (deprecated, use phpmetrics instead)
    composer require --dev phploc/phploc

    # Install PHPMetrics (modern metrics tool)
    composer require --dev phpmetrics/phpmetrics

NOTE:
    The lint check (php -l) always works without additional dependencies
    and is useful for quick syntax validation.';
    }

    /**
     * Determine if this module should act. Run all required actions if it has
     * been instructed to do so.
     *
     * @param array $options CLI options
     * @param array $arguments CLI arguments
     * @param Component|null $component The selected component (if any)
     *
     * @return bool True if the module performed some action.
     */
    public function handle(array $options, array $arguments, ?Component $component = null): bool
    {
        if (isset($arguments[0]) && $arguments[0] == 'qc') {
            // Resolve component from working directory
            $componentDirectory = new ComponentDirectory(new CurrentWorkingDirectory());
            $component = $this->dependencies
                ->getComponentFactory()
                ->createSource($componentDirectory);

            // Get dependencies
            $output = $this->dependencies->get(Output::class);
            $qcTasks = $this->dependencies->get(QcTasks::class);

            // Instantiate and run runner
            $runner = new RunnerQc(
                $component,
                $arguments,
                $options,
                $output,
                $qcTasks
            );
            $result = $runner->run();
            if ($result->hasFailures()) {
                // Per the Module::handle() contract: bool=matched, exception=failure.
                // The shell exit code is the exception's getCode() (W1).
                throw new Exception(
                    'qc failed: ' . $result->summary(),
                    1
                );
            }
            return true;
        }
        return false;
    }
}
