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
use Lyrasoft\Cli\Download\BlobDownloaderInterface;
use Lyrasoft\Cli\Download\GhBlobDownloader;
use Lyrasoft\Cli\Download\HttpBlobDownloader;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Question\Question;
use Symfony\Component\Process\Exception\ExceptionInterface as ProcessExceptionInterface;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;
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
            'GitHub repositories (owner/name). Defaults to lyrasoft/skills.',
        );
        $command->addOption(
            'ref',
            null,
            InputOption::VALUE_REQUIRED,
            'The branch, tag or commit.',
            'staging',
        );
        $command->addOption(
            'path',
            'p',
            InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY,
            'Sub paths inside files/{lang} to install. Empty means all.',
        );
        $command->addOption(
            'skills',
            's',
            InputOption::VALUE_NONE,
            'Only install the skills directory.',
        );
        $command->addOption(
            'lang',
            'l',
            InputOption::VALUE_REQUIRED,
            'The language directory. Asked interactively when omitted.',
        );
        $command->addOption(
            'target',
            't',
            InputOption::VALUE_REQUIRED,
            'The install directory, relative to the project root.',
            '.agents',
        );
        $command->addOption(
            'token',
            null,
            InputOption::VALUE_REQUIRED,
            'GitHub token for private repos or rate limits. Defaults to env GITHUB_TOKEN or ~/.lyra/.github.token; '
            . 'invalid tokens prompt for a replacement.',
        );
        $command->addOption(
            'no-link',
            null,
            InputOption::VALUE_NONE,
            'Do not write instruction links in AGENTS.md or .github/copilot-instructions.md.',
        );
        $command->addOption('force', 'f', InputOption::VALUE_NONE, 'Overwrite existing files.');
    }

    public function execute(IOInterface $io): int
    {
        $gh = $this->findGithubCli();
        $repos = (array) $io->getArgument('repo') ?: ['lyrasoft/skills'];
        $ref = (string) $io->getOption('ref');
        $lang = $io->getOption('lang');

        if ($lang === null || $lang === '') {
            $choices = ['zh-TW' => '繁體中文 (zh-TW)', 'en' => 'English (en)'];
            $lang = $io->isInteractive()
                ? ($io->askSelect('Choose the agents language?', $choices, 'zh-TW') ?? 'zh-TW')
                : 'zh-TW';
        }

        $lang = trim((string) $lang, '/\\');
        $base = 'files/' . $lang . '/';
        $paths = array_values(
            array_filter(
                array_map(static fn(string $path): string => trim($path, '/\\'), (array) $io->getOption('path')),
            ),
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
        $http = null;
        $written = 0;
        $skipped = 0;

        foreach ($repos as $repo) {
            $result = $this->installRepo($io, $http, $gh, $repo, $ref, $base, $paths, $target, $targetName, $force);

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
            $this->linkAgentsInstructions($io, $root, $targetName);
            $this->linkCopilotInstructions($io, $root, $targetName);
        }

        $io->writeln("Installed $written file(s), skipped $skipped.");

        return 0;
    }

    protected function createHttpClient(?string $token): Client
    {
        $headers = [
            'Accept' => 'application/vnd.github+json',
            'User-Agent' => 'lyra-cli',
        ];

        if ($token) {
            $headers['Authorization'] = 'Bearer ' . $token;
        }

        return new Client(['headers' => $headers, 'http_errors' => false]);
    }

    protected function findGithubCli(): ?string
    {
        return (new ExecutableFinder())->find('gh');
    }

    protected function ghApi(IOInterface $io, string $gh, string $endpoint): ?string
    {
        $process = new Process([
            $gh,
            'api',
            '--hostname',
            'github.com',
            '--header',
            'Accept: application/vnd.github+json',
            $endpoint,
        ]);
        $process->setTimeout(60);

        try {
            $process->run();
        } catch (ProcessExceptionInterface $e) {
            $io->errorStyle()->warning('Could not run gh api: ' . $e->getMessage() . '. Falling back to HTTP.');

            return null;
        }

        if (!$process->isSuccessful()) {
            $io->errorStyle()->warning(
                'gh api failed (exit code ' . $process->getExitCode() . '). Falling back to HTTP.',
            );

            return null;
        }

        return $process->getOutput();
    }

    protected function getHttpClient(IOInterface $io, ?Client &$http): Client
    {
        if ($http === null) {
            $token = $io->getOption('token') ?: getenv('GITHUB_TOKEN') ?: $this->readCachedToken();
            $http = $this->createHttpClient($token);
        }

        return $http;
    }

    /**
     * @param  string[]  $paths
     *
     * @return  array{int, int}|null  [written, skipped], or null on failure.
     */
    protected function installRepo(
        IOInterface $io,
        ?Client &$http,
        ?string $gh,
        string $repo,
        string $ref,
        string $base,
        array $paths,
        string $target,
        string $targetName,
        bool $force,
    ): ?array {
        $url = "https://api.github.com/repos/$repo/git/trees/" . rawurlencode($ref) . '?recursive=1';
        $treeBody = null;

        if ($gh !== null) {
            $treeBody = $this->ghApi($io, $gh, "repos/$repo/git/trees/" . rawurlencode($ref) . '?recursive=1');

            if ($treeBody !== null) {
                try {
                    $tree = json_decode($treeBody, true, 512, JSON_THROW_ON_ERROR);
                    if (!is_array($tree) || !is_array($tree['tree'] ?? null)) {
                        throw new JsonException('Missing file tree.');
                    }
                } catch (JsonException $e) {
                    $io->errorStyle()->warning('Invalid gh api tree response. Falling back to HTTP.');
                    $treeBody = null;
                }
            }
        }

        $useGh = $treeBody !== null;
        $cacheToken = false;
        $newToken = null;

        for ($attempt = 0; !$useGh && $attempt < 2; $attempt++) {
            try {
                $treeResponse = $this->getHttpClient($io, $http)->get($url);
            } catch (GuzzleException $e) {
                $io->errorStyle()->error($e->getMessage());

                return null;
            }

            if ($treeResponse->getStatusCode() >= 200 && $treeResponse->getStatusCode() < 300) {
                $treeBody = (string) $treeResponse->getBody();
                break;
            }

            if ($treeResponse->getStatusCode() === 401) {
                if ($attempt === 0 && $io->isInteractive()) {
                    $io->errorStyle()->warning('GitHub token is invalid or expired.');
                    $newToken = $this->askForToken($io);

                    if ($newToken === null) {
                        return null;
                    }

                    $cacheToken = true;
                    $http = $this->createHttpClient($newToken);

                    continue;
                }

                $io->errorStyle()->error('GitHub token is invalid or expired.');

                return null;
            }

            if ($this->isRateLimited($treeResponse)) {
                $io->errorStyle()->warning('GitHub API rate limit reached.');

                if ($attempt === 0 && $io->isInteractive()
                    && $io->askConfirmation('Provide a GitHub token and retry? [y/N] ', false)
                ) {
                    $newToken = $this->askForToken($io);

                    if ($newToken === null) {
                        return null;
                    }

                    $cacheToken = true;
                    $http = $this->createHttpClient($newToken);

                    continue;
                }
            }

            $io->errorStyle()->error('GitHub API request failed: ' . $treeResponse->getStatusCode());

            return null;
        }

        try {
            $items = json_decode($treeBody, true, 512, JSON_THROW_ON_ERROR)['tree'] ?? null;
        } catch (JsonException $e) {
            $io->errorStyle()->error('Could not parse GitHub tree response: ' . $e->getMessage());

            return null;
        }

        if (!is_array($items)) {
            $io->errorStyle()->error('GitHub tree response does not contain a file tree.');

            return null;
        }

        if ($cacheToken && $newToken !== null) {
            $this->cacheToken($newToken);
            $io->writeln('<info>Cached</info> GitHub token in ~/.lyra/.github.token.');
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

            $downloads[$item['path']] = ['dest' => $dest, 'sha' => $item['sha'] ?? null];
        }

        $written = 0;
        $httpDownloads = [];
        $ghTargets = [];

        foreach ($downloads as $path => $download) {
            if ($useGh && is_string($download['sha']) && preg_match('/^[a-f0-9]{40,64}$/i', $download['sha'])) {
                $ghTargets[$path] = "repos/$repo/git/blobs/{$download['sha']}";

                continue;
            }

            if ($useGh) {
                $io->errorStyle()->warning("Missing blob SHA for $path. Falling back to HTTP.");
            }

            $httpDownloads[$path] = $download;
        }

        $failed = false;
        $save = function (string $path, ?string $content) use (
            $downloads,
            $target,
            $targetName,
            $io,
            &$written,
        ): bool {
            if ($content === null) {
                return false;
            }

            $dest = $downloads[$path]['dest'];
            Filesystem::mkdir(dirname($dest));
            Filesystem::write($dest, $content);
            $written++;
            $io->writeln("<info>Write</info> $targetName/" . substr($dest, strlen($target) + 1));

            return true;
        };

        if ($ghTargets !== []) {
            $this->createGhBlobDownloader($io, $gh)->download(
                $ghTargets,
                function (string $path, ?string $content) use ($save, $downloads, &$httpDownloads): void {
                    if (!$save($path, $content)) {
                        $httpDownloads[$path] = $downloads[$path];
                    }
                },
            );
        }

        if ($httpDownloads !== []) {
            $httpTargets = [];

            foreach ($httpDownloads as $path => $download) {
                $httpTargets[$path] = "https://raw.githubusercontent.com/$repo/" . rawurlencode($ref) . '/'
                    . implode('/', array_map('rawurlencode', explode('/', $path)));
            }

            (new HttpBlobDownloader($io, $this->getHttpClient($io, $http)))->download(
                $httpTargets,
                function (string $path, ?string $content) use ($save, &$failed): void {
                    if (!$save($path, $content)) {
                        $failed = true;
                    }
                },
            );

            if ($failed) {
                return null;
            }
        }

        return [$written, $skipped];
    }

    protected function createGhBlobDownloader(IOInterface $io, string $gh): BlobDownloaderInterface
    {
        return new GhBlobDownloader($io, $gh);
    }

    protected function isRateLimited(ResponseInterface $response): bool
    {
        $status = $response->getStatusCode();

        if ($status === 429) {
            return true;
        }

        if ($status !== 403) {
            return false;
        }

        $body = json_decode((string) $response->getBody(), true);

        return $response->getHeaderLine('X-RateLimit-Remaining') === '0'
            || (is_array($body) && is_string($body['message'] ?? null)
                && stripos($body['message'], 'rate limit') !== false);
    }

    protected function tokenCachePath(): string
    {
        $home = null;

        $homeCandidates = [
            $_SERVER['HOME'] ?? null,
            $_SERVER['USERPROFILE'] ?? null,
            getenv('HOME'),
            getenv('USERPROFILE'),
        ];

        foreach ($homeCandidates as $candidate) {
            if (is_string($candidate) && $candidate !== '') {
                $home = $candidate;

                break;
            }
        }

        if ($home === null) {
            throw new RuntimeException('Cannot determine the user home directory for the GitHub token cache.');
        }

        return rtrim($home, '/\\') . DIRECTORY_SEPARATOR . '.lyra' . DIRECTORY_SEPARATOR . '.github.token';
    }

    protected function askForToken(IOInterface $io): ?string
    {
        $question = new Question('GitHub token: ');
        $question->setHiddenFallback(false);
        $token = trim((string) $io->askAndHideAnswer($question));

        if ($token === '') {
            $io->errorStyle()->error('No GitHub token was provided.');

            return null;
        }

        return $token;
    }

    protected function readCachedToken(): ?string
    {
        $path = $this->tokenCachePath();

        if (!file_exists($path) && !is_link($path)) {
            return null;
        }

        if (is_link($path) || !is_file($path) || !is_readable($path)) {
            throw new RuntimeException('Cannot read the cached GitHub token: ' . $path);
        }

        $token = file_get_contents($path);

        if ($token === false || trim($token) === '') {
            throw new RuntimeException('Cannot read the cached GitHub token: ' . $path);
        }

        return trim($token);
    }

    protected function cacheToken(string $token): void
    {
        $path = $this->tokenCachePath();
        $directory = dirname($path);

        if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new RuntimeException('Cannot create token cache directory: ' . $directory);
        }

        if (is_link($path) || (file_exists($path) && !is_file($path))) {
            throw new RuntimeException('Cannot write the cached GitHub token: ' . $path);
        }

        $oldUmask = umask(0077);
        try {
            $file = fopen($path, 'c+b');
        } finally {
            umask($oldUmask);
        }

        if ($file === false) {
            throw new RuntimeException('Cannot write the cached GitHub token: ' . $path);
        }

        try {
            if (PHP_OS_FAMILY !== 'Windows' && !chmod($path, 0600)) {
                throw new RuntimeException('Cannot restrict permissions on the cached GitHub token: ' . $path);
            }

            if (!ftruncate($file, 0) || fwrite($file, $token . "\n") !== strlen($token) + 1 || !fflush($file)) {
                throw new RuntimeException('Cannot write the cached GitHub token: ' . $path);
            }
        } finally {
            fclose($file);
        }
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

    protected function linkAgentsInstructions(IOInterface $io, string $root, string $targetName): void
    {
        $file = $root . '/AGENTS.md';

        if (file_exists($file) || is_link($file)) {
            return;
        }

        $link = '@' . ($targetName === '.' ? '' : $targetName . '/') . 'main.instructions.md';

        Filesystem::write($file, $link . "\n");
        $io->writeln('<info>Created</info> AGENTS.md');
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
