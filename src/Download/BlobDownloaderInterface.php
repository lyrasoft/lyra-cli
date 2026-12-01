<?php

declare(strict_types=1);

namespace Lyrasoft\Cli\Download;

interface BlobDownloaderInterface
{
    /**
     * Download all targets concurrently. Failures are reported by the downloader itself.
     *
     * @param  array<string, string>            $targets     Key => endpoint or URL.
     * @param  callable(string, ?string): void  $onComplete  Receives the key and raw content, or null on failure.
     */
    public function download(array $targets, callable $onComplete): void;
}
