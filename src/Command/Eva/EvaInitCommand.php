<?php

declare(strict_types=1);

namespace Lyrasoft\Cli\Command\Eva;

use Lyrasoft\Cli\Application;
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
    private const TEMPLATES = ['eva' => 'lyrasoft/eva (default)', 'earth' => 'lyrasoft/earth'];

    private const DB_DRIVERS = [
        'pdo_mysql',
        'mysqli',
        'pdo_pgsql',
        'pgsql',
        'pdo_sqlsrv',
        'sqlsrv',
        'pdo_sqlite',
    ];

    private const README_REPO = 'lyrasoft/development-tools';

    private const README_PATH = 'Windwalker-Project/README.md';

    private const DEFAULT_BRANCH = 'staging';

    private const TEAM_SLUG = 'engineer';

    private ?string $ghToken = null;

    private ?string $projectRoot = null;

    private bool $devInitDone = false;

    private int $questionTotal = 16;

    private int $questionStep = 0;

    private function skipQuestions(int $count): void
    {
        $this->questionTotal -= $count;
    }

    /** @var string[] */
    private array $answers = [];

    private function recordAnswer(string $question, string $answer): void
    {
        $this->answers[] = sprintf('  %s %s', trim($question, ' :?'), $answer);
    }

    /**
     * Redraw the screen with the progress bar pinned on top, followed by the answers so far.
     */
    private function showProgress(IOInterface $io): void
    {
        $total = max($this->questionTotal, 1);
        $step = min(++$this->questionStep, $total);
        $width = 20;
        $filled = (int) round($width * $step / $total);

        if (function_exists('stream_isatty') && stream_isatty(STDOUT)) {
            echo "\033[2J\033[H";
        }

        $io->writeln(sprintf(
            '<comment>[%s%s] %d%% (%d/%d)</comment>',
            str_repeat('█', $filled),
            str_repeat('░', $width - $filled),
            (int) round(100 * $step / $total),
            $step,
            $total
        ));

        foreach ($this->answers as $line) {
            $io->writeln('<info>' . $line . '</info>');
        }

        $io->writeln('');
    }

    public function __construct(private readonly Application $app) {}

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
            'GitHub token used when gh is not logged in (also GH_TOKEN, GITHUB_TOKEN, ~/.lyra/.github.token).'
        );
        $command->addOption('dir', null, InputOption::VALUE_REQUIRED, 'Parent directory (default: cwd).');
    }

    public function execute(IOInterface $io): int
    {
        $code = $this->doExecute($io);

        if ($this->projectRoot !== null && !$this->devInitDone) {
            $io->newLine();
            $io->writeln('<comment>dev:init has not been run for this project.</comment>');
            $io->writeln('<comment>Please open the project in PhpStorm, then run in its terminal:</comment>');
            $io->writeln('  cd ' . $this->projectRoot);
            $io->writeln('  lyra dev:init');
        }

        return $code;
    }

    private function doExecute(IOInterface $io): int
    {
        $project = $this->askValue($io, 'project', 'Project name (e.g. daidai): ');

        if ($project === null || !preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]*$/', $project)) {
            $io->errorStyle()->error('A valid project name is required.');

            return 1;
        }

        $parent = (string) ($io->getOption('dir') ?: getcwd());
        $root = $parent . DIRECTORY_SEPARATOR . $project;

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
            "Website name (App Name and checklist issue) [$defaultTitle]: ",
            $defaultTitle
        );

        $template = $this->askChoice($io, 'template', 'Project template?', self::TEMPLATES, 'eva');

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
            $repoName = (string) $this->askValue($io, 'repo', "GitHub repository name ($org/...) [$project]: ", $project);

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
            '--source', '.',
            '--remote', 'origin',
            '--push',
        ];

        if ($this->run($create, $root, $io) !== 0) {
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
        if (($code = $this->postInstall($io, $root, $runMig, $runPrepare)) !== 0) {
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

    /**
     * Build the STARTER_* / EARTH_* variables that preset the Eva/Earth installer prompts.
     *
     * @return  array<string, string>|null
     */
    private function collectInstallerEnv(IOInterface $io, string $project, string $appName, bool $useDb): ?array
    {
        $env = ['STARTER_APP_NAME' => $appName];

        $secret = (string) $io->getOption('salt');

        if ($secret !== '') {
            $env['STARTER_APP_SECRET'] = $secret;
        }

        $faToken = (string) $io->getOption('fa-token');

        if ($faToken !== '') {
            $env['EARTH_FA_TOKEN'] = $faToken;
        }

        if (!$useDb) {
            $this->skipQuestions(6);
            $env['STARTER_USE_DATABASE'] = 'false';

            return $env;
        }

        $drivers = array_combine(self::DB_DRIVERS, self::DB_DRIVERS);
        $driver = $this->askChoice($io, 'db-driver', 'Database driver?', $drivers, 'pdo_mysql');

        if ($driver === null) {
            $io->errorStyle()->error('Unknown database driver.');

            return null;
        }

        $env['STARTER_USE_DATABASE'] = 'true';
        $env['STARTER_DATABASE_DRIVER'] = $driver;
        $env['STARTER_DATABASE_HOST'] = (string) $this->askValue($io, 'db-host', 'Database host [localhost]: ', 'localhost');
        $env['STARTER_DATABASE_NAME'] = (string) $this->askValue($io, 'db-name', "Database name [$project]: ", $project);
        $env['STARTER_DATABASE_USER'] = (string) $this->askValue($io, 'db-user', 'Database user [root]: ', 'root');
        $env['STARTER_DATABASE_PASSWORD'] = (string) $this->askValue($io, 'db-password', 'Database password: ', '', true);

        return $env;
    }

    private function replaceReadme(string $root, IOInterface $io): void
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

    private function setEarthTimezone(string $root, IOInterface $io): void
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

    private function trackLockFiles(string $root): void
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

    private const CHECKLIST_TITLE = '網站開發工作進度與檢核表';

    private const CHECKLIST_SOURCE = 'repos/lyrasoft/development-tools/contents/Windwalker-Project/project-checklist.md';

    private function createChecklistIssue(string $full, string $title, string $root, IOInterface $io): void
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

    private function askValue(
        IOInterface $io,
        string $option,
        string $question,
        ?string $default = null,
        bool $hidden = false
    ): ?string {
        $value = $option === 'project' ? $io->getArgument('project') : $io->getOption($option);

        if (is_string($value) && $value !== '') {
            $this->questionStep++;

            return $value;
        }

        if (!$io->isInteractive()) {
            return $default;
        }

        $this->showProgress($io);
        $answer = $hidden
            ? (string) $io->askAndHideAnswer($question)
            : (string) $io->ask($question);

        $final = $answer !== '' ? $answer : $default;
        $this->recordAnswer($question, $hidden ? '********' : (string) $final);

        return $final;
    }

    /**
     * Launch PhpStorm and block until it has opened the project (it creates the .idea directory).
     */
    private function runCsFix(string $root, IOInterface $io): void
    {
        $binary = $root . '/vendor/bin/php-cs-fixer';

        if (!is_file($binary)) {
            $io->writeln('php-cs-fixer is not installed, skipped cs-fix.');

            return;
        }

        $io->writeln('<info>Run php-cs-fixer before the first commit</info>');

        if ($this->run([PHP_BINARY, $binary, 'fix', '--no-interaction'], $root, $io) === 0) {
            return;
        }

        $io->errorStyle()->warning('php-cs-fixer failed, continuing.');
    }

    private function openPhpStorm(string $root, IOInterface $io, int $timeout = 90): bool
    {
        $command = $this->phpStormLaunchCommand($root);

        if ($command === null) {
            $io->writeln('<comment>PhpStorm executable not found, please open the project manually.</comment>');

            return false;
        }

        for ($i = 5; $i >= 1; $i--) {
            $io->write(sprintf("\r<comment>PhpStorm will open in %d second(s)...</comment> ", $i));
            sleep(1);
        }

        $io->writeln('');
        $io->writeln('<info>Opening the project in PhpStorm</info>');

        $process = Process::fromShellCommandline($command);
        $process->setTimeout(60);
        $process->run();

        if (!$process->isSuccessful()) {
            $io->writeln('<comment>Cannot launch PhpStorm, please open the project manually.</comment>');

            return false;
        }

        $marker = $root . '/.idea';
        $io->writeln('<info>Waiting for PhpStorm to open the project...</info>');

        for ($waited = 0; $waited < $timeout; $waited += 2) {
            $io->writeln("<info>Waiting for .idea directory to appear ($waited/$timeout seconds)...</info>");
            $io->writeln(is_dir($marker) ? '<info>.idea directory found.</info>' : '<comment>.idea directory not found yet.</comment>');
            if (is_dir($marker)) {
                // Give the IDE time to finish indexing basics before dev:init
                sleep(3);

                return true;
            }

            sleep(2);
        }

        return false;
    }

    /**
     * Search the PhpStorm launcher on Windows / macOS / Linux and build a detached launch command line.
     */
    private function phpStormLaunchCommand(string $root): ?string
    {
        $dir = escapeshellarg($root);

        if (PHP_OS_FAMILY === 'Windows') {
            $local = getenv('LOCALAPPDATA') ?: '';
            $patterns = [
                $local . '/Programs/PhpStorm*/bin/phpstorm64.exe',
                $local . '/JetBrains/Toolbox/apps/PhpStorm/ch-*/*/bin/phpstorm64.exe',
                (getenv('ProgramFiles') ?: 'C:/Program Files') . '/JetBrains/PhpStorm*/bin/phpstorm64.exe',
                $local . '/JetBrains/Toolbox/scripts/phpstorm.cmd',
            ];

            $exe = $this->globLast($patterns) ?? $this->findInPath(['phpstorm64.exe', 'phpstorm.cmd', 'phpstorm.bat']);

            return $exe === null
                ? null
                : sprintf('start "" "%s" "%s"', str_replace('/', '\\', $exe), str_replace('/', '\\', $root));
        }

        if (PHP_OS_FAMILY === 'Darwin') {
            $home = getenv('HOME') ?: '';
            $app = $this->globLast(['/Applications/PhpStorm*.app', $home . '/Applications/PhpStorm*.app']);

            return $app === null
                ? ($this->findInPath(['phpstorm']) !== null ? 'phpstorm ' . $dir : null)
                : sprintf('open -a %s %s', escapeshellarg($app), $dir);
        }

        $home = getenv('HOME') ?: '';
        $exe = $this->findInPath(['phpstorm', 'phpstorm.sh'])
            ?? $this->globLast([
                $home . '/.local/share/JetBrains/Toolbox/scripts/phpstorm',
                '/opt/phpstorm*/bin/phpstorm.sh',
                '/snap/bin/phpstorm',
            ]);

        return $exe === null ? null : sprintf('nohup %s %s >/dev/null 2>&1 &', escapeshellarg($exe), $dir);
    }

    /**
     * @param  string[]  $patterns
     */
    private function globLast(array $patterns): ?string
    {
        foreach ($patterns as $pattern) {
            $matches = glob($pattern) ?: [];

            if ($matches !== []) {
                sort($matches);

                return end($matches);
            }
        }

        return null;
    }

    /**
     * @param  string[]  $names
     */
    private function findInPath(array $names): ?string
    {
        foreach (explode(PATH_SEPARATOR, (string) getenv('PATH')) as $path) {
            foreach ($names as $name) {
                $file = rtrim($path, '/\\') . DIRECTORY_SEPARATOR . $name;

                if ($path !== '' && is_file($file)) {
                    return $file;
                }
            }
        }

        return null;
    }

    private function postInstall(IOInterface $io, string $root, bool $runMig, bool $runPrepare): int
    {
        if ($runMig) {
            $io->writeln('<info>php windwalker mig:go -fs</info>');

            if ($this->run(['php', 'windwalker', 'mig:go', '-fs'], $root, $io) !== 0) {
                $io->errorStyle()->error('mig:go failed.');

                return 1;
            }
        }

        if ($runPrepare) {
            $io->writeln('<info>php windwalker prepare</info>');

            if ($this->run(['php', 'windwalker', 'prepare'], $root, $io) !== 0) {
                $io->errorStyle()->error('windwalker prepare failed.');

                return 1;
            }
        }

        return 0;
    }

    private function askYesNo(IOInterface $io, string $option, string $question, bool $default = false): bool
    {
        $value = $io->getOption($option);

        if ($value !== null) {
            $this->questionStep++;

            return (bool) $value;
        }

        if (!$io->isInteractive()) {
            return $default;
        }

        $this->showProgress($io);
        $answer = strtolower(trim((string) $io->ask($question . ($default ? ' [Y/n]: ' : ' [y/N]: '))));
        $result = $answer === '' ? $default : in_array($answer, ['y', 'yes'], true);
        $this->recordAnswer($question, $result ? 'Yes' : 'No');

        return $result;
    }

    private function repoExists(string $full): bool
    {
        $process = $this->newProcess(['gh', 'repo', 'view', $full, '--json', 'name']);
        $process->run();

        return $process->isSuccessful();
    }

    private function askChoice(
        IOInterface $io,
        string $option,
        string $question,
        array $choices,
        string $default
    ): ?string {
        $value = $io->getOption($option);

        if (!is_string($value) || $value === '') {
            if ($io->isInteractive()) {
                $this->showProgress($io);
                $value = $io->askSelect($question, $choices, $default);
                $this->recordAnswer($question, (string) $value);
            } else {
                $value = $default;
            }
        } else {
            $this->questionStep++;
        }

        return isset($choices[$value]) ? $value : null;
    }

    /**
     * Use the logged-in gh, otherwise fall back to a token (option, env, cache files or prompt).
     */
    private function ensureGithubAuth(IOInterface $io): bool
    {
        if ($this->isGhAuthenticated()) {
            return true;
        }

        $io->writeln('<comment>GitHub CLI is not logged in, trying a token.</comment>');

        $candidates = [
            $io->getOption('token'),
            getenv('GH_TOKEN') ?: null,
            getenv('GITHUB_TOKEN') ?: null,
            $this->readTokenFile('.github.token'),
            $this->readTokenFile('github-token'),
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

        $this->ghToken = trim((string) $io->askAndHideAnswer('GitHub token: '));

        if ($this->ghToken === '' || !$this->isGhAuthenticated()) {
            $this->ghToken = null;
            $io->errorStyle()->error('The GitHub token is empty or invalid.');

            return false;
        }

        return true;
    }

    private function isGhAuthenticated(): bool
    {
        $process = $this->newProcess(['gh', 'api', 'user', '--jq', '.login']);
        $process->run();

        return $process->isSuccessful();
    }

    private function readTokenFile(string $name): ?string
    {
        $home = getenv('HOME') ?: getenv('USERPROFILE');
        $path = $home ? rtrim($home, '/\\') . '/.lyra/' . $name : null;

        if ($path === null || !is_file($path)) {
            return null;
        }

        $token = trim((string) file_get_contents($path));

        return $token !== '' ? $token : null;
    }

    private function newProcess(array $command): Process
    {
        $process = $this->app->createProcess($command);

        if ($this->ghToken !== null) {
            $process->setEnv(array_merge($process->getEnv(), ['GH_TOKEN' => $this->ghToken]));
        }

        return $process;
    }

    private function run(array $command, ?string $cwd, IOInterface $io): int
    {
        $process = $this->newProcess($command);

        if ($cwd !== null) {
            $process->setWorkingDirectory($cwd);
        }

        return $this->exec($process, $io);
    }

    private function exec(Process $process, IOInterface $io): int
    {
        $process = $this->app->runProcess($process, null, $this->app->getProcessOutputCallback($io->getOutput()));

        return $process->getExitCode() ?? 1;
    }
}
