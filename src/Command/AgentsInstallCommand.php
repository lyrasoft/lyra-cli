<?php

/**
 * Part of cli project.
 *
 * @copyright  Copyright (C) 2022 __ORGANIZATION__.
 * @license    __LICENSE__
 */

declare(strict_types=1);

namespace Lyrasoft\Cli\Command;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;
use JsonException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputOption;
use Windwalker\Console\CommandInterface;
use Windwalker\Console\CommandWrapper;
use Windwalker\Console\IOInterface;
use Windwalker\Filesystem\Filesystem;

#[CommandWrapper(description: 'Install agents instructions and skills into the current project.')]
class AgentsInstallCommand implements CommandInterface
{
    public function configure(Command $command): void
    {
        $command->addArgument(
            'repo',
            InputArgument::IS_ARRAY,
            'GitHub repositories (owner/name). Defaults to lyrasoft/skills.'
        );
        $command->addOption(
            'ref',
            null,
            InputOption::VALUE_REQUIRED,
            'The branch, tag or commit.',
            'staging'
        );
        $command->addOption(
            'path',
            'p',
            InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY,
            'Sub paths inside files/{lang} to install. Empty means all.'
        );
        $command->addOption(
            'skills',
            's',
            InputOption::VALUE_NONE,
            'Only install the skills directory.'
        );
        $command->addOption(
            'lang',
            'l',
            InputOption::VALUE_REQUIRED,
            'The language directory.',
            'zh-TW'
        );
        $command->addOption(
            'target',
            't',
            InputOption::VALUE_REQUIRED,
            'The install directory, relative to the project root.',
            '.agents'
        );
        $command->addOption(
            'token',
            null,
            InputOption::VALUE_REQUIRED,
            'GitHub token for private repos or rate limits. Defaults to env GITHUB_TOKEN.'
        );
        $command->addOption(
            'no-link',
            null,
            InputOption::VALUE_NONE,
            'Do not create .github/copilot-instructions.md.'
        );
        $command->addOption('force', 'f', InputOption::VALUE_NONE, 'Overwrite existing files.');
    }

    public function execute(IOInterface $io): int
    {
        $repos = (array) $io->getArgument('repo') ?: ['lyrasoft/skills'];
        $ref = (string) $io->getOption('ref');
        $lang = trim((string) $io->getOption('lang'), '/\\');
        $base = 'files/' . $lang . '/';
        $paths = array_values(
            array_filter(
                array_map(static fn(string $path): string => trim($path, '/\\'), (array) $io->getOption('path'))
            )
        );

        if ($io->getOption('skills')) {
            $paths[] = 'skills';
        }

        $targetName = str_replace('\\', '/', (string) $io->getOption('target'));

        if ($targetName === ''
            || str_starts_with($targetName, '/')
            || preg_match('/^[A-Za-z]:/', $targetName)
            || $this->hasUnsafePathSegments($targetName)
        ) {
            $io->errorStyle()->error('The install target must be a relative path inside the project.');

            return 1;
        }

        $targetName = trim($targetName, '/');

        if ($targetName === '') {
            $io->errorStyle()->error('The install target must be a relative path inside the project.');

            return 1;
        }

        $repoPattern = '/^[A-Za-z0-9](?:[A-Za-z0-9_.-]*[A-Za-z0-9])?\/'
            . '[A-Za-z0-9](?:[A-Za-z0-9_.-]*[A-Za-z0-9])?$/';

        foreach ($repos as $repo) {
            if (!preg_match($repoPattern, $repo)) {
                $io->errorStyle()->error("Invalid GitHub repository: $repo");

                return 1;
            }
        }

        $root = getcwd();
        $target = $root . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $targetName);
        $force = (bool) $io->getOption('force');
        $token = $io->getOption('token') ?: getenv('GITHUB_TOKEN') ?: null;
        $headers = [
            'Accept' => 'application/vnd.github+json',
            'User-Agent' => 'lyra-cli',
        ];

        if ($token) {
            $headers['Authorization'] = 'Bearer ' . $token;
        }

        $http = new Client(['headers' => $headers, 'http_errors' => false]);
        $written = 0;
        $skipped = 0;

        foreach ($repos as $repo) {
            $result = $this->installRepo($io, $http, $repo, $ref, $base, $paths, $target, $targetName, $force);

            if ($result === null) {
                return 1;
            }

            $written += $result[0];
            $skipped += $result[1];
        }

