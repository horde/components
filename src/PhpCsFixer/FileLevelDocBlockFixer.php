<?php

/**
 * Copyright 2026 The Horde Project (https://www.horde.org/)
 *
 * See the enclosed file LICENSE for license information (LGPL-2.1-only). If you
 * did not receive this file, see https://www.horde.org/licenses/lgpl21.
 *
 * @author   Jan Schneider <jan@horde.org>
 * @license  https://www.horde.org/licenses/lgpl21 LGPL-2.1-only
 */

declare(strict_types=1);

/**
 * Custom PHP CS Fixer to normalize and create file-level docblocks.
 *
 * Copyright 2026 The Horde Project (http://www.horde.org/)
 *
 * See the enclosed file LICENSE for license information (LGPL). If you
 * did not receive this file, see http://www.horde.org/licenses/lgpl21.
 *
 * @category Horde
 * @package  Components
 * @author   Ralf Lang <ralf.lang@ralf-lang.de>
 * @license  http://www.horde.org/licenses/lgpl21 LGPL 2.1
 */

namespace Horde\Components\PhpCsFixer;

use PhpCsFixer\AbstractFixer;
use PhpCsFixer\FixerDefinition\FixerDefinition;
use PhpCsFixer\FixerDefinition\FixerDefinitionInterface;
use PhpCsFixer\FixerDefinition\CodeSample;
use PhpCsFixer\Tokenizer\Tokens;
use PhpCsFixer\Tokenizer\Token;
use RuntimeException;
use SplFileInfo;

/**
 * Normalizes file-level copyright notices and creates missing file-level docblocks.
 *
 * @category Horde
 * @package  Components
 * @author   Ralf Lang <ralf.lang@ralf-lang.de>
 * @license  http://www.horde.org/licenses/lgpl21 LGPL 2.1
 */
class FileLevelDocBlockFixer extends AbstractFixer
{
    public function getName(): string
    {
        return 'Horde/file_level_docblock';
    }

    public function getDefinition(): FixerDefinitionInterface
    {
        return new FixerDefinition(
            'Normalize file-level docblocks and create missing ones.',
            [
                new CodeSample(
                    '<?php
class Foo {}
'
                ),
            ],
            'Updates file-level copyright notices and creates missing file-level docblocks.'
        );
    }

    public function isCandidate(Tokens $tokens): bool
    {
        return $tokens->isTokenKindFound(T_DOC_COMMENT)
            || $this->hasClassLikeDeclaration($tokens);
    }

    public function getPriority(): int
    {
        return 5;
    }

    protected function applyFix(SplFileInfo $file, Tokens $tokens): void
    {
        $currentYear = date('Y');
        $declarationIndex = $this->findClassLikeDeclarationIndex($tokens);
        $classDocBlockIndex = $this->findClassDocBlockIndex($tokens, $declarationIndex);
        $docblockIndex = $this->findFileLevelDocBlock($tokens, $classDocBlockIndex);

        if ($docblockIndex === null && $declarationIndex !== null) {
            $componentPath = $this->getComponentPath($file);
            $firstYear = $this->getFirstCommitYear($file, $componentPath);
            $metadata = $this->getComponentMetadata($componentPath);
            $docblock = $this->createFileLevelDocBlock($firstYear, $currentYear, $metadata);

            foreach ($tokens as $index => $token) {
                if ($token->isGivenKind(T_OPEN_TAG)) {
                    $tokens->insertAt($index + 1, [new Token([T_DOC_COMMENT, "\n" . $docblock . "\n"])]);
                    $declarationIndex = $this->findClassLikeDeclarationIndex($tokens);
                    $classDocBlockIndex = $this->findClassDocBlockIndex($tokens, $declarationIndex);
                    $docblockIndex = $this->findFileLevelDocBlock($tokens, $classDocBlockIndex);
                    break;
                }
            }
        }

        if ($docblockIndex === null) {
            return;
        }

        $content = $this->updateFileLevelDocBlock($tokens[$docblockIndex]->getContent(), $currentYear);
        $mergedLines = [];
        $duplicateIndices = [];
        foreach ($tokens as $index => $token) {
            if (
                $index <= $docblockIndex
                || ($declarationIndex !== null && $index >= $declarationIndex)
                || $index === $classDocBlockIndex
                || !$token->isGivenKind(T_DOC_COMMENT)
                || !$this->isMisplacedFileLevelDocBlock($token->getContent())
            ) {
                continue;
            }

            $duplicateContent = $this->updateFileLevelDocBlock($token->getContent(), $currentYear);
            $lines = $this->getCopyrightAndAuthorLines($duplicateContent);
            if ($lines === []) {
                continue;
            }
            $duplicateIndices[] = $index;
            foreach ($lines as $line) {
                $mergedLines[] = $line;
            }
        }

        if ($mergedLines !== []) {
            $content = $this->mergeDocBlockLines($content, $mergedLines);
            $content = $this->updateFileLevelDocBlock($content, $currentYear);
        }
        $tokens[$docblockIndex] = new Token([T_DOC_COMMENT, $content]);

        foreach (array_reverse($duplicateIndices) as $index) {
            $this->removeDocBlock($tokens, $index);
        }
    }

