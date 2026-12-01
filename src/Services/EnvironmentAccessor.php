<?php

/**
 * Part of cli project.
 *
 * @copyright  Copyright (C) 2022 __ORGANIZATION__.
 * @license    __LICENSE__
 */

declare(strict_types=1);

namespace Lyrasoft\Cli\Services;

use Symfony\Component\Console\Question\Question;
use Windwalker\Console\IOInterface;
use Windwalker\Environment\Environment;

/**
 * The EnvironmentAccessor class.
 */
class EnvironmentAccessor
{
    public function __construct(protected Environment $environment) {}

    public function isWindows(): bool
    {
        return $this->environment::isWindows();
    }

    public function isMac(): bool
    {
        return $this->environment::getUname() === 'Darwin';
    }

    public function isLinux(): bool
    {
        return $this->environment::isLinux();
    }

    /**
     * Detect SSH login. Env vars are dropped by `su`, so fall back to walking the process tree for sshd.
     */
    public function isSshSession(): bool
    {
        if ($this->isWindows()) {
            return false;
        }

        foreach (['SSH_CONNECTION', 'SSH_CLIENT', 'SSH_TTY'] as $name) {
            if ((string) (getenv($name) ?: ($_SERVER[$name] ?? '')) !== '') {
                return true;
            }
        }

        $pid = getmypid();

        for ($i = 0; $i < 32 && $pid > 1; $i++) {
            $line = trim((string) @shell_exec(sprintf('ps -o ppid= -o comm= -p %d 2>/dev/null', $pid)));

            if (!preg_match('/^(\d+)\s+(.+)$/', $line, $matches)) {
                return false;
            }

            if (str_contains(basename($matches[2]), 'sshd')) {
                return true;
            }

            $pid = (int) $matches[1];
        }

        return false;
    }

    public function getUserDir(): string
    {
        return $_SERVER['HOME'] ?? $_SERVER['USERPROFILE'];
    }

    public function getComputerName(): ?string
    {
        if (isset($_SERVER['COMPUTERNAME'])) {
            return $_SERVER['COMPUTERNAME'];
        }

        if (gethostname()) {
            return gethostname();
        }

        return null;
    }

    public function getComputerNameOrAsk(IOInterface $io, Question|string $question): string
    {
        $name = $this->getComputerName();

        if ($name) {
            return $name;
        }

        return $io->ask($question);
    }
}
