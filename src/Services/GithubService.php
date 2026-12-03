<?php

/**
 * Part of cli project.
 *
 * @copyright  Copyright (C) 2022 __ORGANIZATION__.
 * @license    __LICENSE__
 */

declare(strict_types=1);

namespace Lyrasoft\Cli\Services;

use Github\AuthMethod;
use Github\Client;
use Lyrasoft\Cli\Application;
use Lyrasoft\Cli\Helper\DevtoolsHelper;
use Symfony\Component\Console\Question\Question;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;
use Windwalker\Console\IO;
use Windwalker\Console\IOInterface;
use Windwalker\Environment\Environment;
use Windwalker\Filesystem\FileObject;
use Windwalker\Http\Helper\ResponseHelper;

/**
 * The GithubService class.
 */
class GithubService
{
    protected const CLIENT_ID = '9935f1864afade172e5d';

    protected ?Client $client = null;

    /**
     * GithubService constructor.
     */
    public function __construct(
        protected Environment $environment,
        protected Application $app,
        protected EnvironmentAccessor $environmentAccessor
    ) {
        $this->client = $this->getClient();
    }

    /**
     * tokenFile
     *
     * @return  FileObject
     *
     * @since  __DEPLOY_VERSION__
     */
    public function tokenFile(): FileObject
    {
        $home = $this->environmentAccessor->getUserDir();

        return new FileObject($home . '/.lyra/github-token');
    }

    /**
     * getStoredToken
     *
     * @return  string|null
     *
     * @since  __DEPLOY_VERSION__
     */
    public function getStoredToken(): ?string
    {
        $paths = [
            $this->tokenFile()->getPathname(),
            dirname($this->tokenFile()->getPathname()) . '/.github.token',
        ];

        foreach ($paths as $path) {
            if (is_file($path) && !is_link($path)) {
                $token = trim((string) file_get_contents($path));

                if ($token !== '') {
                    return $token;
                }
            }
        }

        return null;
    }

    /**
     * Save token to the token file with owner-only permission.
     */
    public function storeToken(string $token): void
    {
        $path = $this->tokenFile()->getPathname();
        $dir = dirname($path);

        if (!is_dir($dir) && !mkdir($dir, 0700, true) && !is_dir($dir)) {
            throw new \RuntimeException('Cannot create directory: ' . $dir);
        }

        if (is_link($path)) {
            throw new \RuntimeException('Cannot write the GitHub token to a symlink: ' . $path);
        }

        $oldUmask = umask(0077);

        try {
            $written = file_put_contents($path, $token . "\n");
        } finally {
            umask($oldUmask);
        }

        if ($written === false) {
            throw new \RuntimeException('Cannot write the GitHub token: ' . $path);
        }

        if (PHP_OS_FAMILY !== 'Windows') {
            chmod($path, 0600);
        }
    }

    /**
     * Path of the gh executable, or null when gh is not installed.
     */
    public function findGh(): ?string
    {
        return (new ExecutableFinder())->find('gh');
    }

    /**
     * Whether gh is installed and logged in (optionally with a token via GH_TOKEN).
     */
    public function isGhAuthenticated(?string $token = null): bool
    {
        if ($this->findGh() === null) {
            return false;
        }

        $process = new Process(['gh', 'api', 'user', '--jq', '.login']);

        if ($token !== null) {
            $process->setEnv(['GH_TOKEN' => $token]);
        }

        $process->run();

        return $process->isSuccessful();
    }

    /**
     * Ask user for a token (hidden input). Returns null when empty.
     */
    public function askToken(IOInterface $io): ?string
    {
        if (!$io->isInteractive()) {
            return null;
        }

        $io->writeln('');
        $io->writeln(
            $this->findGh() === null
                ? '<comment>Tip: install GitHub CLI (https://cli.github.com) and run `gh auth login` to skip this.</comment>'
                : '<comment>Tip: run `gh auth login` to authenticate GitHub CLI and skip this.</comment>'
        );
        $io->writeln('<comment>Or enter a GitHub token below.</comment>');

        $question = new Question('GitHub token (needs repo access, saved to ' . $this->tokenFile()->getPathname() . '): ');
        $question->setHiddenFallback(false);

        $token = trim((string) $io->askAndHideAnswer($question));

        if ($token === '') {
            $io->errorStyle()->error('No GitHub token was provided.');

            return null;
        }

        return $token;
    }

