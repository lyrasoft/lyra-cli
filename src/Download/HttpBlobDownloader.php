<?php

declare(strict_types=1);

namespace Lyrasoft\Cli\Download;

use GuzzleHttp\Client;
use GuzzleHttp\Pool;
use GuzzleHttp\Psr7\Request;
use Psr\Http\Message\ResponseInterface;
use Windwalker\Console\IOInterface;

/**
 * Downloads raw files through Guzzle with a concurrent pool.
 */
class HttpBlobDownloader implements BlobDownloaderInterface
{
    public function __construct(
        protected IOInterface $io,
        protected Client $http,
        protected int $concurrency = 6,
    ) {
    }

    public function download(array $targets, callable $onComplete): void
    {
        $requests = (function () use ($targets) {
            foreach ($targets as $key => $url) {
                yield $key => new Request('GET', $url);
            }
        })();

        $pool = new Pool(
            $this->http,
            $requests,
            [
                'concurrency' => $this->concurrency,
                'fulfilled' => function (ResponseInterface $response, string $key) use ($onComplete): void {
                    if ($response->getStatusCode() < 200 || $response->getStatusCode() >= 300) {
                        $this->io->errorStyle()->error("Download failed ({$response->getStatusCode()}): $key");
                        $onComplete($key, null);

                        return;
                    }

                    $onComplete($key, (string) $response->getBody());
                },
                'rejected' => function (mixed $reason, string $key) use ($onComplete): void {
                    $message = $reason instanceof \Throwable ? $reason->getMessage() : (string) $reason;
                    $this->io->errorStyle()->error("Download failed: $key. $message");
                    $onComplete($key, null);
                },
            ]
        );
        $pool->promise()->wait();
    }
}
