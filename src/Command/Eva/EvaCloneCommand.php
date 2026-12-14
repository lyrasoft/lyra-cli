<?php

declare(strict_types=1);

namespace Lyrasoft\Cli\Command\Eva;

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputOption;
use Windwalker\Console\CommandInterface;
use Windwalker\Console\CommandWrapper;
use Windwalker\Console\IOInterface;

/**
 * Clone an existing Eva/Earth project from GitHub and set up the development environment.
 */
#[CommandWrapper(description: 'Clone an existing Eva/Earth project from GitHub and run `composer env`.')]
class EvaCloneCommand implements CommandInterface
{
    use EvaCommandTrait;

    protected int $questionTotal = 11;

    public function configure(Command $command): void
    {
        $command->addArgument('url', InputArgument::OPTIONAL, 'GitHub URL (https, ssh) or owner/repo.');
        $command->addOption('name', null, InputOption::VALUE_REQUIRED, 'Local directory name (default: repository name).');
        $command->addOption('branch', 'b', InputOption::VALUE_REQUIRED, 'Branch to clone.');
        $command->addOption('salt', null, InputOption::VALUE_REQUIRED, 'Custom secret (empty to auto generate).', '');
        $command->addOption('db', null, InputOption::VALUE_NEGATABLE, 'Use database (skip the prompt).');
        $command->addOption('db-driver', null, InputOption::VALUE_REQUIRED, 'Database driver.');
        $command->addOption('db-host', null, InputOption::VALUE_REQUIRED, 'Database host.');
        $command->addOption('db-name', null, InputOption::VALUE_REQUIRED, 'Database name.');
        $command->addOption('db-user', null, InputOption::VALUE_REQUIRED, 'Database user.');
        $command->addOption('db-password', null, InputOption::VALUE_REQUIRED, 'Database password.');
        $command->addOption('fa-token', null, InputOption::VALUE_REQUIRED, 'FontAwesome Pro token (EARTH_FA_TOKEN).');
        $command->addOption('phpstorm', null, InputOption::VALUE_NEGATABLE, 'Open PhpStorm and run dev:init (skip the prompt).');
        $command->addOption('lang', null, InputOption::VALUE_REQUIRED, 'Agents language for dev:init (zh-TW or en).');
        $command->addOption('mig', null, InputOption::VALUE_NEGATABLE, 'Run `mig:go -fs` after install (skip the prompt).');
        $command->addOption('prepare', null, InputOption::VALUE_NEGATABLE, 'Run `windwalker prepare` after install (skip the prompt).');
        $command->addOption('dir', null, InputOption::VALUE_REQUIRED, 'Parent directory (default: cwd).');
    }

