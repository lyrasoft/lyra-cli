<?php

declare(strict_types=1);

use Lyrasoft\Cli\Command\Dev\DevInitCommand;
use Lyrasoft\Cli\Services\DevInitFacade;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Windwalker\Console\IO;

class TestDevInitFacade extends DevInitFacade
{
    public ?array $project = null;
    public array $calls = [];
    public int $result = 0;

    public ?string $shell = 'zsh';
    public int $toolkitInstalls = 0;

    public function __construct() {}

    public function detectShell(): ?string
    {
        return $this->shell;
    }

    public function inspectProject(string $root): ?array
    {
        return $this->project;
    }

    public function runLyraCommand(string $root, array $arguments, \Windwalker\Console\IOInterface $io): int
    {
        $this->calls[] = ['lyra', $arguments];

        return $this->result;
    }

    public function runWindwalkerCommand(
        string $root,
        array $arguments,
        \Windwalker\Console\IOInterface $io
    ): int {
        if ($arguments[0] === 'pkg:install') {
            $this->toolkitInstalls++;

            return 1;
        }

        $this->calls[] = ['windwalker', $arguments];

        return $this->result;
    }

    public function installAgentsPackage(string $root, \Windwalker\Console\IOInterface $io): int
    {
        $this->calls[] = ['composer', ['agents']];

        return $this->result;
    }

    public function registerGitHook(string $root, \Windwalker\Console\IOInterface $io): int
    {
        $this->calls[] = ['hook', []];

        return $this->result;
    }

    public function installMcpConfig(
        string $root,
        bool $force,
        \Windwalker\Console\IOInterface $io
    ): int {
        $this->calls[] = ['mcp', [$force]];

        return $this->result;
    }

    public array $installedOverride = ['auto-complete' => false];

    public function detectInstalled(string $root, ?string $shell = null): array
    {
        return $this->installedOverride + parent::detectInstalled($root, $shell);
    }
}

class TestDevInitIO extends IO
{
    public array $answers = [];
    public array $questions = [];

    public function askSelect(string $question, array $options, mixed $default = null): mixed
    {
        $this->questions[] = [$question, $options, $default];

        if ($this->answers === []) {
            throw new RuntimeException('Unexpected selection prompt.');
        }

        return array_shift($this->answers);
    }
}

class TestDevInitFileFacade extends DevInitFacade
{
    public array $commands = [];

    public function __construct() {}

    protected function runProcess(array $command, string $root, \Windwalker\Console\IOInterface $io): int
    {
        $this->commands[] = [$command, $root];

        return 0;
    }
}

function checkDevInit(bool $condition, string $message): void
{
    TestCase::assertTrue($condition, $message);
}

function runDevInit(
    TestDevInitFacade $service,
    array $options,
    array $answers = [],
    bool $interactive = false
): array {
    $command = new Command('dev:init');
    $handler = new DevInitCommand($service);
    $handler->configure($command);
    $options += ['--prepare' => 'no', '--agents-package' => 'no'];
    $input = new ArrayInput($options, $command->getDefinition());
    $input->setInteractive($interactive);
    $output = new BufferedOutput();
    $io = new TestDevInitIO($input, $output, $command);
    $io->answers = $answers;
    $status = $handler->execute($io);

    return [$status, $output->fetch(), $io];
}

