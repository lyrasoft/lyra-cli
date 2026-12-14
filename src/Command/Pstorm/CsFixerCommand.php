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
        $command->addOption(
            'idea',
            null,
            InputOption::VALUE_NEGATABLE,
            'Register PhpStorm (.idea) settings. Asked when omitted.',
            null
        );
        $command->addOption('path', 'p', InputOption::VALUE_NONE, 'Deprecated: the tool path is always configured.');
    }

    public function execute(IOInterface $io): int
    {
        $project = getcwd();

        if ($project === false) {
            throw new \RuntimeException('Cannot determine the current project directory.');
        }

        $idea = $io->getOption('idea');

        if ($idea === null) {
            $idea = is_dir($project . '/.idea')
                && $io->isInteractive()
                && $io->askSelect('Register PHP CS Fixer in PhpStorm (.idea) settings?', ['yes' => 'Yes', 'no' => 'No'], 'yes') === 'yes';
        }

        $ruleset = $this->csFixer->setup($project, (bool) $idea);

        $io->style()->success(
            $idea
                ? "PHP CS Fixer is enabled for this PhpStorm project using $ruleset."
                : "PHP CS Fixer and git hook are installed using $ruleset."
        );

        return 0;
    }
}
