<?php

declare(strict_types=1);

namespace Lyrasoft\Cli\Command\Pstorm;

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputOption;
use Windwalker\Console\CommandInterface;
use Windwalker\Console\CommandWrapper;
use Windwalker\Console\IOInterface;

#[CommandWrapper(description: 'Deprecated: no longer changes project settings.', hidden: true)]
class SnifferCommand implements CommandInterface
{
    public function configure(Command $command): void
    {
        $command->addOption('path', 'p', InputOption::VALUE_NONE, 'Legacy option; ignored.');
        $command->addOption('ww3', null, InputOption::VALUE_NONE, 'Legacy option; ignored.');
    }

    public function execute(IOInterface $io): int
    {
        $io->writeln('pstorm:sniffer is deprecated and does nothing. Run lyra pstorm:cs-fixer to configure PHP CS Fixer.');

        return 0;
    }
}