    protected function doExecute(IOInterface $io): int
    {
        $url = trim((string) $io->getArgument('url'));

        if ($url === '' && $io->isInteractive()) {
            $url = trim((string) $io->ask('GitHub URL or owner/repo: '));
        }

        $parsed = $this->parseRepository($url);

        if ($parsed === null) {
            $io->errorStyle()->error('A valid GitHub URL or owner/repo is required.');

            return 1;
        }

        [$cloneUrl, $repo] = $parsed;
        $name = (string) ($io->getOption('name') ?: $repo);
        $parent = (string) ($io->getOption('dir') ?: getcwd());
        $root = rtrim(str_replace('\\', '/', $parent), '/') . '/' . str_replace('\\', '/', $name);

        $repoName = (string) preg_replace('#^.*github\.com[:/]|\.git$#', '', $cloneUrl);

        $this->setBanner($io, sprintf('You are cloning "%s"', $repoName), [
            'Branch' => (string) $io->getOption('branch') ?: '(default)',
            'Target' => $root,
        ]);

        if (file_exists($root)) {
            $io->errorStyle()->error("Directory already exists: $root");

            return 1;
        }

        $detected = $io->getOption('db') === null ? $this->detectDatabase($cloneUrl, (string) $io->getOption('branch')) : null;

        if ($detected) {
            $io->writeln('<comment>Database config detected in .env.dist, skip the "Use database?" question.</comment>');
            $this->skipQuestions(1);
            $useDb = true;
        } else {
            $useDb = $this->askYesNo($io, 'db', 'Use database?', true);
        }

        if ($useDb) {
            $env = $this->collectInstallerEnv($io, $name, '', true);

            if ($env === null) {
                return 1;
            }

            unset($env['STARTER_APP_NAME']);
        } else {
            $this->skipQuestions(5);
            $env = ['STARTER_USE_DATABASE' => 'false'];

            if (($salt = (string) $io->getOption('salt')) !== '') {
                $env['STARTER_APP_SECRET'] = $salt;
            }

            if (($fa = (string) $io->getOption('fa-token')) !== '') {
                $env['EARTH_FA_TOKEN'] = $fa;
            }
        }

        $runDevInit = $this->askYesNo(
            $io,
            'phpstorm',
            'Open the project in PhpStorm and run `dev:init` (cs-fixer, git hook, agents, MCP)?',
            true
        );
        $devLang = 'zh-TW';
        $agentsInstalled = $runDevInit
            && $this->fetchRemoteFile($cloneUrl, (string) $io->getOption('branch'), '.agents/main.instructions.md') !== null;

        if ($runDevInit && $agentsInstalled) {
            $io->writeln('<comment>Agents already installed in the repository, skip the agents language question.</comment>');
            $this->skipQuestions(1);
        } elseif ($runDevInit) {
            $devLang = (string) $this->askChoice(
                $io,
                'lang',
                'Agents language for dev:init?',
                ['zh-TW' => '繁體中文 (zh-TW)', 'en' => 'English (en)'],
                'zh-TW'
            );

            if ($devLang === '') {
                $io->errorStyle()->error('--lang must be zh-TW or en.');

                return 1;
            }
        } else {
            $this->skipQuestions(1);
        }

        $runMig = $useDb && $this->askYesNo($io, 'mig', 'Run `mig:go -fs` after install?', true);

        if ($this->envScriptRunsPrepare($cloneUrl, (string) $io->getOption('branch'))) {
            $io->writeln('<comment>`composer env` already runs prepare, skip the prepare question.</comment>');
            $this->skipQuestions(1);
            $runPrepare = false;
        } else {
            $runPrepare = $this->askYesNo($io, 'prepare', 'Run `windwalker prepare` after install?', true);
        }

        // 1. Clone
        $io->writeln("<info>[1/5] git clone $cloneUrl</info>");
        $clone = ['git', 'clone'];

        if ($branch = (string) $io->getOption('branch')) {
            array_push($clone, '--branch', $branch);
        }

        array_push($clone, $cloneUrl, $name);

        $cloned = $this->run($clone, $parent, $io) === 0 && is_dir($root);

        if (!$cloned) {
            $httpsUrl = 'https://github.com/' . $repoName . '.git';
            $io->writeln("<comment>SSH clone failed, retrying with $httpsUrl</comment>");
            $clone[count($clone) - 2] = $httpsUrl;

            $cloned = $this->run($clone, $parent, $io) === 0 && is_dir($root);
        }

        if (!$cloned) {
            $io->errorStyle()->error('git clone failed.');

            return 1;
        }

        $this->projectRoot = $root;

        // 2. Dependencies
        $io->writeln('<info>[2/5] composer install</info>');

        if ($this->run(['composer', 'install', '--no-interaction'], $root, $io) !== 0) {
            $io->errorStyle()->error('composer install failed.');

            return 1;
        }

        // 3. dev:init
        if ($runDevInit) {
            $io->writeln('<info>[3/5] dev:init</info>');

            if ($this->openPhpStorm($root, $io)) {
                $devInit = [
                    PHP_BINARY, LYRA_ROOT . '/lyra', '--no-interaction', 'dev:init',
                    '--cs-fixer=yes', '--git-hook=yes', '--agents=' . ($agentsInstalled ? 'no' : 'yes'), '--mcp=yes', '--lang=' . $devLang,
                ];

                if ($this->run($devInit, $root, $io) === 0) {
                    $this->devInitDone = true;
                } else {
                    $io->errorStyle()->warning('dev:init failed, continuing.');
                }
            } else {
                $io->errorStyle()->warning('PhpStorm did not open the project, skipping dev:init.');
            }
        } else {
            $io->writeln('[3/5] dev:init skipped.');
        }

        // 4. Environment
        $io->writeln('<info>[4/5] composer env</info>');
        $process = $this->newProcess(['composer', 'env', '--no-interaction']);
        $process->setWorkingDirectory($root);
        $process->setEnv(array_merge($process->getEnv(), $env));

        if ($this->exec($process, $io) !== 0) {
            $io->errorStyle()->error('composer env failed.');

            return 1;
        }

        // 5. Migration & prepare
        $io->writeln('<info>[5/5] Post install</info>');

        if (($code = $this->postInstall($io, $root, $runMig, $runPrepare)) !== 0) {
            return $code;
        }

        $io->style()->success("Project cloned and ready: $root");

        return 0;
    }