    /**
     * Resolve token from env, then the token file.
     */
    public function resolveToken(): ?string
    {
        return getenv('GITHUB_TOKEN') ?: getenv('GH_TOKEN') ?: $this->getStoredToken() ?: null;
    }

    /**
     * Call GitHub REST API (GET) and return decoded JSON.
     *
     * Order: `gh api` -> HTTP with env/stored token -> ask user for a token (and store it when it works).
     * Returns null if the data cannot be fetched.
     */
    public function apiGet(IOInterface $io, string $endpoint): ?array
    {
        $endpoint = ltrim($endpoint, '/');

        if ($this->findGh() !== null) {
            $gh = new Process(['gh', 'api', $endpoint]);
            $gh->run();

            if ($gh->isSuccessful()) {
                $data = json_decode($gh->getOutput(), true);

                if (is_array($data)) {
                    return $data;
                }
            }
        }

        $token = $this->resolveToken();
        $newToken = null;

        while (true) {
            $headers = ['User-Agent' => 'lyra-cli', 'Accept' => 'application/vnd.github+json'];

            if ($token) {
                $headers['Authorization'] = 'Bearer ' . $token;
            }

            $res = (new \GuzzleHttp\Client(['http_errors' => false, 'headers' => $headers]))
                ->get('https://api.github.com/' . $endpoint);

            $data = json_decode((string) $res->getBody(), true);

            if ($res->getStatusCode() === 200 && is_array($data)) {
                if ($newToken !== null) {
                    $this->storeToken($newToken);
                    $io->writeln('<info>Saved</info> GitHub token to ' . $this->tokenFile()->getPathname());
                }

                return $data;
            }

            $io->writeln(
                sprintf(
                    '<comment>GitHub API error (%d): %s</comment>',
                    $res->getStatusCode(),
                    $data['message'] ?? 'Unknown error'
                )
            );

            if (!$io->isInteractive() || !in_array($res->getStatusCode(), [401, 403, 404], true)) {
                return null;
            }

            $newToken = $this->askToken($io);

            if ($newToken === null) {
                return null;
            }

            $token = $newToken;
        }
    }

    /**
     * generateToken
     *
     * @param  IO  $io
     *
     * @return  string
     *
     * @throws  \GuzzleHttp\Exception\GuzzleException
     *
     * @since  __DEPLOY_VERSION__
     */
    public function generateToken(IO $io): string
    {
        $token = $this->deviceAuth($io);

        $this->storeToken($token);

        return $token;
    }

    /**
     * deviceAuth
     *
     * @param  IO  $io
     *
     * @return  string
     *
     * @throws  \GuzzleHttp\Exception\GuzzleException
     * @since  __DEPLOY_VERSION__
     */
    public function deviceAuth(IO $io): string
    {
        $http = new \GuzzleHttp\Client();
        $res = $http->post(
            'https://github.com/login/device/code',
            [
                'body' => json_encode(
                    [
                        'client_id' => static::CLIENT_ID,
                        'scope' => 'repo,write:public_key',
                    ],
                    JSON_THROW_ON_ERROR
                ),
                'headers' => [
                    'Accept' => 'application/json',
                    'Content-Type' => 'application/json',
                ],
            ]
        );

        $data = json_decode((string) $res->getBody(), true, 512, JSON_THROW_ON_ERROR);

        $io->out("Please fill: <info>{$data['user_code']}</info> to github.com.");

        $this->openBrowser($data['verification_uri'], $io);

        $io->out('Now waiting GitHub response...');

        $total = 0;

        while (!$token = $this->accessToken($data['device_code'])) {
            if ($total > 150) {
                throw new \RuntimeException('Please enter code in 150 seconds.');
            }

            $total += 6;
            sleep(6);
        }

        return $token;
    }

