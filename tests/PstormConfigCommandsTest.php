<?php

declare(strict_types=1);

use Lyrasoft\Cli\Application;
use Lyrasoft\Cli\Helper\DevtoolsHelper;
use Lyrasoft\Cli\Services\GithubService;
use Lyrasoft\Cli\Services\PstormConfigFinder;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Windwalker\DI\Container;

// LYRA_TMP must point to a different temporary directory for each case.
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class PstormConfigCommandsTest extends CommandTestCase
{
    private Application $app;
    private GithubService $github;

    protected function setUp(): void
    {
        parent::setUp();
        define('LYRA_TMP', $this->directory . '/tmp');
        $container = new Container();
        $this->app = new Application($container);
        $this->app->boot();
        $this->github = new class () extends GithubService {
            public array $calls = [];

            public function __construct() {}

            public function prepareRepo(bool $sync = true): bool
            {
                $this->calls[] = 'prepare';

                return true;
            }

            public function pushRepo(): void
            {
                $this->calls[] = 'push';
            }
        };
        $container->share(GithubService::class, $this->github);
        $container->share(PstormConfigFinder::class, new class ($this->directory . '/ide') extends PstormConfigFinder {
            public function __construct(private readonly string $config) {}

            public function getConfigFolder(): string
            {
                return $this->config;
            }
        });
        $this->app->registerCommands(require dirname(__DIR__) . '/etc/commands.php');
    }

    public function testCommandsRejectEmptySelection(): void
    {
        foreach (['pstorm:pull-config', 'pstorm:push-config'] as $command) {
            $output = $this->runTestCommand($this->app, $command, [], 1);
            self::assertStringContainsString('Please provide at least one config name', $output, "$command rejects empty selection");
        }
        self::assertSame([], $this->github->calls, 'Empty selection does not use a remote');
        self::assertSame(['.', '..'], scandir($this->directory), 'Empty selection writes no files');
    }

    public function testPullCopiesOnlySelectedConfigAndClearsStaleFiles(): void
    {
        $repo = DevtoolsHelper::getLocalPath() . '/Editor/PHPStorm';
        $this->filesystem->dumpFile($repo . '/codestyles/style.xml', '<style>remote</style>');
        $this->filesystem->dumpFile($repo . '/templates/live.xml', '<template/>');
        $this->filesystem->dumpFile('.idea/codestyles/old.xml', '<old/>');
        $output = $this->runTestCommand($this->app, 'pstorm:pull-config', ['-c' => true, '--clear' => true]);
        self::assertStringContainsString('Update config completed', $output, 'Pull completion message');
        self::assertSame(['prepare'], $this->github->calls, 'Pull only prepares the repository');
        self::assertSame('<style>remote</style>', file_get_contents('.idea/codestyles/style.xml'), 'Copy the selected config');
        self::assertSame(false, is_file('.idea/codestyles/old.xml'), '--clear removes stale files');
        self::assertSame(false, is_dir('.idea/templates'), 'Skip unselected config directories');
    }

    public function testPushCopiesNestedFilesBeforePublishing(): void
    {
        $repo = DevtoolsHelper::getLocalPath() . '/Editor/PHPStorm';
        $this->filesystem->dumpFile($repo . '/codestyles/style.xml', '<style>remote</style>');
        $this->filesystem->dumpFile('ide/fileTemplates/nested/example.txt', 'local template');
        $output = $this->runTestCommand($this->app, 'pstorm:push-config', ['-f' => true]);
        self::assertStringContainsString('Push completed', $output, 'Push completion message');
        self::assertSame(['prepare', 'push'], $this->github->calls, 'Prepare before publishing');
        self::assertSame(
            'local template',
            file_get_contents($repo . '/fileTemplates/nested/example.txt'),
            'Copy nested IDE files to the repository'
        );
        self::assertSame('<style>remote</style>', file_get_contents($repo . '/codestyles/style.xml'), 'Keep unselected configs');
    }
}