final class DevInitCommandTest extends TestCase
{
    #[Test]
    public function initializesWindwalkerDevelopmentTools(): void
    {
        $originalDirectory = getcwd();
        $directory = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'lyra-dev-init-' . bin2hex(random_bytes(8));
        mkdir($directory, 0700, true);

        try {
            chdir($directory);

            $service = new TestDevInitFacade();
            [$status] = runDevInit($service, []);
            checkDevInit($status === 1, 'A non-Windwalker directory should be rejected.');
            checkDevInit($service->calls === [], 'A rejected project should not run setup commands.');
            [$status, $output] = runDevInit($service, ['--agents' => 'invalid']);
            checkDevInit(
                $status === 1 && str_contains($output, '--agents must be ask, yes, or no.'),
                'Invalid option values should be rejected before project detection.'
            );
            [$status, $output] = runDevInit($service, ['--lang' => 'invalid']);
            checkDevInit(
                $status === 1 && str_contains($output, '--lang must be ask, zh-TW, or en.'),
                'An invalid language should be rejected even when agents installation was not requested.'
            );

            $service->project = ['version' => '4.1.9', 'agentsInstalled' => false];
            [$status, $output] = runDevInit(
                $service,
                [
                    '--cs-fixer' => 'yes',
                    '--git-hook' => 'yes',
                    '--agents' => 'yes',
                    '--lang' => 'en',
                    '--mcp' => 'yes',
                ]
            );
            checkDevInit($status === 0, 'Windwalker 4.1 setup should complete.');
            checkDevInit(
                $service->calls === [
                    ['lyra', ['agents:install', '--lang=en']],
                    ['mcp', [false]],
                ],
                'Windwalker 4.1 should skip fixer and hook, and use the Lyra fallbacks.'
            );
            checkDevInit(
                str_contains($output, 'skipping PHP CS Fixer and pre-commit setup'),
                'The skipped legacy setup should be reported.'
            );

            $service->calls = [];
            $service->project = ['version' => '4.2.0', 'agentsInstalled' => true];
            [$status] = runDevInit(
                $service,
                [
                    '--cs-fixer' => 'yes',
                    '--git-hook' => 'yes',
                    '--agents' => 'yes',
                    '--lang' => 'zh-TW',
                    '--mcp' => 'yes',
                    '--force' => true,
                ]
            );
            checkDevInit($status === 0, 'Windwalker 4.2 setup should complete.');
            checkDevInit(
                $service->calls === [
                    ['lyra', ['pstorm:cs-fixer', '--idea']],
                    ['hook', []],
                    ['windwalker', ['agents:install', '--lang=zh-TW']],
                    ['windwalker', ['agents:mcp:install', '--target=copilot', '--id=windwalker-mcp', '--force']],
                ],
                'Windwalker 4.2 with lyrasoft/agents should use the planned commands.'
            );

            $service->calls = [];
            $service->project = ['version' => '4.2.0', 'agentsInstalled' => false];
            $service->toolkitInstalls = 0;
            [$status] = runDevInit($service, ['--prepare' => 'yes']);
            checkDevInit(
                $status === 0 && $service->toolkitInstalls === 1
                    && $service->calls === [['windwalker', ['run', 'prepare']]],
                'prepare should run after the toolkit install when requested.'
            );

            $service->calls = [];
            [$status] = runDevInit($service, ['--mcp' => 'yes', '--agents-package' => 'yes']);
            checkDevInit(
                $status === 0 && $service->calls === [
                    ['composer', ['agents']],
                    ['windwalker', ['agents:mcp:install', '--target=copilot', '--id=windwalker-mcp']],
                ],
                'lyrasoft/agents should be installed first, then its mcp:install used.'
            );

            $service->calls = [];
            [$status, , $io] = runDevInit($service, []);
            checkDevInit(
                $status === 0 && $io->questions === [] && $service->calls === [],
                'Non-interactive defaults must not prompt or run any setup actions.'
            );

            [$status] = runDevInit($service, ['--agents' => 'yes', '--mcp' => 'yes', '--force' => true]);
            checkDevInit(
                $status === 0 && $service->calls === [
                    ['lyra', ['agents:install', '--lang=zh-TW']],
                    ['mcp', [true]],
                ],
                'Non-interactive agents installation should default to zh-TW and forward MCP force to the fallback.'
            );

            $service->calls = [];
            [$status, $output] = runDevInit($service, ['--auto-complete' => 'yes']);
            checkDevInit(
                $status === 0 && $service->calls === [['windwalker', ['auto-complete', '--shell-type=zsh']]],
                'Auto-completion should use the detected shell.'
            );
            $service->calls = [];
            $service->shell = null;
            [$status, $output] = runDevInit($service, ['--auto-complete' => 'yes']);
            checkDevInit(
                $status === 0 && $service->calls === [] && str_contains($output, 'skipping auto-completion'),
                'An unsupported shell should skip auto-completion.'
            );
            $service->shell = 'zsh';

            $service->calls = [];
            [$status, , $io] = runDevInit(
                $service,
                ['--agents' => 'yes'],
                ['no', 'no', 'en', 'yes', 'no'],
                true
            );
            checkDevInit($status === 0, 'Interactive setup should complete.');
            checkDevInit(
                array_column($io->questions, 2) === ['yes', 'yes', 'zh-TW', 'yes', 'yes'],
                'Every interactive question should default to yes when not installed.'
            );
            checkDevInit(
                $service->calls === [
                    ['lyra', ['agents:install', '--lang=en']],
                    ['mcp', [false]],
                ],
                'Interactive choices should control the corresponding setup actions.'
            );

            $service->calls = [];
            file_put_contents($directory . '/.mcp.json', '{"mcpServers":{"windwalker-docs":{}}}');
            [$status, $output, $io] = runDevInit(
                $service,
                ['--cs-fixer' => 'no', '--git-hook' => 'no', '--agents' => 'no'],
                ['no', 'no'],
                true
            );
            checkDevInit(
                $status === 0 && $service->calls === []
                && str_contains($output, 'Skipping')
                && array_filter($io->questions, fn($q) => str_contains($q[0], 'MCP')) === [],
                'Already installed steps should be skipped without asking.'
            );
            unlink($directory . '/.mcp.json');

            $service->calls = [];
            [$status, $output] = runDevInit(
                $service,
                ['--agents' => 'yes', '--mcp' => 'yes'],
                ['no', 'no', null, 'no'],
                true
            );
            checkDevInit(
                $status === 0 && $service->calls === [
                    ['lyra', ['agents:install', '--lang=zh-TW']],
                    ['mcp', [false]],
                ],
                'A missing language selection should fall back to the default language.'
            );

            $service->calls = [];
            $service->project = ['version' => '4.2.0', 'agentsInstalled' => false];
            $service->result = 17;
            [$status] = runDevInit(
                $service,
                ['--cs-fixer' => 'yes', '--git-hook' => 'yes', '--agents' => 'yes', '--mcp' => 'yes']
            );
            checkDevInit($status === 1, 'A failed setup subprocess should stop initialization.');
            checkDevInit(
                $service->calls === [['lyra', ['pstorm:cs-fixer', '--idea']]],
                'Later requested setup actions should not run after a failure.'
            );
            $service->result = 0;

            $fixture = $directory . DIRECTORY_SEPARATOR . 'windwalker-project';
            mkdir($fixture, 0700);
            file_put_contents(
                $fixture . '/composer.json',
                json_encode(['name' => 'team/app', 'require' => ['windwalker/core' => '^4.2']])
            );
            file_put_contents(
                $fixture . '/composer.lock',
                json_encode(['packages' => [['name' => 'windwalker/core', 'version' => '4.2.x-dev']]])
            );
            mkdir($fixture . '/vendor/lyrasoft/agents/src/Command', 0700, true);
            file_put_contents($fixture . '/vendor/lyrasoft/agents/src/Command/AgentsInstallCommand.php', '<?php');
            file_put_contents($fixture . '/vendor/lyrasoft/agents/src/Command/McpInstallCommand.php', '<?php');
            file_put_contents($fixture . '/windwalker', '<?php');

            $fileService = new TestDevInitFileFacade();
            $project = $fileService->inspectProject($fixture);
            checkDevInit(
                $project === ['version' => '4.2.x-dev', 'agentsInstalled' => true],
                'The project manifest and lock file should determine Windwalker version and agent availability.'
            );
            file_put_contents(
                $fixture . '/composer.json',
                json_encode(['name' => 'team/legacy-app', 'require' => ['windwalker/framework' => '^3.0']])
            );
            file_put_contents(
                $fixture . '/composer.lock',
                json_encode(['packages' => [['name' => 'windwalker/framework', 'version' => '3.9.7']]])
            );
            $legacyProject = $fileService->inspectProject($fixture);
            checkDevInit(
                $legacyProject['version'] === '3.9.7',
                'Older Windwalker framework projects should be recognized for the non-fixer setup path.'
            );
            file_put_contents(
                $fixture . '/composer.json',
                json_encode(['name' => 'team/app', 'require' => ['windwalker/core' => '^4.2']])
            );
            file_put_contents(
                $fixture . '/composer.lock',
                json_encode(['packages' => [['name' => 'windwalker/core', 'version' => '4.2.x-dev']]])
            );

            checkDevInit(
                $fileService->isVersionAtLeast('4.2.x-dev', 4, 2)
                    && $fileService->isVersionAtLeast('4.x-dev', 4, 2)
                    && !$fileService->isVersionAtLeast('4.1.99', 4, 2),
                'Version thresholds should distinguish 4.2+ aliases from older releases.'
            );
            file_put_contents(
                $fixture . '/composer.lock',
                json_encode(
                    [
                        'packages' => [['name' => 'windwalker/core', 'version' => 'dev-master']],
                        'aliases' => [
                            ['package' => 'windwalker/core', 'version' => 'dev-master', 'alias' => '4.x-dev'],
                        ],
                    ]
                )
            );
            checkDevInit(
                $fileService->inspectProject($fixture)['version'] === '4.x-dev',
                'Composer branch aliases should be used to detect the Windwalker version.'
            );

            file_put_contents(
                $fixture . '/composer.json',
                json_encode(['scripts' => ['prepare-hooks' => 'git config core.hooksPath .githooks']])
            );
            mkdir($fixture . '/.githooks', 0700);
            file_put_contents($fixture . '/.githooks/pre-commit', '#!/bin/sh');

            file_put_contents(
                $fixture . '/composer.lock',
                json_encode(['packages' => [['name' => 'windwalker/core', 'version' => '4.2.x-dev']]])
            );

            $output = new BufferedOutput();
            $io = new TestDevInitIO(new ArrayInput([]), $output, new Command('test'));
            checkDevInit(
                $fileService->runLyraCommand($fixture, ['agents:install', '--lang=en'], $io) === 0,
                'The Lyra child command should start.'
            );
            checkDevInit(
                $fileService->commands[0][0] === [
                    PHP_BINARY,
                    dirname(__DIR__) . '/lyra',
                    '--no-interaction',
                    'agents:install',
                    '--lang=en',
                ],
                'Child setup commands should use this CLI entry point and disable hidden prompts.'
            );
            checkDevInit(
                $fileService->runWindwalkerCommand($fixture, ['agents:mcp:install'], $io) === 0,
                'The Windwalker child command should start.'
            );
            checkDevInit(
                $fileService->commands[1][0] === [
                    PHP_BINARY,
                    $fixture . '/windwalker',
                    '--no-interaction',
                    'agents:mcp:install',
                ],
                'Windwalker child commands should disable hidden prompts.'
            );
            $fileService->commands = [];

            checkDevInit($fileService->registerGitHook($fixture, $io) === 0, 'Hook registration should run.');
            checkDevInit(
                $fileService->commands[0][0] === ['composer', '--no-interaction', 'prepare-hooks'],
                'Hook registration should delegate to composer prepare-hooks.'
            );

            file_put_contents($fixture . '/composer.json', '{"require":{}}');
            $fileService->commands = [];
            checkDevInit(
                $fileService->registerGitHook($fixture, $io) === 0,
                'Hook registration should add a missing prepare-hooks composer script.'
            );
            $manifest = json_decode((string) file_get_contents($fixture . '/composer.json'));
            checkDevInit(
                ($manifest->scripts->{'prepare-hooks'} ?? null) === 'git config core.hooksPath .githooks'
                    && $manifest->require instanceof stdClass,
                'Adding the composer script should keep other composer.json objects intact.'
            );
            checkDevInit(
                $fileService->commands[0][0] === ['composer', '--no-interaction', 'prepare-hooks'],
                'Hook registration should delegate to composer prepare-hooks after adding the script.'
            );

            $mcpPath = $fixture . '/.mcp.json';
            checkDevInit(
                $fileService->installMcpConfig($fixture, false, $io) === 0
                    && is_file($mcpPath)
                    && !file_exists($fixture . '/.github'),
                'Fallback MCP setup should create .mcp.json in the project root, not .github.'
            );
            file_put_contents(
                $mcpPath,
                json_encode(
                    [
                        'mcpServers' => ['other-server' => ['type' => 'http', 'url' => 'https://example.test/mcp']],
                        'metadata' => (object) [],
                    ]
                )
            );
            checkDevInit($fileService->installMcpConfig($fixture, false, $io) === 0, 'MCP config should be installed.');
            $mcpConfig = json_decode(
                (string) file_get_contents($mcpPath),
                true,
                flags: JSON_THROW_ON_ERROR
            );
            checkDevInit(
                $mcpConfig['mcpServers']['windwalker-docs'] === [
                    'type' => 'http',
                    'url' => 'https://docs-search.windwalker.io/mcp',
                ],
                'The MCP server should use the Windwalker endpoint and expected config schema.'
            );
            checkDevInit(
                $mcpConfig['mcpServers']['other-server'] === ['type' => 'http', 'url' => 'https://example.test/mcp']
                    && json_decode((string) file_get_contents($mcpPath), flags: JSON_THROW_ON_ERROR)->metadata
                        instanceof stdClass,
                'Installing the MCP server should preserve unrelated configuration.'
            );
            file_put_contents(
                $mcpPath,
                '{"mcpServers":{"windwalker-docs":{"url":"https://docs-search.windwalker.io/mcp","type":"http"}}}'
            );
            checkDevInit(
                $fileService->installMcpConfig($fixture, false, $io) === 0,
                'An equivalent MCP entry should be treated as already installed regardless of JSON key order.'
            );
            $mcpConfig['mcpServers']['windwalker-docs'] = ['type' => 'stdio', 'command' => 'other'];
            file_put_contents($mcpPath, json_encode($mcpConfig));
            checkDevInit(
                $fileService->installMcpConfig($fixture, false, $io) === 1,
                'An existing conflicting MCP entry should not be overwritten by default.'
            );
            checkDevInit(
                $fileService->installMcpConfig($fixture, true, $io) === 0,
                'The force option should allow replacing a conflicting MCP entry.'
            );
            file_put_contents($mcpPath, '{"mcpServers":{"windwalker-docs":null}}');
            checkDevInit(
                $fileService->installMcpConfig($fixture, false, $io) === 1,
                'An existing null MCP entry should not be overwritten without force.'
            );
            file_put_contents($mcpPath, '{"mcpServers":[]}');
            checkDevInit(
                $fileService->installMcpConfig($fixture, true, $io) === 1,
                'An invalid MCP servers property should be rejected.'
            );
        } finally {
            chdir($originalDirectory);

            $iterator = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS),
                RecursiveIteratorIterator::CHILD_FIRST
            );

            foreach ($iterator as $item) {
                $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
            }

            rmdir($directory);
        }

    }
}
