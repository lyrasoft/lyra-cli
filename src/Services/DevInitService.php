<?php

declare(strict_types=1);

namespace Lyrasoft\Cli\Services;

use JsonException;
use Lyrasoft\Cli\Application;
use RuntimeException;
use Windwalker\Console\IOInterface;

class DevInitService
{
    private const MCP_URL = 'https://docs-search.windwalker.io/mcp';

    public function __construct(private readonly Application $app) {}

    /**
     * @return  array{version: string, agentsInstalled: bool}|null
     */
    public function inspectProject(string $root): ?array
    {
        $manifestPath = $root . '/composer.json';

        if (!is_file($manifestPath)) {
            return null;
        }

        $manifest = $this->readJson($manifestPath);
        $requirements = array_merge(
            (array) ($manifest['require'] ?? []),
            (array) ($manifest['require-dev'] ?? [])
        );
        $name = $manifest['name'] ?? null;
        $isWindwalker = isset($requirements['windwalker/core'])
            || isset($requirements['windwalker/framework'])
            || in_array($name, ['windwalker/core', 'windwalker/framework'], true);

        if (!$isWindwalker) {
            return null;
        }

        $lockPath = $root . '/composer.lock';

        if (!is_file($lockPath)) {
            throw new RuntimeException('Cannot detect the Windwalker version without composer.lock.');
        }

        $lock = $this->readJson($lockPath);
        $version = null;
        $lockedPackageName = null;

        foreach (['windwalker/core', 'windwalker/framework'] as $packageName) {
            foreach (['packages', 'packages-dev'] as $section) {
                foreach ((array) ($lock[$section] ?? []) as $package) {
                    if (($package['name'] ?? null) === $packageName) {
                        $version = $package['version'] ?? null;
                        $lockedPackageName = $packageName;
                        break 3;
                    }
                }
            }
        }

        if (is_string($version) && !$this->isVersionAtLeast($version, 0, 0)) {
            foreach ((array) ($lock['aliases'] ?? []) as $alias) {
                if (
                    ($alias['package'] ?? null) === $lockedPackageName
                    && ($alias['version'] ?? null) === $version
                    && is_string($alias['alias'] ?? null)
                ) {
                    $version = $alias['alias'];
                    break;
                }
            }
        }

        if (!is_string($version) || !$this->isVersionAtLeast($version, 0, 0)) {
            throw new RuntimeException('Cannot determine the Windwalker version from composer.lock.');
        }

        $agentsPath = $root . '/vendor/lyrasoft/agents/src/Command';

        return [
            'version' => $version,
            'agentsInstalled' => is_file($agentsPath . '/AgentsInstallCommand.php')
                && is_file($agentsPath . '/McpInstallCommand.php')
                && is_file($root . '/windwalker'),
        ];
    }

    public function isVersionAtLeast(string $version, int $major, int $minor): bool
    {
        if (preg_match('/^v?(\d+)\.x(?:-dev)?$/i', $version, $matches)) {
            $installedMajor = (int) $matches[1];
            $installedMinor = PHP_INT_MAX;
        } elseif (preg_match('/^v?(\d+)\.(\d+)/', $version, $matches)) {
            $installedMajor = (int) $matches[1];
            $installedMinor = (int) $matches[2];
        } else {
            return false;
        }

        return $installedMajor > $major || ($installedMajor === $major && $installedMinor >= $minor);
    }

    public function runLyraCommand(string $root, array $arguments, IOInterface $io): int
    {
        $script = defined('LYRA_ROOT') ? LYRA_ROOT . '/lyra' : dirname(__DIR__, 2) . '/lyra';

        return $this->runProcess([PHP_BINARY, $script, '--no-interaction', ...$arguments], $root, $io);
    }

