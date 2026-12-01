<?php

declare(strict_types=1);

use Lyrasoft\Cli\Application;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Tester\ApplicationTester;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

abstract class CommandTestCase extends TestCase
{
    protected string $directory;
    protected Filesystem $filesystem;
    private string $originalDirectory;

    protected function setUp(): void
    {
        $this->originalDirectory = getcwd();
        $this->directory = sys_get_temp_dir() . '/lyra-test-' . bin2hex(random_bytes(8));
        $this->filesystem = new Filesystem();
        $this->filesystem->mkdir($this->directory, 0700);
        chdir($this->directory);
    }

    protected function tearDown(): void
    {
        chdir($this->originalDirectory);
        $this->filesystem->remove($this->directory);
    }

    protected function runTestCommand(Application $app, string $name, array $arguments, int $status = 0): string
    {
        $app->setAutoExit(false);
        $tester = new ApplicationTester($app);
        $actual = $tester->run(['command' => $name, '--no-interaction' => true] + $arguments, ['decorated' => false]);
        $output = $tester->getDisplay(true);
        self::assertSame($status, $actual, "$name exit status\n$output");

        return $output;
    }
}

final class RecordingApplication extends Application
{
    public array $processes = [];
    public array $commands = [];
    public array $clipboard = [];
    public ?string $failingProcess = null;
    public int $processExitCode = 0;

    public function runProcess(
        string|array|Process $process,
        mixed $input = null,
        bool|callable|OutputInterface $output = true,
    ): Process {
        $this->processes[] = $process;

        if ($process === $this->failingProcess) {
            throw new RuntimeException('Simulated process failure.');
        }

        return new class ($this->processExitCode) extends Process {
            public function __construct(private readonly int $code)
            {
                parent::__construct([PHP_BINARY]);
            }

            public function getExitCode(): ?int
            {
                return $this->code;
            }
        };
    }

    public function runCommand(string $name, array $args, ?OutputInterface $output = null): int
    {
        $this->commands[] = [$name, $args];

        return 0;
    }

    public function copyFile(string $file): Process
    {
        $this->clipboard[] = ['file', $file];

        return new Process([PHP_BINARY]);
    }

    public function copyText(string $file): Process
    {
        $this->clipboard[] = ['text', $file];

        return new Process([PHP_BINARY]);
    }
}
