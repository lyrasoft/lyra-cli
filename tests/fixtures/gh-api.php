<?php

declare(strict_types=1);

if (array_slice($argv, 1, 4) !== ['--hostname', 'github.com', '--header', 'Accept: application/vnd.github+json']) {
    exit(2);
}
$sha = str_repeat('b', 40);
if ($argv[5] === 'repos/lyrasoft/skills/git/trees/staging?recursive=1') {
    echo json_encode(['tree' => [['type' => 'blob', 'path' => 'files/zh-TW/skills/test/SKILL.md', 'sha' => $sha]]]);
} elseif ($argv[5] === "repos/lyrasoft/skills/git/blobs/$sha") {
    echo json_encode(['encoding' => 'base64', 'content' => base64_encode("process content\0\n")]);
} elseif ($argv[5] === 'repos/lyrasoft/skills/git/trees/feature%2Fconcurrent?recursive=1') {
    echo json_encode([
        'tree' => [
            ['type' => 'blob', 'path' => 'files/zh-TW/skills/test/first-process.md', 'sha' => str_repeat('c', 40)],
            ['type' => 'blob', 'path' => 'files/zh-TW/skills/test/second-process.md', 'sha' => str_repeat('d', 40)],
            ['type' => 'blob', 'path' => 'files/zh-TW/skills/test/third-process.md', 'sha' => str_repeat('e', 40)],
        ],
    ]);
} elseif (in_array($argv[5], [
    'repos/lyrasoft/skills/git/blobs/' . str_repeat('c', 40),
    'repos/lyrasoft/skills/git/blobs/' . str_repeat('d', 40),
    'repos/lyrasoft/skills/git/blobs/' . str_repeat('e', 40),
], true)) {
    $counter = fopen(rtrim(str_replace('\\', '/', getcwd()), '/') . '/process-counter', 'c+');
    flock($counter, LOCK_EX);
    $counts = explode(',', stream_get_contents($counter));
    $active = (int) ($counts[0] ?? 0) + 1;
    $maximum = max($active, (int) ($counts[1] ?? 0));
    ftruncate($counter, 0);
    rewind($counter);
    fwrite($counter, "$active,$maximum");
    fflush($counter);
    flock($counter, LOCK_UN);

    // Keep each worker active until all three have started, with a bound for sequential regressions.
    $deadline = microtime(true) + 2;
    while ($maximum < 3 && microtime(true) < $deadline) {
        usleep(10000);
        flock($counter, LOCK_SH);
        rewind($counter);
        $counts = explode(',', stream_get_contents($counter));
        $maximum = (int) ($counts[1] ?? 0);
        flock($counter, LOCK_UN);
    }

    flock($counter, LOCK_EX);
    rewind($counter);
    $counts = explode(',', stream_get_contents($counter));
    $active = (int) ($counts[0] ?? 0) - 1;
    $maximum = (int) ($counts[1] ?? 0);
    ftruncate($counter, 0);
    rewind($counter);
    fwrite($counter, "$active,$maximum");
    fflush($counter);
    flock($counter, LOCK_UN);
    fclose($counter);

    echo json_encode([
        'encoding' => 'base64',
        'content' => base64_encode('process content ' . substr($argv[5], -1)),
    ]);
} else {
    exit(3);
}
