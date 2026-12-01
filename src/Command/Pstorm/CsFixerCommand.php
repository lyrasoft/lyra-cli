<?php

declare(strict_types=1);

namespace Lyrasoft\Cli\Command\Pstorm;

use Lyrasoft\Cli\Services\PstormCsFixerConfigurator;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputOption;
use Windwalker\Console\CommandInterface;
use Windwalker\Console\CommandWrapper;
use Windwalker\Console\IOInterface;

#[CommandWrapper(description: 'Install and enable PHP CS Fixer for this PhpStorm project.')]
class CsFixerCommand implements CommandInterface
{
    public function __construct(private readonly PstormCsFixerConfigurator $csFixer) {}

    public function configure(Command $command): void
    {
        $command->addOption('path', 'p', InputOption::VALUE_NONE, 'Deprecated: the tool path is always configured.');
    }

    public function execute(IOInterface $io): int
    {
        $project = getcwd();

        if ($project === false) {
            throw new \RuntimeException('Cannot determine the current project directory.');
        }

        $ruleset = $this->csFixer->setup($project);

        $io->style()->success("PHP CS Fixer is enabled for this PhpStorm project using $ruleset.");

        return 0;
    }
}
