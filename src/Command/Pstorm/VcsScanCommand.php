<?php

declare(strict_types=1);

namespace Lyrasoft\Cli\Command\Pstorm;

use Lyrasoft\Cli\Services\PstormVcsScanner;
use Symfony\Component\Console\Command\Command;
use Windwalker\Console\CommandInterface;
use Windwalker\Console\CommandWrapper;
use Windwalker\Console\IOInterface;

#[CommandWrapper(description: 'Add vendor Git repositories to PhpStorm VCS mappings and remove stale ones.')]
class VcsScanCommand implements CommandInterface
{
    public function __construct(private readonly PstormVcsScanner $scanner) {}

    public function configure(Command $command): void {}

    public function execute(IOInterface $io): int
    {
        $project = getcwd();

        if ($project === false) {
            throw new \RuntimeException('Cannot determine the current project directory.');
        }

        $result = $this->scanner->scan($project);

        foreach ($result['added'] as $path) {
            $io->writeln("<info>Added</info> $path");
        }

        foreach ($result['removed'] as $path) {
            $io->writeln("<comment>Removed</comment> $path");
        }

        $io->style()->success(
            sprintf('VCS mappings updated: %d added, %d removed.', count($result['added']), count($result['removed'])),
        );

        return 0;
    }
}
