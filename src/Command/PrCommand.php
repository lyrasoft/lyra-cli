<?php

/**
 * Part of cli project.
 *
 * @copyright  Copyright (C) 2022 __ORGANIZATION__.
 * @license    __LICENSE__
 */

declare(strict_types=1);

namespace Lyrasoft\Cli\Command;

use Lyrasoft\Cli\Application;
use Lyrasoft\Cli\Services\GithubService;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Process\Process;
use Windwalker\Console\CommandInterface;
use Windwalker\Console\CommandWrapper;
use Windwalker\Console\IOInterface;

use function Laravel\Prompts\select;

/**
 * The PrCommand class.
 */
#[CommandWrapper(description: 'Get PR from particular repo.')]
class PrCommand implements CommandInterface
{
    public function __construct(protected Application $app, protected GithubService $github) {}

    public function configure(Command $command): void
    {
        $command->addArgument(
            'pr',
            InputArgument::OPTIONAL,
            'The PR number, or {remote}:{number}. Leave empty to pick from recent PRs'
        );

        $command->addArgument(
            'branch',
            InputArgument::OPTIONAL,
            'The target branch name'
        );

        $command->addOption(
            'remote',
            'r',
            InputOption::VALUE_REQUIRED,
            'Remote name'
        );

        $command->addOption(
            'checkout',
            'c',
            InputOption::VALUE_NEGATABLE,
            'Checkout to this branch instantly (skip the prompt).'
        );

        $command->addOption(
            'update',
            'u',
            InputOption::VALUE_NEGATABLE,
            'Force update the branch if it already exists (skip the prompt).'
        );
    }

    public function execute(IOInterface $io): int
    {
        $pr = (string) $io->getArgument('pr');
        $remote = $io->getOption('remote');

        if (str_contains($pr, ':')) {
            [$prefix, $pr] = explode(':', $pr, 2);
            $remote = $remote ?: $prefix;
        }

        if (!$remote) {
            $remote = $this->askRemote($io);
        }

        if ($pr === '') {
            $pr = $this->selectPr($io, $remote);
        }

        $branch = $io->getArgument('branch') ?: 'pr-' . $pr;
        $checkout = $io->getOption('checkout');

        if ($checkout === null) {
            $checkout = $io->isInteractive()
                && in_array(
                    strtolower(trim((string) $io->ask('Checkout to this branch after fetch? [y/N]: '))),
                    ['y', 'yes'],
                    true
                );
        }
        $update = $io->getOption('update');

        if ($update === null) {
            $exists = (new Process(['git', 'rev-parse', '--verify', '--quiet', 'refs/heads/' . $branch]))
                ->run() === 0;

            $update = $exists
                && $io->isInteractive()
                && in_array(
                    strtolower(
                        trim((string) $io->ask(sprintf('Branch "%s" already exists. Force update? [y/N]: ', $branch)))
                    ),
                    ['y', 'yes'],
                    true
                );
        }

        $io->writeln(
            sprintf(
                'Fetch PR: <info>%s</info> from remote: <comment>%s</comment> as branch: <info>%s</info>',
                $pr,
                $remote,
                $branch
            )
        );

        $io->newLine();

        $this->app->runProcess('git status');

        $this->app->runProcess(
            sprintf(
                'git fetch %s %srefs/pull/%s/head:%s',
                $remote,
                $update ? '+' : '',
                $pr,
                $branch
            )
        );

        if ($checkout) {
            $this->app->runProcess(
                sprintf(
                    'git checkout %s',
                    $branch
                )
            );
        }

        return 0;
    }

    private function askRemote(IOInterface $io): string
    {
        $process = new Process(['git', 'remote']);
        $process->run();

        $remotes = array_values(array_filter(array_map('trim', explode("\n", $process->getOutput()))));

        if ($remotes === []) {
            throw new \RuntimeException('No git remote found, please provide Remote name.');
        }

        if (count($remotes) === 1 || !$io->isInteractive()) {
            return $remotes[0];
        }

        $choices = array_combine($remotes, $remotes);

        return (string) $io->askSelect('Select remote:', $choices, $remotes[0]);
    }

    private function selectPr(IOInterface $io, string $remote): string
    {
        if (!$io->isInteractive()) {
            throw new \RuntimeException('Please provide the PR number.');
        }

        $url = trim((new Process(['git', 'remote', 'get-url', $remote]))->mustRun()->getOutput());

        if (!preg_match('#github\.com[:/]([^/]+/[^/]+?)(?:\.git)?/?$#', $url, $matches)) {
            throw new \RuntimeException('Unable to detect GitHub repository from remote: ' . $remote);
        }

        $repo = $matches[1];
        $items = $this->fetchPrs($io, $repo);

        if ($items === null) {
            $io->writeln('<comment>Fallback to git ls-remote (no titles, includes closed PRs).</comment>');
            $items = $this->fetchPrsFromGit($remote);
        }

        if ($items === []) {
            throw new \RuntimeException('No PR found in ' . $repo);
        }

        $options = [];

        foreach ($items as $item) {
            $options[$item['number']] = trim(
                sprintf('#%d %s %s', $item['number'], $item['title'], ($item['user']['login'] ?? '') ? '(' . $item['user']['login'] . ')' : '')
            );
        }

        // Laravel Prompts does not support Windows, use the Symfony-based select instead.
        if (PHP_OS_FAMILY === 'Windows') {
            return $this->selectPrPaged($io, $repo, $options);
        }

        return (string) select(
            label: 'Select PR of ' . $repo,
            options: $options,
            scroll: 10
        );
    }

    /**
     * Numbered select with paging: enter "<" or ">" to switch pages.
     *
     * @param  array<int, string>  $options
     */
    private function selectPrPaged(IOInterface $io, string $repo, array $options): string
    {
        $perPage = 10;
        $pages = (int) ceil(count($options) / $perPage);
        $page = 0;

        while (true) {
            $choices = array_slice($options, $page * $perPage, $perPage, true);

            if ($page > 0) {
                $choices['<'] = '< Previous page';
            }

            if ($page < $pages - 1) {
                $choices['>'] = '> Next page';
            }

            $answer = (string) $io->askSelect(
                sprintf('Select PR of %s (page %d/%d):', $repo, $page + 1, $pages),
                $choices,
                (string) array_key_first($choices)
            );

            if ($answer === '>') {
                $page++;
            } elseif ($answer === '<') {
                $page--;
            } else {
                return $answer;
            }
        }
    }

    private function fetchPrsFromGit(string $remote): array
    {
        $output = (new Process(['git', 'ls-remote', $remote, 'refs/pull/*/head']))->mustRun()->getOutput();
        preg_match_all('#refs/pull/(\d+)/head#', $output, $matches);

        $numbers = array_map('intval', $matches[1]);
        rsort($numbers);

        return array_map(
            static fn(int $n) => ['number' => $n, 'title' => '', 'user' => []],
            $numbers
        );
    }

    private function fetchPrs(IOInterface $io, string $repo): ?array
    {
        return $this->github->apiGet(
            $io,
            "repos/$repo/pulls?state=open&per_page=100&sort=created&direction=desc"
        );
    }
}