    private function findFileLevelDocBlock(Tokens $tokens, ?int $classDocBlockIndex): ?int
    {
        foreach ($tokens as $index => $token) {
            if ($token->isGivenKind(T_DOC_COMMENT)) {
                return $index === $classDocBlockIndex ? null : $index;
            }

            if (
                $token->isGivenKind(T_OPEN_TAG)
                || $token->isGivenKind(T_WHITESPACE)
                || $token->isGivenKind(T_COMMENT)
                || $token->isGivenKind(T_INLINE_HTML)
            ) {
                continue;
            }

            return null;
        }

        return null;
    }

    private function findClassLikeDeclarationIndex(Tokens $tokens): ?int
    {
        foreach ($tokens as $index => $token) {
            if ($token->isGivenKind(T_INTERFACE) || $token->isGivenKind(T_TRAIT)) {
                return $index;
            }
            if (!$token->isGivenKind(T_CLASS)) {
                continue;
            }

            for ($previousIndex = $index - 1; $previousIndex >= 0; $previousIndex--) {
                $previousToken = $tokens[$previousIndex];
                if ($previousToken->isGivenKind(T_WHITESPACE) || $previousToken->isGivenKind(T_COMMENT)) {
                    continue;
                }
                if ($previousToken->isGivenKind(T_DOUBLE_COLON)) {
                    break;
                }
                return $index;
            }

            if ($previousIndex < 0) {
                return $index;
            }
        }

        return null;
    }

    private function findClassDocBlockIndex(Tokens $tokens, ?int $declarationIndex): ?int
    {
        if ($declarationIndex === null) {
            return null;
        }

        for ($index = $declarationIndex - 1; $index >= 0; $index--) {
            $token = $tokens[$index];
            if ($token->isGivenKind(T_WHITESPACE) || $token->isGivenKind(T_COMMENT)) {
                continue;
            }
            if (!$token->isGivenKind(T_DOC_COMMENT)) {
                return null;
            }

            if (
                preg_match('/^\s*\*\s*Copyright\b/m', $token->getContent())
                || $this->isMisplacedFileLevelDocBlock($token->getContent())
            ) {
                return null;
            }

            return $index;
        }

        return null;
    }

    private function hasClassLikeDeclaration(Tokens $tokens): bool
    {
        return $this->findClassLikeDeclarationIndex($tokens) !== null;
    }

    /**
     * @return list<string>
     */
    private function getCopyrightAndAuthorLines(string $docblock): array
    {
        $lines = [];
        foreach (explode("\n", $docblock) as $line) {
            if (preg_match('/^\s*\*\s*(?:Copyright\b|@author\b).*$/', $line)) {
                $lines[] = $line;
            }
        }
        return $lines;
    }

    private function isMisplacedFileLevelDocBlock(string $docblock): bool
    {
        $hasCopyrightOrAuthor = false;
        foreach (explode("\n", $docblock) as $line) {
            $content = trim(preg_replace('/^\s*\*\s?/', '', $line) ?? $line);
            if ($content === '' || $content === '/**' || $content === '*/' || $content === '/') {
                continue;
            }
            if (preg_match('/^(?:Copyright\b|@(?:author|license|category|package)\b)/', $content)) {
                if (preg_match('/^(?:Copyright\b|@author\b)/', $content)) {
                    $hasCopyrightOrAuthor = true;
                }
                continue;
            }
            if (
                preg_match('/^See the enclosed file LICENSE\b/', $content)
                || preg_match('/^did not receive this file, see\b/', $content)
            ) {
                continue;
            }
            return false;
        }

        return $hasCopyrightOrAuthor;
    }

