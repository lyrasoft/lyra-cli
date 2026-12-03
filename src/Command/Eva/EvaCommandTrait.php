<?php

declare(strict_types=1);

namespace Lyrasoft\Cli\Command\Eva;

use Lyrasoft\Cli\Application;
use Lyrasoft\Cli\Services\GithubService;
use Symfony\Component\Process\Process;
use Windwalker\Console\IOInterface;

/**
 * Shared helpers of the eva:* commands. The using class must declare `$questionTotal`.
 */
trait EvaCommandTrait
{
    protected const DB_DRIVERS = [
        'pdo_mysql',
        'mysqli',
        'pdo_pgsql',
        'pgsql',
        'pdo_sqlsrv',
        'sqlsrv',
        'pdo_sqlite',
    ];

    protected ?string $ghToken = null;

    protected ?string $projectRoot = null;

    protected bool $devInitDone = false;

    protected int $questionStep = 0;

    protected function skipQuestions(int $count): void
    {
        $this->questionTotal -= $count;
    }

    /** @var string[] */
    protected array $answers = [];

    protected string $bannerTitle = '';

    /** @var array<string, string> */
    protected array $bannerInfo = [];

    /**
     * @param  array<string, string>  $info  label => value
     */
    protected function setBanner(IOInterface $io, string $title, array $info = []): void
    {
        $this->bannerTitle = $title;
        $this->bannerInfo = $info;
        $this->renderBanner($io);
    }

    protected function renderBanner(IOInterface $io): void
    {
        if ($this->bannerTitle === '') {
            return;
        }

        $labelWidth = $this->bannerInfo === [] ? 0 : max(array_map('mb_strlen', array_keys($this->bannerInfo)));

        $io->writeln('');
        $io->writeln('<fg=yellow;options=bold>▌ ' . $this->bannerTitle . '</>');
        $io->writeln('<fg=yellow>' . str_repeat('─', 48) . '</>');

        foreach ($this->bannerInfo as $label => $value) {
            $io->writeln(sprintf(
                '<fg=white>%s</>  <fg=bright-white;options=bold>%s</>',
                str_pad($label, $labelWidth),
                $value
            ));
        }

        $io->writeln('');
    }

    protected function recordAnswer(string $question, string $answer): void
    {
        $this->answers[] = sprintf('  %s %s', trim($question, ' :?'), $answer);
    }

    /**
     * Redraw the screen with the progress bar pinned on top, followed by the answers so far.
     */
    protected function showProgress(IOInterface $io): void
    {
        $total = max($this->questionTotal, 1);
        $step = min(++$this->questionStep, $total);
        $width = 20;
        $filled = (int) round($width * $step / $total);

        if (function_exists('stream_isatty') && stream_isatty(STDOUT)) {
            echo "\033[2J\033[H";
        }

        $this->renderBanner($io);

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

    public function __construct(protected readonly Application $app, protected readonly GithubService $github) {}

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

    /**
     * Build the STARTER_* / EARTH_* variables that preset the Eva/Earth installer prompts.
     *
     * @return  array<string, string>|null
     */
    protected function collectInstallerEnv(IOInterface $io, string $project, string $appName, bool $useDb): ?array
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

    protected function askValue(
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
    protected function runCsFix(string $root, IOInterface $io): void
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

    protected function openPhpStorm(string $root, IOInterface $io, int $timeout = 90): bool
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
    protected function phpStormLaunchCommand(string $root): ?string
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
    protected function globLast(array $patterns): ?string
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
    protected function findInPath(array $names): ?string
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

    protected function postInstall(IOInterface $io, string $root, bool $runMig, bool $runPrepare): int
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

    protected function askYesNo(IOInterface $io, string $option, string $question, bool $default = false): bool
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

    protected function askChoice(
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

    protected function newProcess(array $command): Process
    {
        $process = $this->app->createProcess($command);

        if ($this->ghToken !== null) {
            $process->setEnv(array_merge($process->getEnv(), ['GH_TOKEN' => $this->ghToken]));
        }

        return $process;
    }

    protected function run(array $command, ?string $cwd, IOInterface $io): int
    {
        $process = $this->newProcess($command);

        if ($cwd !== null) {
            $process->setWorkingDirectory($cwd);
        }

        return $this->exec($process, $io);
    }

    protected function exec(Process $process, IOInterface $io): int
    {
        $process = $this->app->runProcess($process, null, $this->app->getProcessOutputCallback($io->getOutput()));

        return $process->getExitCode() ?? 1;
    }
}