        if ($written === 0 && $skipped === 0) {
            $io->errorStyle()->error('No files found.');

            return 1;
        }

        if (!$io->getOption('no-link')) {
            $this->linkCopilotInstructions($io, $root, $targetName);
        }

        $io->writeln("Installed $written file(s), skipped $skipped.");

        return 0;
    }

    /**
     * @param  string[]  $paths
     *
     * @return  array{int, int}|null  [written, skipped], or null on failure.
     */
    protected function installRepo(
        IOInterface $io,
        Client $http,
        string $repo,
        string $ref,
        string $base,
        array $paths,
        string $target,
        string $targetName,
        bool $force
    ): ?array {
        try {
            $treeResponse = $http->get(
                "https://api.github.com/repos/$repo/git/trees/" . rawurlencode($ref) . '?recursive=1'
            );
        } catch (GuzzleException $e) {
            $io->errorStyle()->error($e->getMessage());

            return null;
        }

        if ($treeResponse->getStatusCode() < 200 || $treeResponse->getStatusCode() >= 300) {
            $io->errorStyle()->error('GitHub API request failed: ' . $treeResponse->getStatusCode());

            return null;
        }

        try {
            $items = json_decode((string) $treeResponse->getBody(), true, 512, JSON_THROW_ON_ERROR)['tree'] ?? null;
        } catch (JsonException $e) {
            $io->errorStyle()->error('Could not parse GitHub tree response: ' . $e->getMessage());

            return null;
        }

        if (!is_array($items)) {
            $io->errorStyle()->error('GitHub tree response does not contain a file tree.');

            return null;
        }

        $skipped = 0;
        $downloads = [];

        foreach ($items as $item) {
            if (!is_array($item)
                || ($item['type'] ?? null) !== 'blob'
                || !is_string($item['path'] ?? null)
                || !str_starts_with($item['path'], $base)
            ) {
                continue;
            }

            $relative = substr($item['path'], strlen($base));

            if ($relative === '' || $this->hasUnsafePathSegments($relative) || !$this->matchPaths($relative, $paths)) {
                continue;
            }

            $dest = $target . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relative);

            if (file_exists($dest) && !$force) {
                $skipped++;
                $io->writeln("<comment>Skip</comment> $targetName/$relative");

                continue;
            }

            $downloads[$item['path']] = $dest;
        }

        $written = 0;

        foreach ($downloads as $path => $dest) {
            try {
                $response = $http->get(
                    "https://raw.githubusercontent.com/$repo/" . rawurlencode($ref) . '/'
                    . implode('/', array_map('rawurlencode', explode('/', $path)))
                );
            } catch (GuzzleException $e) {
                $io->errorStyle()->error($e->getMessage());

                return null;
            }

            if ($response->getStatusCode() < 200 || $response->getStatusCode() >= 300) {
                $io->errorStyle()->error("Download failed ({$response->getStatusCode()}): $path");

                return null;
            }

            Filesystem::mkdir(dirname($dest));
            Filesystem::write($dest, (string) $response->getBody());
            $written++;
            $io->writeln("<info>Write</info> $targetName/" . substr($dest, strlen($target) + 1));
        }

        return [$written, $skipped];
    }

    /**
     * @param  string[]  $paths
     */
    protected function matchPaths(string $relative, array $paths): bool
    {
        if ($paths === []) {
            return true;
        }

        foreach ($paths as $path) {
            if ($relative === $path || str_starts_with($relative, $path . '/')) {
                return true;
            }
        }

        return false;
    }

    protected function hasUnsafePathSegments(string $path): bool
    {
        return str_starts_with($path, '/')
            || str_contains($path, '\\')
            || in_array('..', explode('/', $path), true);
    }

    protected function linkCopilotInstructions(IOInterface $io, string $root, string $targetName): void
    {
        $file = $root . '/.github/copilot-instructions.md';
        $link = '@../' . ($targetName === '.' ? '' : $targetName . '/') . 'main.instructions.md';

        if (!is_file($file)) {
            Filesystem::mkdir(dirname($file));
            Filesystem::write($file, $link . "\n");
            $io->writeln('<info>Created</info> .github/copilot-instructions.md');

            return;
        }

        $content = (string) file_get_contents($file);

        if (str_contains($content, $link)) {
            return;
        }

        Filesystem::write($file, rtrim($content) . "\n\n" . $link . "\n");
        $io->writeln('<info>Updated</info> .github/copilot-instructions.md');
    }
}
