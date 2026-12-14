<?php

declare(strict_types=1);

namespace Lyrasoft\Cli\Services;

use JsonException;
use Lyrasoft\Cli\Application;
use RuntimeException;
use stdClass;
use Windwalker\Console\IOInterface;

class DevInitFacade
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

        $branchAlias = null;

        foreach (['windwalker/core', 'windwalker/framework'] as $packageName) {
            foreach (['packages', 'packages-dev'] as $section) {
                foreach ((array) ($lock[$section] ?? []) as $package) {
                    if (($package['name'] ?? null) === $packageName) {
                        $version = $package['version'] ?? null;
                        $lockedPackageName = $packageName;
                        $branchAlias = $package['extra']['branch-alias'][$version] ?? null;
                        break 3;
                    }
                }
            }
        }

        if (is_string($version) && !$this->isVersionAtLeast($version, 0, 0) && is_string($branchAlias)) {
            $version = $branchAlias;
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

    /**
     * Best-effort detection of setup steps that were already applied.
     *
     * @return  array{cs-fixer: bool, git-hook: bool, agents: bool, mcp: bool, auto-complete: bool}
     */
    public function detectInstalled(string $root, ?string $shell = null): array
    {
        $home = (string) ($_SERVER['HOME'] ?? getenv('HOME') ?: '');

        return [
            'cs-fixer' => is_file($root . '/vendor/bin/php-cs-fixer')
                && (is_file($root . '/.php-cs-fixer.php') || is_file($root . '/.php-cs-fixer.dist.php')),
            'git-hook' => $this->fileContains($root . '/.git/config', '.githooks'),
            'agents' => is_dir($root . '/.agents'),
            'mcp' => $this->fileContains($root . '/.mcp.json', 'windwalker-docs')
                || $this->fileContains($root . '/.mcp.json', 'windwalker-mcp')
                || $this->fileContains($root . '/.github/mcp.json', 'windwalker-docs')
                || $this->fileContains($root . '/.github/mcp.json', 'windwalker-mcp'),
            'auto-complete' => $home !== '' && $shell !== null
                && is_file($home . '/.windwalker_completion_' . $shell)
                && $this->fileContains(
                    $this->completionProfile($home, $shell),
                    '.windwalker_completion_' . $shell
                ),
        ];
    }

    private function completionProfile(string $home, string $shell): string
    {
        if ($shell === 'zsh') {
            return $home . '/.zshrc';
        }

        return is_file($home . '/.bash_profile') ? $home . '/.bash_profile' : $home . '/.bashrc';
    }

    private function fileContains(string $path, string $needle): bool
    {
        if (!is_file($path)) {
            return false;
        }

        $contents = file_get_contents($path);

        return $contents !== false && str_contains($contents, $needle);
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

    public function installAgentsPackage(string $root, IOInterface $io): int
    {
        return $this->runProcess(
            ['composer', '--no-interaction', 'require', '--dev', 'lyrasoft/agents'],
            $root,
            $io
        );
    }

    /**
     * @return  'zsh'|'bash'|null
     */
    public function detectShell(): ?string
    {
        $shell = getenv('SHELL');

        if (!is_string($shell) || $shell === '') {
            return null;
        }

        $shell = basename(str_replace('\\', '/', $shell));

        return in_array($shell, ['zsh', 'bash'], true) ? $shell : null;
    }

    public function registerGitHook(string $root, IOInterface $io): int
    {
        $hook = $root . '/.githooks/pre-commit';

        if (!is_file($hook)) {
            $io->errorStyle()->error('The project does not have .githooks/pre-commit.');

            return 1;
        }

        $this->ensureComposerScript($root, 'prepare-hooks', 'git config core.hooksPath .githooks');

        return $this->runProcess(['composer', '--no-interaction', 'prepare-hooks'], $root, $io);
    }

    private function ensureComposerScript(string $root, string $name, string $command): void
    {
        $path = $root . '/composer.json';
        $manifest = $this->decodeJson($path, false);

        if (!$manifest instanceof stdClass) {
            throw new RuntimeException('Expected a JSON object in ' . $path . '.');
        }

        $scripts = $manifest->scripts ?? new stdClass();

        if (!$scripts instanceof stdClass) {
            throw new RuntimeException('The scripts property in ' . $path . ' must be an object.');
        }

        if (property_exists($scripts, $name)) {
            return;
        }

        $scripts->{$name} = $command;
        $manifest->scripts = $scripts;

        try {
            $contents = json_encode(
                $manifest,
                JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR
            ) . "\n";
        } catch (JsonException $e) {
            throw new RuntimeException('Cannot encode ' . $path . ': ' . $e->getMessage(), previous: $e);
        }

        if (file_put_contents($path, $contents) === false) {
            throw new RuntimeException('Cannot write ' . $path . '.');
        }
    }

    public function installMcpConfig(string $root, bool $force, IOInterface $io): int
    {
        $path = $root . '/.mcp.json';

        if (is_link($root) || is_link($path)) {
            $io->errorStyle()->error('Refusing to write MCP configuration through a symbolic link.');

            return 1;
        }

        $config = new stdClass();

        if (is_file($path)) {
            try {
                $config = $this->decodeJson($path, false);

                if (!$config instanceof stdClass) {
                    throw new RuntimeException('Expected a JSON object in ' . $path . '.');
                }
            } catch (RuntimeException $e) {
                $io->errorStyle()->error($e->getMessage());

                return 1;
            }
        }

        $servers = property_exists($config, 'mcpServers') ? $config->mcpServers : new stdClass();

        if (!$servers instanceof stdClass) {
            $io->errorStyle()->error('The mcpServers property in .mcp.json must be an object.');

            return 1;
        }

        $entry = ['type' => 'http', 'url' => self::MCP_URL];
        $hasExisting = property_exists($servers, 'windwalker-docs');
        $existing = $servers->{'windwalker-docs'} ?? null;

        if (
            $existing instanceof stdClass
            && ($existing->type ?? null) === $entry['type']
            && ($existing->url ?? null) === $entry['url']
        ) {
            $io->writeln('The Windwalker documentation MCP server is already configured.');

            return 0;
        }

        if ($hasExisting && !$force) {
            $io->errorStyle()->error(
                'A different MCP server already uses the windwalker-docs name in .mcp.json; use --force to replace it.'
            );

            return 1;
        }

        $servers->{'windwalker-docs'} = $entry;
        $config->mcpServers = $servers;

        try {
            $contents = json_encode(
                $config,
                JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR
            ) . "\n";
        } catch (JsonException $e) {
            throw new RuntimeException('Cannot encode the MCP configuration: ' . $e->getMessage(), previous: $e);
        }

        if (file_put_contents($path, $contents) === false) {
            throw new RuntimeException('Cannot write .mcp.json.');
        }

        $io->writeln('Installed the Windwalker documentation MCP server in .mcp.json.');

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
        $data = $this->decodeJson($path, true);

        if (!is_array($data)) {
            throw new RuntimeException('Expected a JSON object in ' . $path . '.');
        }

        return $data;
    }

    private function decodeJson(string $path, bool $associative): mixed
    {
        $contents = file_get_contents($path);

        if ($contents === false) {
            throw new RuntimeException('Cannot read ' . $path . '.');
        }

        try {
            return json_decode($contents, $associative, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new RuntimeException('Invalid JSON in ' . $path . ': ' . $e->getMessage(), previous: $e);
        }
    }
}