    /**
     * Read a file from the remote repository (via gh) before cloning.
     */
    private function fetchRemoteFile(string $cloneUrl, string $branch, string $path): ?string
    {
        if (!preg_match('#github\.com[:/]([^/]+)/(.+?)(?:\.git)?$#', $cloneUrl, $m)) {
            return null;
        }

        $endpoint = sprintf('repos/%s/%s/contents/%s', $m[1], $m[2], $path);

        if ($branch !== '') {
            $endpoint .= '?ref=' . rawurlencode($branch);
        }

        $process = $this->newProcess(['gh', 'api', '-H', 'Accept: application/vnd.github.raw', $endpoint]);

        try {
            $process->run();
        } catch (\Throwable) {
            return null;
        }

        return $process->isSuccessful() ? $process->getOutput() : null;
    }

    private function detectDatabase(string $cloneUrl, string $branch): bool
    {
        $env = $this->fetchRemoteFile($cloneUrl, $branch, '.env.dist');

        return $env !== null && preg_match('/^DATABASE_DRIVER=/m', $env) === 1;
    }

    /**
     * Older projects run `windwalker run prepare` inside the `env` composer script.
     */
    private function envScriptRunsPrepare(string $cloneUrl, string $branch): bool
    {
        $json = $this->fetchRemoteFile($cloneUrl, $branch, 'composer.json');
        $env = $json !== null ? (json_decode($json, true)['scripts']['env'] ?? null) : null;

        if ($env === null) {
            return false;
        }

        return str_contains(json_encode($env), 'prepare');
    }

    /**
     * @return  array{0: string, 1: string}|null  [clone URL, repository name]
     */
    private function parseRepository(string $input): ?array
    {
        if (preg_match('#^([A-Za-z0-9][A-Za-z0-9-]*)/([A-Za-z0-9._-]+)$#', $input, $m)) {
            $owner = $m[1];
            $repo = $m[2];
        } elseif (
            preg_match(
                '#^(?:https?://(?:[^@/]+@)?github\.com/|git@github\.com:|ssh://git@github\.com/)'
                . '([A-Za-z0-9][A-Za-z0-9-]*)/([A-Za-z0-9._-]+?)(?:\.git)?/?$#',
                $input,
                $m
            )
        ) {
            $owner = $m[1];
            $repo = $m[2];
        } else {
            return null;
        }

        $repo = preg_replace('/\.git$/', '', $repo);
        $cloneUrl = "git@github.com:$owner/$repo.git";

        return [$cloneUrl, $repo];
    }
}
