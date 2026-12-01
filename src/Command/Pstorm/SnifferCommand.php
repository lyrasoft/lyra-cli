<?php

declare(strict_types=1);

namespace Lyrasoft\Cli\Command\Pstorm;

use Windwalker\Console\CommandWrapper;

#[CommandWrapper(description: 'Use pstorm:cs-fixer instead.', hidden: true)]
class SnifferCommand extends CsFixerCommand {}