    /**
     * @param list<string> $lines
     */
    private function mergeDocBlockLines(string $docblock, array $lines): string
    {
        $existing = [];
        foreach ($this->getCopyrightAndAuthorLines($docblock) as $line) {
            $existing[$this->docBlockLineKey($line)] = true;
        }

        $copyrightLines = [];
        $authorLines = [];
        foreach ($lines as $line) {
            $key = $this->docBlockLineKey($line);
            if (isset($existing[$key])) {
                continue;
            }
            $existing[$key] = true;
            if (preg_match('/^\s*\*\s*Copyright\b/', $line)) {
                $copyrightLines[] = $line;
            } else {
                $authorLines[] = $line;
            }
        }
        if ($copyrightLines === [] && $authorLines === []) {
            return $docblock;
        }

        $docblockLines = explode("\n", $docblock);
        $copyrightIndexes = [];
        foreach ($docblockLines as $index => $line) {
            if (preg_match('/^\s*\*\s*Copyright\b/', $line)) {
                $copyrightIndexes[] = $index;
            }
        }

        if ($docblockLines === [] || !str_contains(end($docblockLines), '*/')) {
            throw new RuntimeException('Cannot merge entries into an invalid file-level docblock.');
        }

        if ($copyrightLines !== []) {
            $copyrightPosition = $copyrightIndexes !== [] ? max($copyrightIndexes) + 1 : 1;
            array_splice($docblockLines, $copyrightPosition, 0, $copyrightLines);
        }

        if ($authorLines !== []) {
            $authorIndexes = [];
            $licenseIndexes = [];
            foreach ($docblockLines as $index => $line) {
                if (preg_match('/^\s*\*\s*@author\b/', $line)) {
                    $authorIndexes[] = $index;
                } elseif (preg_match('/^\s*\*\s*@(?:license|category|package)\b/', $line)) {
                    $licenseIndexes[] = $index;
                }
            }
            $authorPosition = $authorIndexes !== []
                ? max($authorIndexes) + 1
                : ($licenseIndexes !== [] ? min($licenseIndexes) : count($docblockLines) - 1);
            array_splice($docblockLines, $authorPosition, 0, $authorLines);
        }

        return implode("\n", $docblockLines);
    }

    private function docBlockLineKey(string $line): string
    {
        $line = preg_replace('/^\s*\*\s?/', '', $line) ?? $line;
        return preg_replace('/\s+/', ' ', trim($line)) ?? trim($line);
    }

    private function removeDocBlock(Tokens $tokens, int $index): void
    {
        $previousIndex = $index - 1;
        $nextIndex = $index + 1;
        $previous = $previousIndex >= 0 ? $tokens[$previousIndex] : null;
        $next = $nextIndex < count($tokens) ? $tokens[$nextIndex] : null;

        $tokens->clearAt($index);
        if ($previous?->isGivenKind(T_WHITESPACE) && $next?->isGivenKind(T_WHITESPACE)) {
            $whitespace = $previous->getContent() . $next->getContent();
            $whitespace = preg_replace('/(?:[ \t]*\R){2,}/', "\n", $whitespace) ?? $whitespace;
            $tokens[$previousIndex] = new Token([T_WHITESPACE, $whitespace]);
            $tokens->clearAt($nextIndex);
        }
    }

    private function updateFileLevelDocBlock(string $docblock, string $currentYear): string
    {
        $lines = explode("\n", $docblock);
        foreach ($lines as &$line) {
            if (preg_match('/^(\s*\*\s*Copyright\s+)(\d{4})(?:-(\d{4}))?(\s+.*)$/', $line, $matches)) {
                $endYear = ($matches[3] ?? '') !== '' ? $matches[3] : $matches[2];
                if ($endYear !== $currentYear) {
                    $line = $matches[1] . $matches[2] . '-' . $currentYear . ($matches[4] ?? '');
                }
            }

            $line = preg_replace(
                '/^(\s*\*\s*Copyright\s+\d{4}(?:-\d{4})?\s+)Horde LLC\b/',
                '$1The Horde Project',
                $line
            ) ?? $line;
        }
        unset($line);

        return preg_replace(
            '~http://www\.horde\.org(?=[:/?#\s)>]|$)~',
            'https://www.horde.org',
            implode("\n", $lines)
        ) ?? implode("\n", $lines);
    }

    private function getComponentPath(SplFileInfo $file): string
    {
        $configuredPath = getenv('HORDE_COMPONENT_PATH');
        if ($configuredPath !== false && $configuredPath !== '') {
            $path = realpath($configuredPath);
            if ($path === false || !is_file($path . '/.horde.yml')) {
                throw new RuntimeException("Invalid HORDE_COMPONENT_PATH: {$configuredPath}");
            }
            return $path;
        }

        $filePath = realpath($file->getPathname());
        if ($filePath === false) {
            throw new RuntimeException('Cannot resolve file path for file-level docblock creation.');
        }

        $directory = dirname($filePath);
        while (true) {
            if (is_file($directory . '/.horde.yml')) {
                return $directory;
            }
            $parent = dirname($directory);
            if ($parent === $directory) {
                break;
            }
            $directory = $parent;
        }

        throw new RuntimeException("Could not find a component .horde.yml for {$filePath}.");
    }