    /**
     * checkCode
     *
     * @param  string  $deviceCode
     *
     * @return  string|null
     *
     * @throws  \GuzzleHttp\Exception\GuzzleException
     *
     * @since  __DEPLOY_VERSION__
     */
    protected function accessToken(string $deviceCode): ?string
    {
        $endpoiint = 'https://github.com/login/oauth/access_token';

        $http = new \GuzzleHttp\Client();
        // @see https://docs.github.com/en/free-pro-team@latest/developers/apps/authorizing-oauth-apps#device-flow
        $res = $http->post(
            $endpoiint,
            [
                'body' => json_encode(
                    [
                        'client_id' => static::CLIENT_ID,
                        'device_code' => $deviceCode,
                        'grant_type' => 'urn:ietf:params:oauth:grant-type:device_code',
                    ],
                    JSON_THROW_ON_ERROR
                ),
                'headers' => [
                    'Accept' => 'application/json',
                    'Content-Type' => 'application/json',
                ],
            ]
        );

        if (!ResponseHelper::isSuccess($res->getStatusCode())) {
            return null;
        }

        $data = json_decode((string) $res->getBody(), true, 512, JSON_THROW_ON_ERROR);

        if ($data['access_token'] ?? null) {
            return $data['access_token'];
        }

        return null;
    }

    /**
     * openBrowser
     *
     * @param  string  $url
     * @param  IO      $io
     *
     * @return  void
     */
    public function openBrowser(string $url, IO $io): void
    {
        // Do we connect by SSH?
        if ($this->environmentAccessor->isSshSession()) {
            $io->out("Open <info>{$url}</info> from your local browser.");

            return;
        }

        $io->out("Open <info>{$url}</info> from your local browser.");
        $io->ask('Press [ENTER] to open browser.');

        $cmd = $this->environment::isWindows()
            ? 'explorer'
            : 'open';

        exec(
            sprintf(
                '%s "%s"',
                $cmd,
                $url
            )
        );
    }

    /**
     * login
     *
     * @param  string  $token
     *
     * @return  void
     *
     * @since  __DEPLOY_VERSION__
     */
    public function auth(string $token): void
    {
        $this->client->authenticate($token, null, AuthMethod::CLIENT_ID);
    }

    /**
     * registerSshKey
     *
     * @param  string  $title
     * @param  string  $key
     *
     * @return  array
     *
     * @throws  \Github\Exception\MissingArgumentException
     *
     * @since  __DEPLOY_VERSION__
     */
    public function registerSshKey(string $title, string $key): array
    {
        return $this->client->currentUser()->keys()->create(
            [
                'title' => $title,
                'key' => $key,
            ]
        );
    }

    /**
     * getClient
     *
     * @return  Client
     *
     * @since  __DEPLOY_VERSION__
     */
    public function getClient(): Client
    {
        if ($this->client) {
            return $this->client;
        }

        return $this->client = Client::createWithHttpClient(new \GuzzleHttp\Client());
    }

    /**
     * prepareRepo
     *
     * @param  bool  $sync
     *
     * @return  bool
     *
     * @since  __DEPLOY_VERSION__
     */
    public function prepareRepo(bool $sync = true): bool
    {
        $repoLocalPath = DevtoolsHelper::getLocalPath();

        if (!is_dir($repoLocalPath . '/.git')) {
            $this->app->createProcess(
                'git clone git@github.com:' . DevtoolsHelper::REPO . '.git ' . DevtoolsHelper::TMP_FOLDER
            )
                ->setWorkingDirectory(LYRA_TMP)
                ->run($this->app->getProcessOutputCallback());
        }

        if ($sync) {
            $this->app->createProcess('git checkout master')
                ->setWorkingDirectory($repoLocalPath)
                ->run($this->app->getProcessOutputCallback());

            $this->app->createProcess('git pull origin master')
                ->setWorkingDirectory($repoLocalPath)
                ->run($this->app->getProcessOutputCallback());
        }

        return true;
    }

    /**
     * pushRepo
     *
     * @return  mixed
     *
     * @throws  \Exception
     * @since  __DEPLOY_VERSION__
     */
    public function pushRepo(): void
    {
        $localPath = DevtoolsHelper::getLocalPath();
        $date = new \DateTime();

        $this->runProcessAt('git add --all', $localPath);
        $this->runProcessAt(
            'git commit -am "Update by lyra-cli on: ' . $date->format('Y-m-d H:i:s') . '"',
            $localPath
        );
        $this->runProcessAt('git push', $localPath);
    }

    protected function runProcessAt(string $cmd, string $cwd): int
    {
        return $this->app->createProcess($cmd)
            ->setWorkingDirectory($cwd)
            ->run($this->app->getProcessOutputCallback());
    }
}
