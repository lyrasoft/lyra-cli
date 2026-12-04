<?php

declare(strict_types=1);

namespace Lyrasoft\Cli\Command\Eva;

use Lyrasoft\Cli\Application;
use Lyrasoft\Cli\Services\GithubService;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Process\Process;
use Windwalker\Console\CommandInterface;
use Windwalker\Console\CommandWrapper;
use Windwalker\Console\IOInterface;

/**
 * Create a Windwalker Eva/Earth project and publish it to GitHub.
 *
 * @see https://lyrasoft.atlassian.net/wiki/spaces/MEG/pages/494764033/SOP+GitHub+Windwalker+Earth+Eva
 */
#[CommandWrapper(description: 'Create an Eva/Earth project, push it to GitHub and set up the repository.')]
class EvaInitCommand implements CommandInterface
{
    use EvaCommandTrait;

    protected const TEMPLATES = ['eva' => 'lyrasoft/eva (default)', 'earth' => 'lyrasoft/earth'];

    protected const README_REPO = 'lyrasoft/development-tools';

    protected const README_PATH = 'Windwalker-Project/README.md';

    protected const DEFAULT_BRANCH = 'staging';

    protected const TEAM_SLUG = 'engineer';

    protected int $questionTotal = 16;

    public function configure(Command $command): void
    {
        $command->addArgument('project', InputArgument::OPTIONAL, 'Project (and repository) name.');
        $command->addOption('template', 't', InputOption::VALUE_REQUIRED, 'eva or earth.');
        $command->addOption('ver', null, InputOption::VALUE_REQUIRED, 'Package version for create-project (e.g. dev-master).');
        $command->addOption('org', null, InputOption::VALUE_REQUIRED, 'GitHub organization.', 'lyrasoft');
        $command->addOption('title', null, InputOption::VALUE_REQUIRED, 'Website name (App Name and checklist issue).');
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
        $command->addOption('public', null, InputOption::VALUE_NONE, 'Create a public repository (default private).');
        $command->addOption('github', null, InputOption::VALUE_NEGATABLE, 'Create the GitHub repository and push (skip the prompt).');
        $command->addOption('repo', null, InputOption::VALUE_REQUIRED, 'GitHub repository name (default: project name).');
        $command->addOption('checklist', null, InputOption::VALUE_NEGATABLE, 'Create and pin the checklist issue (skip the prompt).');
        $command->addOption(
            'token',
            null,
            InputOption::VALUE_REQUIRED,
            'GitHub token used when gh is not logged in (also GH_TOKEN, GITHUB_TOKEN, ~/.lyra/github-token).'
        );
        $command->addOption('dir', null, InputOption::VALUE_REQUIRED, 'Parent directory (default: cwd).');
    }

    protected function doExecute(IOInterface $io): int
    {
        $project = $this->askValue($io, 'project', 'Project name (e.g. daidai): ');

        if ($project === null || !preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]*$/', $project)) {
            $io->errorStyle()->error('A valid project name is required.');

            return 1;
        }

        $parent = (string) ($io->getOption('dir') ?: getcwd());
        $root = $parent . DIRECTORY_SEPARATOR . $project;

        $this->setBanner($io, sprintf('You are creating a new project "%s"', $project), [
            'Project' => $project,
            'Target' => $root,
        ]);

        if (file_exists($root)) {
            $io->errorStyle()->error("Directory already exists: $root");

            return 1;
        }

        $defaultTitle = ucfirst(preg_replace_callback(
            '/[._-]+([A-Za-z0-9])/',
            static fn(array $m) => strtoupper($m[1]),
            $project
        ));
        $title = (string) $this->askValue(
            $io,
            'title',
            "App Name (PascalCase) [$defaultTitle]: ",
            $defaultTitle
        );

        $template = $this->askChoice($io, 'template', 'Project template? [eva]', self::TEMPLATES, 'eva');

        if ($template === null) {
            $io->errorStyle()->error('Template must be eva or earth.');

            return 1;
        }

        $org = (string) $io->getOption('org');
        $createGithub = $this->askYesNo($io, 'github', 'Create the GitHub repository automatically?', true);
        $skipGithub = !$createGithub;
        $repoName = $project;

        if ($skipGithub) {
            $this->skipQuestions(2);
        }