    private function getFirstCommitYear(SplFileInfo $file, string $componentPath): string
    {
        $filePath = realpath($file->getPathname());
        if ($filePath === false || !str_starts_with($filePath, $componentPath . DIRECTORY_SEPARATOR)) {
            throw new RuntimeException('The PHP file is not located inside the target component.');
        }
        $relativePath = substr($filePath, strlen($componentPath) + 1);
        $process = proc_open(
            [
                'git',
                '-C',
                $componentPath,
                'log',
                '--follow',
                '--reverse',
                '--format=%ad',
                '--date=format:%Y',
                '--',
                $relativePath,
            ],
            [
                0 => ['file', '/dev/null', 'r'],
                1 => ['pipe', 'w'],
                2 => ['pipe', 'w'],
            ],
            $pipes
        );
        if (!is_resource($process)) {
            throw new RuntimeException('Could not start git to read the file first commit date.');
        }

        $output = stream_get_contents($pipes[1]);
        $error = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exitCode = proc_close($process);
        if ($exitCode !== 0 || $output === false) {
            throw new RuntimeException('Could not read the file first commit date: ' . trim((string) $error));
        }

        $firstYear = explode("\n", trim($output))[0] ?? '';
        if (!preg_match('/^\d{4}$/', $firstYear)) {
            throw new RuntimeException("No git history found for {$relativePath}.");
        }

        return $firstYear;
    }

    /**
     * @return array{author: string, email: string, license: string, uri: string}
     */
    private function getComponentMetadata(string $componentPath): array
    {
        $lines = file($componentPath . '/.horde.yml', FILE_IGNORE_NEW_LINES);
        if ($lines === false) {
            throw new RuntimeException("Could not read {$componentPath}/.horde.yml.");
        }

        $section = null;
        $author = [];
        $license = [];
        $seenFirstAuthor = false;
        foreach ($lines as $line) {
            if (preg_match('/^([A-Za-z0-9_-]+):\s*$/', $line, $matches)) {
                $section = $matches[1];
                continue;
            }

            if ($section === 'license' && preg_match('/^  (identifier|uri):\s*(.*?)\s*$/', $line, $matches)) {
                $license[$matches[1]] = $this->parseYamlScalar($matches[2]);
                continue;
            }

            if ($section !== 'authors') {
                continue;
            }

            if (preg_match('/^  -(?:\s+(.*))?$/', $line, $matches)) {
                if ($seenFirstAuthor) {
                    $section = null;
                    continue;
                }
                $seenFirstAuthor = true;
                if (isset($matches[1]) && preg_match('/^name:\s*(.*?)\s*$/', $matches[1], $field)) {
                    $author['name'] = $this->parseYamlScalar($field[1]);
                }
                continue;
            }

            if ($seenFirstAuthor && preg_match('/^    (name|email):\s*(.*?)\s*$/', $line, $matches)) {
                $author[$matches[1]] = $this->parseYamlScalar($matches[2]);
            }
        }

        if (empty($author['name']) || empty($license['identifier']) || empty($license['uri'])) {
            throw new RuntimeException('The target .horde.yml must define an author name and license identifier and URI.');
        }

        return [
            'author' => $author['name'],
            'email' => $author['email'] ?? '',
            'license' => $license['identifier'],
            'uri' => $license['uri'],
        ];
    }

    private function parseYamlScalar(string $value): string
    {
        $value = trim($value);
        if (str_starts_with($value, '"')) {
            $decoded = json_decode($value, true);
            if (is_string($decoded)) {
                return $decoded;
            }
        }
        if (str_starts_with($value, "'") && str_ends_with($value, "'")) {
            return str_replace("''", "'", substr($value, 1, -1));
        }

        return trim(preg_replace('/\s+#.*$/', '', $value) ?? $value);
    }

    /**
     * @param array{author: string, email: string, license: string, uri: string} $metadata
     */
    private function createFileLevelDocBlock(string $firstYear, string $currentYear, array $metadata): string
    {
        $uri = preg_replace(
            '~http://www\.horde\.org(?=[:/?#\s)]|$)~',
            'https://www.horde.org',
            $metadata['uri']
        ) ?? $metadata['uri'];
        $author = $metadata['author'];
        if ($metadata['email'] !== '') {
            $author .= ' <' . $metadata['email'] . '>';
        }
        $yearRange = $firstYear === $currentYear ? $currentYear : $firstYear . '-' . $currentYear;

        return sprintf(
            "/**\n * Copyright %s The Horde Project (https://www.horde.org/)\n *\n * See the enclosed file LICENSE for license information (%s). If you\n * did not receive this file, see %s.\n *\n * @author   %s\n * @license  %s %s\n */",
            $yearRange,
            $metadata['license'],
            $uri,
            $author,
            $uri,
            $metadata['license']
        );
    }
}
