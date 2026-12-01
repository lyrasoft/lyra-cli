<?php

declare(strict_types=1);

use Symfony\Component\Process\Process;

final class CliSmokeTest extends CommandTestCase
{
    public function testRegisteredCommandsExposeHelp(): void
    {
        $list = $this->lyra(['list', '--raw'])->getOutput();
        $hidden = ['_completion', 'pstorm:sniffer'];

        foreach (require dirname(__DIR__) . '/etc/commands.php' as $name => $class) {
            self::assertSame(
                !in_array($name, $hidden, true),
                preg_match('/^' . preg_quote($name, '/') . '\s/m', $list) === 1,
                "$name visibility in list"
            );
            $help = $this->lyra(['help', $name])->getOutput();
            self::assertStringContainsString('Usage:', $help, "$name has help");
            self::assertStringContainsString($name, $help, "$name is named in help");
        }
    }

    public function testGeneratesZshCompletion(): void
    {
        $completion = $this->lyra(['_completion', '-g', '--shell-type=zsh', '--program=lyra'])->getOutput();
        self::assertStringContainsString('compdef ', $completion, 'Generate a zsh completion hook');
        self::assertStringContainsString('"lyra"', $completion, 'Use the requested completion program');
    }

    public function testDevInitReportsItIsNotImplemented(): void
    {
        $init = $this->lyra(['dev:init'], 1);
        self::assertStringContainsString('dev:init is not implemented yet.', $init->getErrorOutput(), 'dev:init explains the failure');
    }

    public function testAutocompleteReportsMissingShell(): void
    {
        $missingShell = $this->lyra(['autocomplete'], 1);
        self::assertStringContainsString('Please specify your shell type', $missingShell->getErrorOutput(), 'Missing SHELL is reported');
        self::assertSame(['.', '..'], scandir($this->directory), 'Smoke commands leave the working directory untouched');
    }

    private function lyra(array $arguments, int $status = 0): Process
    {
        $process = new Process(
            [PHP_BINARY, dirname(__DIR__) . '/lyra', ...$arguments, '--no-interaction', '--no-ansi'],
            $this->directory,
            ['SHELL' => false],
            timeout: 10,
        );
        $process->run();
        self::assertSame($status, $process->getExitCode(), implode(' ', $arguments) . "\n" . $process->getErrorOutput());

        return $process;
    }
}