        if (!$skipGithub) {
            $repoName = (string) $this->askValue($io, 'repo', "GitHub repository name $org/[$project]: ", $project);

            if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]*$/', $repoName)) {
                $io->errorStyle()->error('A valid repository name is required.');

                return 1;
            }

            if (!$this->ensureGithubAuth($io)) {
                return 1;
            }

            if ($this->repoExists("$org/$repoName")) {
                $io->errorStyle()->error("GitHub repository $org/$repoName already exists.");

                return 1;
            }
        }

        $useDb = $this->askYesNo($io, 'db', 'Use database?', true);
        $installerEnv = $this->collectInstallerEnv($io, $project, $title, $useDb);

        if ($installerEnv === null) {
            return 1;
        }

        $private = !$io->getOption('public');
        $runChecklist = !$skipGithub && $this->askYesNo(
            $io,
            'checklist',
            sprintf('Create the checklist issue "[%s] %s"?', $title, self::CHECKLIST_TITLE),
            true
        );

        // Ask everything up front, then run unattended
        $runDevInit = $this->askYesNo($io, 'phpstorm', 'Open the project in PhpStorm and run `dev:init` (cs-fixer, git hook, agents, MCP)?', true);
        $devLang = 'zh-TW';

        if (!$runDevInit) {
            $this->skipQuestions(1);
        }

        if ($runDevInit) {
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
        }

        $runMig = $useDb && $this->askYesNo($io, 'mig', 'Run `mig:go -fs` after install?', true);
        $runPrepare = $this->askYesNo($io, 'prepare', 'Run `windwalker prepare` after install?', true);

        // 1. Create project
        $ver = trim((string) $io->getOption('ver'));
        $createArgs = ['composer', 'create-project', '--no-interaction', "lyrasoft/$template", $project];

        if ($ver !== '') {
            $createArgs[] = $ver;

            if (str_starts_with($ver, 'dev-') || str_ends_with($ver, '-dev')) {
                $createArgs[] = '--stability=dev';
            }
        }

        $io->writeln('<info>[1/9] ' . implode(' ', array_slice($createArgs, 1)) . '</info>');
        $process = $this->newProcess($createArgs);
        $process->setWorkingDirectory($parent);
        $process->setEnv(array_merge($process->getEnv(), $installerEnv));

        if ($this->exec($process, $io) !== 0 || !is_dir($root)) {
            $io->errorStyle()->error('composer create-project failed.');

            return 1;
        }

        $this->projectRoot = $root;

        // 2. README
        $io->writeln('<info>[2/9] Replace README.md</info>');
        $this->replaceReadme($root, $io);

        // 3. Timezone (earth only)
        if ($template === 'earth') {
            $io->writeln('<info>[3/9] Set timezone to Asia/Taipei</info>');
            $this->setEarthTimezone($root, $io);
        } else {
            $io->writeln('[3/9] Eva already uses Asia/Taipei, skipped.');
        }

        // 4. .gitignore
        $io->writeln('<info>[4/9] Track composer.lock / yarn.lock</info>');
        $this->trackLockFiles($root);

        // 5. Git
        $io->writeln('<info>[5/9] git init, dev:init & first commit</info>');

        if ($this->run(['git', 'init', '-b', self::DEFAULT_BRANCH], $root, $io) !== 0) {
            $io->errorStyle()->error('git init failed.');

            return 1;
        }

        if ($runDevInit) {
            if ($this->openPhpStorm($root, $io)) {
                // Runs after git init so the pre-commit hook can be registered
                $devInit = [
                    PHP_BINARY, LYRA_ROOT . '/lyra', '--no-interaction', 'dev:init',
                    '--cs-fixer=yes', '--git-hook=yes', '--agents=yes', '--mcp=yes', '--lang=' . $devLang,
                ];

                if ($this->run($devInit, $root, $io) === 0) {
                    $this->devInitDone = true;
                } else {
                    $io->errorStyle()->warning('dev:init failed, continuing.');
                }
            } else {
                $io->errorStyle()->warning('PhpStorm did not open the project, skipping dev:init.');
            }
        }

        $this->runCsFix($root, $io);

        $git = [
            ['git', 'add', '--all'],
            ['git', 'commit', '--no-verify', '-m', 'First commit'],
        ];

        foreach ($git as $cmd) {
            if ($this->run($cmd, $root, $io) !== 0) {
                $io->errorStyle()->error('Git command failed: ' . implode(' ', $cmd));

                return 1;
            }
        }

        if ($skipGithub) {
            if (($code = $this->postInstall($io, $root, $runMig, $runPrepare)) !== 0) {
                return $code;
            }

            $io->style()->success("Project created at $root (GitHub steps skipped).");

            return 0;
        }

        // 6. GitHub repo + push
        $io->writeln('<info>[6/9] Create GitHub repository and push</info>');
        $full = "$org/$repoName";
        $create = [
            'gh', 'repo', 'create', $full,
            $private ? '--private' : '--public',
        ];
        $sshUrl = "git@github.com:$full.git";

        // Use an SSH remote instead of gh's default protocol.
        if (
            $this->run($create, $root, $io) !== 0
            || $this->run(['git', 'remote', 'add', 'origin', $sshUrl], $root, $io) !== 0
            || $this->run(['git', 'push', '-u', 'origin', self::DEFAULT_BRANCH], $root, $io) !== 0
        ) {
            $io->errorStyle()->error('Cannot create GitHub repository.');

            return 1;
        }

        // 7. Default branch
        $io->writeln('<info>[7/9] Set default branch to ' . self::DEFAULT_BRANCH . '</info>');
        $this->run(['gh', 'repo', 'edit', $full, '--default-branch', self::DEFAULT_BRANCH], $root, $io);

        // 8. Team permission
        $io->writeln('<info>[8/9] Add team ' . $org . '/' . self::TEAM_SLUG . ' as admin</info>');
        $this->run(
            [
                'gh', 'api', '-X', 'PUT',
                sprintf('orgs/%s/teams/%s/repos/%s', $org, self::TEAM_SLUG, $full),
                '-f', 'permission=admin',
            ],
            $root,
            $io
        );

        // 9. Checklist issue
        if ($runChecklist) {
            $io->writeln('<info>[9/9] Create and pin checklist issue</info>');
            $this->createChecklistIssue($full, $title, $root, $io);
        } else {
            $io->writeln('[9/9] Checklist issue skipped.');
        }

        // The first commit is already pushed, now run the local setup
        $code = $this->postInstall($io, $root, $runMig, $runPrepare);

        // yarn.lock is generated at the very end, so it must be committed and pushed afterwards
        $this->commitLockFiles($root, $io);

        if ($code !== 0) {
            $io->errorStyle()->warning('The repository is ready, but the local setup failed. Fix it and run the commands manually.');

            return $code;
        }

        $io->style()->success("Project $full is ready: $root");
        $io->newLine();
        $io->writeln('Manual steps remaining:');
        $io->writeln("  - Slack (#notice-github), run twice: /github subscribe $full reviews comments branches commits:all");
        $io->writeln('  - FontAwesome Pro setup if needed');
        $io->writeln('  - Portal setup: https://lyrasoft.atlassian.net/wiki/spaces/MEG/pages/142966792/SOP+Portal');

        return 0;
    }

    protected function replaceReadme(string $root, IOInterface $io): void
    {
        $process = $this->newProcess([
            'gh', 'api',
            '-H', 'Accept: application/vnd.github.raw',
            sprintf('repos/%s/contents/%s', self::README_REPO, self::README_PATH),
        ]);
        $process->run();

        if (!$process->isSuccessful() || trim($process->getOutput()) === '') {
            $io->writeln('<comment>Cannot download README template, please replace README.md manually.</comment>');

            return;
        }

        file_put_contents($root . '/README.md', $process->getOutput());
        $io->writeln('Remember to fill planning docs, cloud folders, repo name and notes in README.md.');
    }

    protected function setEarthTimezone(string $root, IOInterface $io): void
    {
        $file = $root . '/etc/conf/app.php';
        $code = is_file($file) ? file_get_contents($file) : false;

        if ($code === false) {
            $io->writeln('<comment>etc/conf/app.php not found, please set timezone manually.</comment>');

            return;
        }

        $new = preg_replace('/([\'"]timezone[\'"]\s*=>\s*)([\'"])UTC\2/', '$1\'Asia/Taipei\'', $code, 1, $count);

        if ($count === 0) {
            $io->writeln('<comment>Timezone setting not found, please set Asia/Taipei manually.</comment>');

            return;
        }

        file_put_contents($file, $new);
    }

    protected function trackLockFiles(string $root): void
    {
        $file = $root . '/.gitignore';

        if (!is_file($file)) {
            return;
        }

        $lines = preg_split('/\R/', (string) file_get_contents($file));
        $lines = array_filter(
            $lines,
            static fn(string $line) => !in_array(trim($line), ['composer.lock', 'yarn.lock'], true)
        );

        file_put_contents($file, implode("\n", $lines));
    }

    protected const CHECKLIST_TITLE = '網站開發工作進度與檢核表';

    protected const CHECKLIST_SOURCE = 'repos/lyrasoft/development-tools/contents/Windwalker-Project/project-checklist.md';

    protected function createChecklistIssue(string $full, string $title, string $root, IOInterface $io): void
    {
        $fetch = $this->newProcess([
            'gh', 'api', '-H', 'Accept: application/vnd.github.raw', self::CHECKLIST_SOURCE,
        ]);
        $fetch->run();
        $content = $fetch->isSuccessful() ? $fetch->getOutput() : '';

        if (trim($content) === '') {
            $io->writeln('<comment>Cannot fetch the remote checklist, skip issue.</comment>');

            return;
        }

        $body = sys_get_temp_dir() . '/eva-checklist-' . uniqid() . '.md';
        file_put_contents($body, $content);

        $process = $this->newProcess([
            'gh', 'issue', 'create',
            '--repo', $full,
            '--title', "[$title] " . self::CHECKLIST_TITLE,
            '--body-file', $body,
        ]);
        $process->setWorkingDirectory($root);

        $code = $this->exec($process, $io);
        @unlink($body);

        if ($code !== 0) {
            $io->writeln('<comment>Cannot create the checklist issue.</comment>');

            return;
        }

        $url = trim($process->getOutput());

        if ($url !== '') {
            $this->run(['gh', 'issue', 'pin', $url, '--repo', $full], $root, $io);
        }
    }

    protected function commitLockFiles(string $root, IOInterface $io): void
    {
        $files = array_values(array_filter(
            ['yarn.lock', 'composer.lock'],
            static fn(string $file) => is_file($root . '/' . $file)
        ));

        if ($files === []) {
            return;
        }

        $status = $this->newProcess(['git', 'status', '--porcelain', '--', ...$files]);
        $status->setWorkingDirectory($root);
        $status->run();

        if (trim($status->getOutput()) === '') {
            return;
        }

        $io->writeln('<info>Commit and push lock files</info>');

        if (
            $this->run(['git', 'add', '--', ...$files], $root, $io) !== 0
            || $this->run(['git', 'commit', '--no-verify', '-m', 'Add lock files'], $root, $io) !== 0
            || $this->run(['git', 'push'], $root, $io) !== 0
        ) {
            $io->errorStyle()->warning('Cannot commit/push lock files. Please do it manually.');
        }
    }

    protected function repoExists(string $full): bool
    {
        $process = $this->newProcess(['gh', 'repo', 'view', $full, '--json', 'name']);
        $process->run();

        return $process->isSuccessful();
    }

    /**
     * Use the logged-in gh, otherwise fall back to a token (option, env, cache files or prompt).
     */
    protected function ensureGithubAuth(IOInterface $io): bool
    {
        if ($this->isGhAuthenticated()) {
            return true;
        }

        $io->writeln('<comment>GitHub CLI is not logged in, trying a token.</comment>');

        $candidates = [
            $io->getOption('token'),
            getenv('GH_TOKEN') ?: null,
            getenv('GITHUB_TOKEN') ?: null,
            $this->github->getStoredToken(),
        ];

        foreach (array_filter($candidates) as $token) {
            $this->ghToken = (string) $token;

            if ($this->isGhAuthenticated()) {
                return true;
            }
        }

        $this->ghToken = null;

        if (!$io->isInteractive()) {
            $io->errorStyle()->error('No valid GitHub token. Use `gh auth login`, --token or GITHUB_TOKEN.');

            return false;
        }

        $this->ghToken = $this->github->askToken($io);

        if ($this->ghToken === null || !$this->isGhAuthenticated()) {
            $this->ghToken = null;
            $io->errorStyle()->error('The GitHub token is empty or invalid.');

            return false;
        }

        return true;
    }

    protected function isGhAuthenticated(): bool
    {
        return $this->github->isGhAuthenticated($this->ghToken);
    }

}
