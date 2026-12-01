<?php

declare(strict_types=1);

namespace Lyrasoft\Cli\Download;

use Symfony\Component\Process\Exception\ExceptionInterface as ProcessExceptionInterface;
use Symfony\Component\Process\Process;
use Windwalker\Console\IOInterface;

/**
 * Downloads git blobs through `gh api` and returns the decoded content.
 */
class GhBlobDownloader implements BlobDownloaderInterface
{
    public function __construct(
        protected IOInterface $io,
        protected string $gh,
        protected int $concurrency = 6,
    ) {
    }

    public function download(array $targets, callable $onComplete): void
    {
        $pending = $targets;
        $active = [];

        while ($pending !== [] || $active !== []) {
            while (count($active) < $this->concurrency && $pending !== []) {
                $key = array_key_first($pending);
                $endpoint = $pending[$key];
                unset($pending[$key]);

                $process = new Process([
                    $this->gh,
                    'api',
                    '--hostname',
                    'github.com',
                    '--header',
                    'Accept: application/vnd.github+json',
                    $endpoint,
                ]);
                $process->setTimeout(60);

                try {
                    $process->start();
                    $active[$key] = $process;
                } catch (ProcessExceptionInterface $e) {
                    $this->warn('Could not run gh api: ' . $e->getMessage());
                    $onComplete($key, null);
                }
            }

            $completed = false;

            foreach ($active as $key => $process) {
                try {
                    if ($process->isRunning()) {
                        continue;
                    }

                    if ($process->isSuccessful()) {
                        $onComplete($key, $this->decode($key, $process->getOutput()));
                    } else {
                        $this->warn('gh api failed (exit code ' . $process->getExitCode() . ').');
                        $onComplete($key, null);
                    }
                } catch (ProcessExceptionInterface $e) {
                    $this->warn('Could not run gh api: ' . $e->getMessage());
                    $onComplete($key, null);
                }

                unset($active[$key]);
                $completed = true;
            }

            if (!$completed && $active !== []) {
                usleep(10000);
            }
        }
    }

    protected function decode(string $key, string $blob): ?string
    {
        $data = json_decode($blob, true);

        $content = is_array($data) && ($data['encoding'] ?? null) === 'base64' && is_string($data['content'] ?? null)
            ? base64_decode(str_replace(["\r", "\n"], '', $data['content']), true)
            : false;

        if ($content === false) {
            $this->warn("Invalid gh api blob response for $key.");

            return null;
        }

        return $content;
    }

    protected function warn(string $message): void
    {
        $this->io->errorStyle()->warning($message . ' Falling back to HTTP.');
    }
}
