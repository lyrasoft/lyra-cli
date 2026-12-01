<?php

declare(strict_types=1);

namespace Lyrasoft\Cli\Command\Dev;

use Symfony\Component\Console\Command\Command;
use Windwalker\Console\CommandInterface;
use Windwalker\Console\CommandWrapper;
use Windwalker\Console\IOInterface;

#[CommandWrapper(description: 'Initialize the development environment (not implemented yet).')]
class InitCommand implements CommandInterface
{
    public function configure(Command $command): void {}

    public function execute(IOInterface $io): int
    {
        $io->errorStyle()->error('dev:init is not implemented yet.');

        return Command::FAILURE;
    }
}
