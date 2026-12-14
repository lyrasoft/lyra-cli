<?php

declare(strict_types=1);

use Windwalker\DI\Container;

final class LocalCommandsTest extends CommandTestCase
{
    private RecordingApplication $app;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app = new RecordingApplication(new Container());
        $this->app->boot();
        $this->app->registerCommands(require dirname(__DIR__) . '/etc/commands.php');
    }

    public function testPrUsesDefaultRemoteAndBranch(): void
    {
        $output = $this->runTestCommand($this->app, 'pr', ['pr' => '42', '--remote' => 'lyra']);
        self::assertStringContainsString('from remote: lyra as branch: pr-42', $output, 'PR defaults');
        self::assertSame(['git status', 'git fetch lyra refs/pull/42/head:pr-42'], $this->app->processes, 'Default fetch');
    }

    public function testPrChecksOutTheRequestedBranch(): void
    {
        $this->runTestCommand($this->app, 'pr', ['pr' => '42', 'branch' => 'review', '--remote' => 'upstream', '-c' => true]);
        self::assertSame(
            ['git status', 'git fetch upstream refs/pull/42/head:review', 'git checkout review'],
            $this->app->processes,
            'Fetch and check out the requested branch'
        );
    }

    public function testPrDoesNotCheckOutAfterProcessFailure(): void
    {
        $this->app->failingProcess = 'git fetch lyra refs/pull/42/head:pr-42';
        $output = $this->runTestCommand($this->app, 'pr', ['pr' => '42', '--remote' => 'lyra', '-c' => true], 1);
        self::assertStringContainsString('Simulated process failure.', $output, 'PR reports a thrown process error');
        self::assertSame(['git status', $this->app->failingProcess], $this->app->processes, 'Checkout never runs after an exception');
    }

    public function testSshKeyShowsAndCopiesOnlyThePublicKey(): void
    {
        $key = $this->directory . '/test-key';
        $this->filesystem->dumpFile($key, 'private fixture');
        $this->filesystem->dumpFile($key . '.pub', "public fixture\n");
        $output = $this->runTestCommand($this->app, 'ssh-key', ['rsa_file' => $key]);
        self::assertStringContainsString("public fixture\n", $output, 'Show existing public key');
        self::assertSame(false, str_contains($output, 'private fixture'), 'Do not show the private file');
        $output = $this->runTestCommand($this->app, 'ssh-key', ['rsa_file' => $key, '--copy' => true]);
        self::assertStringContainsString('Copy SSH key to clipboard.', $output, 'Clipboard notice');
        self::assertSame([['file', $key . '.pub']], $this->app->clipboard, 'Copy only the public key');
        $this->runTestCommand($this->app, 'ssh-key', ['rsa_file' => $key, '--refresh' => true]);
        self::assertSame([], $this->app->processes, 'Non-interactive refresh does not regenerate an existing key');
        self::assertSame('private fixture', file_get_contents($key), 'Preserve the private file');
        self::assertSame("public fixture\n", file_get_contents($key . '.pub'), 'Preserve the public file');
    }

    public function testAutocompleteIsIdempotentAndCanReplaceItsHook(): void
    {
        $home = $this->directory . '/home';
        $this->filesystem->dumpFile($home . '/.zshrc', "# existing config\n");
        $server = $_SERVER;
        $_SERVER['HOME'] = $home;

        try {
            $output = $this->runTestCommand($this->app, 'autocomplete', ['--shell-type' => 'zsh']);
            self::assertStringContainsString('Register source', $output, 'Register completion in the profile');
            $hookPath = $home . '/.lyra_cli_completion_zsh';
            $profile = file_get_contents($home . '/.zshrc');
            self::assertStringContainsString("# existing config\n", $profile, 'Keep the existing profile');
            self::assertSame(1, substr_count($profile, 'source ~/.lyra_cli_completion_zsh'), 'Register exactly once');
            self::assertStringContainsString('lyra_cli_completion_', file_get_contents($hookPath), 'Write the actual hook');

            $this->filesystem->dumpFile($hookPath, 'old hook fixture');
            $output = $this->runTestCommand($this->app, 'autocomplete', ['--shell-type' => 'zsh']);
            self::assertStringContainsString('already registered', $output, 'Re-registering is safe');
            self::assertSame('old hook fixture', file_get_contents($hookPath), 'Keep existing hook without --force');
            $this->runTestCommand($this->app, 'autocomplete', ['--shell-type' => 'zsh', '--force' => true]);
            self::assertStringContainsString('lyra_cli_completion_', file_get_contents($hookPath), 'Replace hook with --force');
            self::assertSame($profile, file_get_contents($home . '/.zshrc'), 'No duplicate source line after force');
        } finally {
            $_SERVER = $server;
        }
    }

    public function testAutocompleteRegistersBashHook(): void
    {
        $home = $this->directory . '/bash-home';
        $this->filesystem->dumpFile($home . '/.bashrc', "# existing config\n");
        $server = $_SERVER;
        $_SERVER['HOME'] = $home;

        try {
            $output = $this->runTestCommand($this->app, 'autocomplete', ['--shell-type' => 'bash']);

            self::assertStringContainsString('Register source', $output, 'Register Bash completion in the profile');
            self::assertStringContainsString(
                'source ~/.lyra_cli_completion_bash',
                file_get_contents($home . '/.bashrc'),
                'Register Bash completion source'
            );
            self::assertStringContainsString(
                'complete -o default -F',
                file_get_contents($home . '/.lyra_cli_completion_bash'),
                'Write the Bash completion hook'
            );
            self::assertStringNotContainsString(
                '-o filenames',
                file_get_contents($home . '/.lyra_cli_completion_bash'),
                'Do not apply filename escaping to command names'
            );
        } finally {
            $_SERVER = $server;
        }
    }
}