    public function runWindwalkerCommand(string $root, array $arguments, IOInterface $io): int
    {
        $script = $root . '/windwalker';

        if (!is_file($script)) {
            $io->errorStyle()->error('The Windwalker CLI entry point is missing from the project root.');

            return 1;
        }

        return $this->runProcess([PHP_BINARY, $script, '--no-interaction', ...$arguments], $root, $io);
    }

    public function registerGitHook(string $root, IOInterface $io): int
    {
        $manifest = $this->readJson($root . '/composer.json');
        $hook = $root . '/.githooks/pre-commit';

        if (!isset($manifest['scripts']['prepare-hooks']) || !is_file($hook)) {
            $io->errorStyle()->error('The project does not define composer prepare-hooks and .githooks/pre-commit.');

            return 1;
        }

        return $this->runProcess(['composer', '--no-interaction', 'prepare-hooks'], $root, $io);
    }

    public function installMcpConfig(string $root, bool $force, IOInterface $io): int
    {
        $path = $root . '/.github/mcp.json';
        $directory = dirname($path);

        if (is_link($directory) || is_link($path)) {
            $io->errorStyle()->error('Refusing to write MCP configuration through a symbolic link.');

            return 1;
        }

        $config = [];

        if (is_file($path)) {
            try {
                $config = $this->readJson($path);
            } catch (RuntimeException $e) {
                $io->errorStyle()->error($e->getMessage());

                return 1;
            }
        }

        $servers = $config['servers'] ?? [];

        if (!is_array($servers)) {
            $io->errorStyle()->error('The servers property in .github/mcp.json must be an object.');

            return 1;
        }

        $entry = ['type' => 'http', 'url' => self::MCP_URL];
        $hasExisting = array_key_exists('windwalker-docs', $servers);
        $existing = $servers['windwalker-docs'] ?? null;

        if (
            is_array($existing)
            && ($existing['type'] ?? null) === $entry['type']
            && ($existing['url'] ?? null) === $entry['url']
        ) {
            $io->writeln('The Windwalker documentation MCP server is already configured.');

            return 0;
        }

        if ($hasExisting && !$force) {
            $io->errorStyle()->error(
                'A different MCP server already uses the windwalker-docs name in .github/mcp.json; use --force to replace it.'
            );

            return 1;
        }

        $servers['windwalker-docs'] = $entry;
        $config['servers'] = $servers;

        try {
            $contents = json_encode(
                $config,
                JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR
            ) . "\n";
        } catch (JsonException $e) {
            throw new RuntimeException('Cannot encode the MCP configuration: ' . $e->getMessage(), previous: $e);
        }

        if (!is_dir($directory) && !mkdir($directory, 0755, true) && !is_dir($directory)) {
            throw new RuntimeException('Cannot create the .github directory.');
        }

        if (file_put_contents($path, $contents) === false) {
            throw new RuntimeException('Cannot write .github/mcp.json.');
        }

        $io->writeln('Installed the Windwalker documentation MCP server in .github/mcp.json.');

        return 0;
    }

    protected function runProcess(array $command, string $root, IOInterface $io): int
    {
        $process = $this->app->createProcess($command);
        $process->setWorkingDirectory($root);
        $process = $this->app->runProcess(
            $process,
            null,
            $this->app->getProcessOutputCallback($io->getOutput())
        );

        $exitCode = $process->getExitCode() ?? 1;

        if (!$process->isSuccessful()) {
            $io->errorStyle()->error('A dev:init setup command failed (exit code ' . $exitCode . ').');
        }

        return $exitCode;
    }

    /**
     * @return  array<string, mixed>
     */
    private function readJson(string $path): array
    {
        $contents = file_get_contents($path);

        if ($contents === false) {
            throw new RuntimeException('Cannot read ' . $path . '.');
        }

        try {
            $data = json_decode($contents, true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new RuntimeException('Invalid JSON in ' . $path . ': ' . $e->getMessage(), previous: $e);
        }

        if (!is_array($data)) {
            throw new RuntimeException('Expected a JSON object in ' . $path . '.');
        }

        return $data;
    }
}
