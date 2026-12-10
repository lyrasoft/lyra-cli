<?php

declare(strict_types=1);

namespace Lyrasoft\Cli\Command\Dev;

use InvalidArgumentException;
use Lyrasoft\Cli\Services\DevInitFacade;
use RuntimeException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputOption;
use Windwalker\Console\CommandInterface;
use Windwalker\Console\CommandWrapper;
use Windwalker\Console\IOInterface;

#[CommandWrapper(description: 'Initialize team development tools in a Windwalker project.')]
class DevInitCommand implements CommandInterface
{
    private const SETUP_OPTIONS = ['cs-fixer', 'git-hook', 'agents', 'mcp', 'auto-complete', 'prepare', 'agents-package'];

    private const LANGUAGE_CHOICES = ['zh-TW' => '繁體中文 (zh-TW)', 'en' => 'English (en)'];

    private const DEFAULT_LANGUAGE = 'zh-TW';

    public function __construct(private readonly DevInitFacade $devInit) {}

    public function configure(Command $command): void
    {
        foreach (self::SETUP_OPTIONS as $name) {
            $command->addOption(
                $name,
                null,
                InputOption::VALUE_REQUIRED,
                'Choose ask, yes, or no.',
                'ask'
            );
        }

        $command->addOption(
            'lang',
            null,
            InputOption::VALUE_REQUIRED,
            'Agents language: ask, zh-TW, or en.',
            'ask'
        );
        $command->addOption('force', null, InputOption::VALUE_NONE, 'Replace an existing Windwalker MCP entry.');
    }

    public function execute(IOInterface $io): int
    {
        try {
            $this->validateOptions($io);
        } catch (InvalidArgumentException $e) {
            $io->errorStyle()->error($e->getMessage());

            return 1;
        }

        $root = getcwd();

        if ($root === false) {
            $io->errorStyle()->error('Cannot determine the current project directory.');

            return 1;
        }

        try {
            $project = $this->devInit->inspectProject($root);
        } catch (RuntimeException $e) {
            $io->errorStyle()->error($e->getMessage());

            return 1;
        }

        if ($project === null) {
            $io->errorStyle()->error('Run dev:init from a Windwalker project root.');

            return 1;
        }

        $supportsProjectSetup = $this->devInit->isVersionAtLeast($project['version'], 4, 2);

        // Ask every question first, then run all actions.
        $installed = $this->devInit->detectInstalled($root, $this->devInit->detectShell());

        $csFixer = false;
        $gitHook = false;

        if ($supportsProjectSetup) {
            $csFixer = $this->choose($io, 'cs-fixer', 'Install and configure PHP CS Fixer?', $installed['cs-fixer']);
            $gitHook = $this->choose($io, 'git-hook', 'Register the project pre-commit hook?', $installed['git-hook']);
        } else {
            $io->writeln('Windwalker 4.1 or earlier detected; skipping PHP CS Fixer and pre-commit setup.');
        }

        $agents = $this->choose($io, 'agents', 'Install team agent instructions and skills?', $installed['agents']);
        $language = $agents ? $this->chooseLanguage($io) : self::DEFAULT_LANGUAGE;
        $mcp = $this->choose($io, 'mcp', 'Install the Windwalker documentation MCP server?', $installed['mcp']);
        $autoComplete = $this->choose(
            $io,
            'auto-complete',
            'Install Windwalker shell auto-completion?',
            $installed['auto-complete']
        );

        $prepare = !is_dir($root . '/node_modules')
            && $this->choose($io, 'prepare', 'Run "windwalker run prepare" to install frontend dependencies?');

        $useWindwalkerAgents = $supportsProjectSetup && $project['agentsInstalled'];
        $agentsPackage = $supportsProjectSetup && !$useWindwalkerAgents && ($agents || $mcp)
            && $this->choose($io, 'agents-package', 'Install the lyrasoft/agents package?');

        if ($agentsPackage) {
            if ($this->devInit->installAgentsPackage($root, $io) !== 0) {
                return 1;
            }

            $useWindwalkerAgents = true;
        }

        if ($csFixer && $this->devInit->runLyraCommand($root, ['pstorm:cs-fixer', '--idea'], $io) !== 0) {
            return 1;
        }

        if ($gitHook && $this->devInit->registerGitHook($root, $io) !== 0) {
            return 1;
        }

        if ($agents && $this->installAgents($root, $useWindwalkerAgents, $language, $io) !== 0) {
            return 1;
        }

        if ($mcp && $this->installMcp($root, $useWindwalkerAgents, $io) !== 0) {
            return 1;
        }

        if ($autoComplete && $this->installAutoComplete($root, $io) !== 0) {
            return 1;
        }

        // Failure is tolerated (equivalent to `|| true`).
        $this->devInit->runWindwalkerCommand(
            $root,
            ['pkg:install', 'lyrasoft/toolkit', '--tag', 'ide', '-f', '--details', '2'],
            $io
        );

        if ($prepare && $this->devInit->runWindwalkerCommand($root, ['run', 'prepare'], $io) !== 0) {
            return 1;
        }

        $io->style()->success('Development environment setup completed.');

        return 0;
    }

