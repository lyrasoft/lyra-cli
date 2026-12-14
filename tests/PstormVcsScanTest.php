<?php

declare(strict_types=1);

use Lyrasoft\Cli\Application;
use Windwalker\DI\Container;
use Windwalker\Filesystem\Filesystem;

final class PstormVcsScanTest extends CommandTestCase
{
    private function runScan(string $project): string
    {
        chdir($project);
        $app = new Application(new Container());
        $app->boot();
        $app->registerCommands(require __DIR__ . '/../etc/commands.php');

        return $this->runTestCommand($app, 'pstorm:vcs-scan', []);
    }

    private function mappings(string $project): array
    {
        $xml = simplexml_load_file($project . '/.idea/vcs.xml');

        return array_map('strval', $xml->xpath('//mapping/@directory'));
    }

    public function testAddsVendorRepositoriesAndRemovesStaleMappings(): void
    {
        $project = $this->directory . '/app';
        mkdir($project . '/vendor/a/git/.git', recursive: true);
        mkdir($project . '/vendor/a/plain', recursive: true);
        Filesystem::write($project . '/vendor/b/worktree/.git', 'gitdir: ../x');
        mkdir($project . '/.idea');
        Filesystem::write(
            $project . '/.idea/vcs.xml',
            '<project version="4"><component name="VcsDirectoryMappings">'
            . '<mapping directory="" vcs="Git" />'
            . '<mapping directory="$PROJECT_DIR$/vendor/a/git" vcs="Git" />'
            . '<mapping directory="$PROJECT_DIR$/vendor/a/plain" vcs="Git" />'
            . '<mapping directory="$PROJECT_DIR$/vendor/old/gone" vcs="Git" />'
            . '<mapping directory="$PROJECT_DIR$/missing" vcs="Git" />'
            . '</component></project>'
        );

        $output = $this->runScan($project);

        self::assertSame(
            ['', '$PROJECT_DIR$/vendor/a/git', '$PROJECT_DIR$/vendor/b/worktree'],
            $this->mappings($project),
            'Keep valid, add new, remove stale mappings'
        );
        self::assertStringContainsString('3 removed', $output);
        self::assertStringContainsString('1 added', $output);

        $before = file_get_contents($project . '/.idea/vcs.xml');
        $this->runScan($project);
        self::assertSame($before, file_get_contents($project . '/.idea/vcs.xml'), 'Second run is idempotent');
    }

    public function testResolvesAbsoluteAndRelativeMappingDirectories(): void
    {
        $project = $this->directory . '/mixed';
        mkdir($project . '/vendor/a/abs/.git', recursive: true);
        mkdir($project . '/vendor/a/rel/.git', recursive: true);
        mkdir($project . '/vendor/a/dead', recursive: true);
        mkdir($project . '/other', recursive: true);
        mkdir($project . '/.idea');
        Filesystem::write(
            $project . '/.idea/vcs.xml',
            '<project version="4"><component name="VcsDirectoryMappings">'
            . '<mapping directory="' . $project . '/vendor/a/abs" vcs="Git" />'
            . '<mapping directory="vendor/a/rel" vcs="Git" />'
            . '<mapping directory="vendor/a/dead" vcs="Git" />'
            . '<mapping directory="' . $project . '/other" vcs="Git" />'
            . '</component></project>'
        );

        $this->runScan($project);

        self::assertSame(
            [$project . '/vendor/a/abs', 'vendor/a/rel', $project . '/other'],
            $this->mappings($project),
            'Absolute and relative forms of the same directory are not duplicated'
        );
    }

    public function testCreatesVcsFileWhenMissing(): void
    {
        $project = $this->directory . '/fresh';
        mkdir($project . '/vendor/a/git/.git', recursive: true);
        mkdir($project . '/.idea');

        $this->runScan($project);

        self::assertSame(['$PROJECT_DIR$/vendor/a/git'], $this->mappings($project));
    }

    public function testRequiresIdeaDirectory(): void
    {
        $project = $this->directory . '/noidea';
        mkdir($project);
        chdir($project);
        $app = new Application(new Container());
        $app->boot();
        $app->registerCommands(require __DIR__ . '/../etc/commands.php');
        $app->setAutoExit(false);
        $app->setCatchExceptions(false);

        $this->expectException(RuntimeException::class);
        $app->run(new Symfony\Component\Console\Input\ArrayInput(['command' => 'pstorm:vcs-scan']));
    }
}