    private function installAgents(string $root, bool $useWindwalkerAgents, string $language, IOInterface $io): int
    {
        $arguments = ['agents:install', '--lang=' . $language];

        return $useWindwalkerAgents
            ? $this->devInit->runWindwalkerCommand($root, $arguments, $io)
            : $this->devInit->runLyraCommand($root, $arguments, $io);
    }

    private function installMcp(string $root, bool $useWindwalkerAgents, IOInterface $io): int
    {
        $force = $io->getOption('force') === true;

        if (!$useWindwalkerAgents) {
            return $this->devInit->installMcpConfig($root, $force, $io);
        }

        $arguments = ['agents:mcp:install', '--target=copilot', '--id=windwalker-mcp'];

        if ($force) {
            $arguments[] = '--force';
        }

        return $this->devInit->runWindwalkerCommand($root, $arguments, $io);
    }

    private function installAutoComplete(string $root, IOInterface $io): int
    {
        $shell = $this->devInit->detectShell();

        if ($shell === null) {
            $io->writeln('Cannot detect a supported shell (zsh or bash); skipping auto-completion setup.');

            return 0;
        }

        return $this->devInit->runWindwalkerCommand($root, ['auto-complete', '--shell-type=' . $shell], $io);
    }

    private function choose(IOInterface $io, string $option, string $question, bool $installed = false): bool
    {
        $choice = $io->getOption($option);

        if ($choice === 'yes') {
            return true;
        }

        if ($choice === 'no' || !$io->isInteractive()) {
            return false;
        }

        if ($installed) {
            $io->writeln("Skipping $option: already installed.");

            return false;
        }

        return $io->askSelect(
            $question,
            ['yes' => 'Yes', 'no' => 'No'],
            'yes'
        ) === 'yes';
    }

    private function chooseLanguage(IOInterface $io): string
    {
        $language = $io->getOption('lang');

        if ($language !== 'ask') {
            return $language;
        }

        if (!$io->isInteractive()) {
            return self::DEFAULT_LANGUAGE;
        }

        return (string) ($io->askSelect(
            'Choose the agents language?',
            self::LANGUAGE_CHOICES,
            self::DEFAULT_LANGUAGE
        ) ?? self::DEFAULT_LANGUAGE);
    }

    private function validateOptions(IOInterface $io): void
    {
        foreach (self::SETUP_OPTIONS as $name) {
            if (!in_array($io->getOption($name), ['ask', 'yes', 'no'], true)) {
                throw new InvalidArgumentException("--$name must be ask, yes, or no.");
            }
        }

        $language = $io->getOption('lang');

        if ($language !== 'ask' && (!is_string($language) || !isset(self::LANGUAGE_CHOICES[$language]))) {
            throw new InvalidArgumentException('--lang must be ask, zh-TW, or en.');
        }
    }
}
