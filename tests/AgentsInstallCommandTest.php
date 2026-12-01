<?php

declare(strict_types=1);

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Lyrasoft\Cli\Command\AgentsInstallCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Windwalker\Console\IO;
use Windwalker\Console\IOInterface;

$autoload = __DIR__ . '/../vendor/autoload.php';
if (!is_file($autoload)) {
    $autoload = __DIR__ . '/../../../autoload.php';
}
require $autoload;

class TestAgentsInstallCommand extends AgentsInstallCommand
{
    public array $tokens = [];
    public array $requests = [];
    public array $ghRequests = [];
    public array $ghResponses = [];
    public ?string $gh = null;
    private MockHandler $responses;

    public function __construct(array $responses, private string $cachePath)
    {
        $this->responses = new MockHandler($responses);
    }

    protected function createHttpClient(?string $token): Client
    {
        $this->tokens[] = $token;
        $stack = HandlerStack::create($this->responses);
        $stack->push(Middleware::history($this->requests));

        return new Client([
            'handler' => $stack,
            'http_errors' => false,
            'headers' => $token ? ['Authorization' => 'Bearer ' . $token] : [],
        ]);
    }

    protected function tokenCachePath(): string
    {
        return $this->cachePath;
    }

    protected function findGithubCli(): ?string
    {
        return $this->gh;
    }

    protected function ghApi(IOInterface $io, string $gh, string $endpoint): ?string
    {
        $this->ghRequests[] = [$gh, $endpoint];

        if ($this->ghResponses === []) {
            throw new RuntimeException('Unexpected gh request.');
        }

        return array_shift($this->ghResponses);
    }

    protected function ghApiConcurrent(IOInterface $io, string $gh, array $endpoints, callable $onComplete): void
    {
        foreach ($endpoints as $path => $endpoint) {
            $onComplete($path, $this->ghApi($io, $gh, $endpoint));
        }
    }
}

class TestAgentsIO extends IO
{
    public array $confirmations = [];
    public int $hiddenQuestions = 0;
    public ?string $answer = null;

    public function askConfirmation(
        string|\Symfony\Component\Console\Question\ConfirmationQuestion $question,
        bool $default = true,
        string $trueAnswerRegex = '/^y/i'
    ): bool {
        if ($this->confirmations === []) {
            throw new RuntimeException('Unexpected confirmation.');
        }

        return array_shift($this->confirmations);
    }

    public function askAndHideAnswer(string|\Symfony\Component\Console\Question\Question $question): mixed
    {
        $this->hiddenQuestions++;
        check(
            $question instanceof \Symfony\Component\Console\Question\Question && !$question->isHiddenFallback(),
            'Token prompt must not fall back to visible input.'
        );

        return $this->answer;
    }
}

class ProcessTestAgentsInstallCommand extends AgentsInstallCommand
{
    protected function findGithubCli(): ?string
    {
        return PHP_BINARY;
    }

    protected function createHttpClient(?string $token): Client
    {
        return new Client([
            'handler' => HandlerStack::create(new MockHandler([
                new Response(200, [], '{"tree":[]}'),
                new Response(200, [], 'fallback'),
                new Response(200, [], 'fallback'),
                new Response(200, [], 'fallback'),
            ])),
            'http_errors' => false,
        ]);
    }

    protected function getHttpClient(IOInterface $io, ?Client &$http): Client
    {
        return $http ??= $this->createHttpClient(null);
    }
}

function check(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function runInstall(
    AgentsInstallCommand $handler,
    array $arguments,
    array $confirmations = [],
    ?string $answer = null,
    bool $interactive = true
): array {
    $command = new Command('agents:install');
    $handler->configure($command);
    $input = new ArrayInput($arguments, $command->getDefinition());
    $input->setInteractive($interactive);
    $output = new BufferedOutput();
    $io = new TestAgentsIO($input, $output, $command);
    $io->confirmations = $confirmations;
    $io->answer = $answer;
    $status = $handler->execute($io);

    return [$status, $output->fetch(), $io];
}

$directory = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'lyra-agents-test-' . bin2hex(random_bytes(8));
mkdir($directory, 0700, true);
$originalDirectory = getcwd();
$originalToken = getenv('GITHUB_TOKEN');
putenv('GITHUB_TOKEN');
chdir($directory);

try {
    $cache = $directory . DIRECTORY_SEPARATOR . 'cache' . DIRECTORY_SEPARATOR . 'token';
    $rateLimit = static fn() => new Response(403, ['X-RateLimit-Remaining' => '0'], '{"message":"rate limit exceeded"}');
    $tree = static fn() => new Response(200, [], '{"tree":[{"type":"blob","path":"files/zh-TW/skills/test/SKILL.md"}]}');
    $content = static fn() => new Response(200, [], 'test skill');

    $handler = new TestAgentsInstallCommand([$rateLimit(), $tree(), $content()], $cache);
    [$status, $output, $io] = runInstall($handler, ['--no-link' => true], [true, true], 'test-token');
    check($status === 0 && $io->hiddenQuestions === 1, 'Rate-limit retry did not succeed.');
    check($handler->tokens === [null, 'test-token'], 'Retry did not use the entered token.');
    check(file_get_contents($cache) === "test-token\n", 'Token was not cached.');
    check(file_get_contents('.agents/skills/test/SKILL.md') === 'test skill', 'File was not installed.');
    check(
        $handler->requests[2]['request']->getHeaderLine('Authorization') === 'Bearer test-token',
        'Downloaded file did not use the retry token.'
    );
    if (PHP_OS_FAMILY !== 'Windows') {
        check((fileperms($cache) & 0777) === 0600, 'Token cache permissions are not private.');
    }

    $parallelFiles = [
        'files/zh-TW/skills/test/first.md' => 'first file',
        'files/zh-TW/skills/test/second.md' => 'second file',
        'files/zh-TW/skills/test/third.md' => 'third file',
    ];
    $parallelTree = static fn() => new Response(
        200,
        [],
        json_encode(
            [
                'tree' => array_map(
                    static fn(string $path): array => ['type' => 'blob', 'path' => $path],
                    array_keys($parallelFiles)
                ),
            ],
            JSON_THROW_ON_ERROR
        )
    );
    $handler = new TestAgentsInstallCommand(
        [
            $parallelTree(),
            new Response(200, [], 'first file'),
            new Response(200, [], 'second file'),
            new Response(200, [], 'third file'),
        ],
        $cache
    );
    [$status, $output] = runInstall($handler, ['--no-link' => true]);
    check($status === 0, 'Parallel downloads did not succeed.');
    check(
        file_get_contents('.agents/skills/test/first.md') === 'first file'
        && file_get_contents('.agents/skills/test/second.md') === 'second file'
        && file_get_contents('.agents/skills/test/third.md') === 'third file',
        'Parallel downloads were not written correctly.'
    );
    check(substr_count($output, 'Write') === 3, 'Files were not reported as each download completed.');

    $handler = new TestAgentsInstallCommand([$tree()], $cache);
    [$status] = runInstall($handler, ['--no-link' => true], [], null, false);
    check($status === 0 && $handler->tokens === ['test-token'], 'Cached token was not reused.');

    putenv('GITHUB_TOKEN=env-token');
    $handler = new TestAgentsInstallCommand([$tree()], $cache);
    [$status] = runInstall($handler, ['--no-link' => true, '--token' => 'option-token']);
    check($status === 0 && $handler->tokens === ['option-token'], 'Explicit token did not take precedence.');
    $handler = new TestAgentsInstallCommand([$tree()], $cache);
    [$status] = runInstall($handler, ['--no-link' => true]);
    check($status === 0 && $handler->tokens === ['env-token'], 'Environment token did not take precedence.');
    putenv('GITHUB_TOKEN');

    $handler = new TestAgentsInstallCommand([$rateLimit()], $cache);
    [$status, $output, $io] = runInstall($handler, ['--no-link' => true], [], null, false);
    check($status === 1 && $io->hiddenQuestions === 0 && str_contains($output, 'rate limit'), 'Noninteractive failure.');

    $handler = new TestAgentsInstallCommand([new Response(403, [], '{"message":"Forbidden"}')], $cache);
    [$status, $output, $io] = runInstall($handler, ['--no-link' => true]);
    check($status === 1 && $io->hiddenQuestions === 0 && !str_contains($output, 'rate limit'), 'Unrelated 403 prompted.');

    $handler = new TestAgentsInstallCommand([$rateLimit(), new Response(401)], $cache);
    [$status] = runInstall($handler, ['--no-link' => true], [true, true], 'invalid-token');
    check($status === 1 && file_get_contents($cache) === "test-token\n", 'Invalid token replaced cache.');

    $handler = new TestAgentsInstallCommand([$rateLimit(), $tree(), $tree()], $cache);
    [$status] = runInstall($handler, ['repo' => ['one/repo', 'two/repo'], '--no-link' => true], [true, false], 'session-token');
    check($status === 0 && file_get_contents($cache) === "test-token\n", 'Declined cache was modified.');
    check(
        $handler->requests[2]['request']->getHeaderLine('Authorization') === 'Bearer session-token',
        'Retry token was not retained for subsequent repositories.'
    );

    $handler = new TestAgentsInstallCommand([new Response(429)], $cache);
    [$status, $output] = runInstall($handler, ['--no-link' => true], [false]);
    check($status === 1 && str_contains($output, 'rate limit'), 'Declined rate-limit retry did not fail.');

    $handler = new TestAgentsInstallCommand([new Response(403, [], '{"message":"secondary rate limit"}')], $cache);
    [$status, $output] = runInstall($handler, ['--no-link' => true], [false]);
    check($status === 1 && str_contains($output, 'rate limit'), 'Secondary rate limit was not detected.');

    $handler = new TestAgentsInstallCommand([$rateLimit()], $cache);
    [$status, $output] = runInstall($handler, ['--no-link' => true], [true], ' ');
    check($status === 1 && str_contains($output, 'No GitHub token'), 'Empty token was not rejected.');

    $handler = new TestAgentsInstallCommand([$rateLimit(), $rateLimit()], $cache);
    [$status] = runInstall($handler, ['--no-link' => true], [true, true], 'limited-token');
    check($status === 1 && file_get_contents($cache) === "test-token\n", 'Rate-limited token replaced cache.');

    $sha = str_repeat('a', 40);
    $ghTree = json_encode([
        'tree' => [['type' => 'blob', 'path' => 'files/zh-TW/skills/test/SKILL.md', 'sha' => $sha]],
    ], JSON_THROW_ON_ERROR);
    $handler = new TestAgentsInstallCommand([], $cache);
    $handler->gh = 'gh';
    $ghContent = "gh downloaded content\0\r\n";
    $handler->ghResponses = [
        $ghTree,
        json_encode(['encoding' => 'base64', 'content' => base64_encode($ghContent)], JSON_THROW_ON_ERROR),
    ];
    [$status] = runInstall($handler, ['--no-link' => true, '--force' => true, '--ref' => 'feature/test']);
    check($status === 0 && $handler->tokens === [], 'gh success should not create an HTTP client.');
    check(
        $handler->ghRequests === [
            ['gh', 'repos/lyrasoft/skills/git/trees/feature%2Ftest?recursive=1'],
            ['gh', "repos/lyrasoft/skills/git/blobs/$sha"],
        ],
        'gh did not request the tree and blob.'
    );
    check(file_get_contents('.agents/skills/test/SKILL.md') === $ghContent, 'gh blob was not installed byte-for-byte.');

    $handler = new TestAgentsInstallCommand([$tree(), $content()], $cache);
    $handler->gh = 'gh';
    $handler->ghResponses = [null];
    [$status] = runInstall($handler, ['--no-link' => true, '--force' => true]);
    check($status === 0 && $handler->tokens === ['test-token'], 'gh tree failure did not fall back to HTTP.');

    $handler = new TestAgentsInstallCommand([$content()], $cache);
    $handler->gh = 'gh';
    $handler->ghResponses = [$ghTree, null];
    [$status] = runInstall($handler, ['--no-link' => true, '--force' => true]);
    check($status === 0 && $handler->tokens === ['test-token'], 'gh blob failure did not fall back to HTTP.');

    $handler = new TestAgentsInstallCommand([$content()], $cache);
    $handler->gh = 'gh';
    $handler->ghResponses = [$ghTree, '{"encoding":"base64","content":"!!"}'];
    [$status, $output] = runInstall($handler, ['--no-link' => true, '--force' => true]);
    check($status === 0 && str_contains($output, 'Invalid gh api blob'), 'Invalid gh blob did not fall back to HTTP.');

    $handler = new TestAgentsInstallCommand([$tree()], $cache);
    $handler->gh = 'gh';
    $handler->ghResponses = ['{"unexpected":true}'];
    [$status, $output] = runInstall($handler, ['--no-link' => true]);
    check($status === 0 && str_contains($output, 'Invalid gh api'), 'Invalid gh tree did not fall back to HTTP.');

    file_put_contents($directory . DIRECTORY_SEPARATOR . 'api', <<<'PHP'
<?php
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
    $counter = fopen(getcwd() . DIRECTORY_SEPARATOR . 'process-counter', 'c+');
    flock($counter, LOCK_EX);
    $counts = explode(',', stream_get_contents($counter));
    $active = (int) ($counts[0] ?? 0) + 1;
    $maximum = max($active, (int) ($counts[1] ?? 0));
    ftruncate($counter, 0);
    rewind($counter);
    fwrite($counter, "$active,$maximum");
    fflush($counter);
    flock($counter, LOCK_UN);

    usleep(200000);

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
PHP);
    [$status] = runInstall(new ProcessTestAgentsInstallCommand(), ['--no-link' => true, '--force' => true]);
    check($status === 0, 'gh subprocess invocation failed.');
    check(file_get_contents('.agents/skills/test/SKILL.md') === "process content\0\n", 'Subprocess content changed.');
    $counterPath = $directory . DIRECTORY_SEPARATOR . 'process-counter';
    file_put_contents($counterPath, '0,0');
    [$status, $concurrentOutput] = runInstall(
        new ProcessTestAgentsInstallCommand(),
        ['--no-link' => true, '--force' => true, '--ref' => 'feature/concurrent']
    );
    check($status === 0, 'Concurrent gh subprocess invocation failed.');
    check(
        file_get_contents($counterPath) === '0,3',
        'gh blob processes were not run concurrently: ' . file_get_contents($counterPath) . "\n" . $concurrentOutput
    );
    check(
        file_get_contents('.agents/skills/test/first-process.md') === 'process content c'
        && file_get_contents('.agents/skills/test/second-process.md') === 'process content d'
        && file_get_contents('.agents/skills/test/third-process.md') === 'process content e',
        'Concurrent gh blob contents were not installed.'
    );

    echo "Agents install tests passed.\n";
} finally {
    chdir($originalDirectory);
    if ($originalToken === false) {
        putenv('GITHUB_TOKEN');
    } else {
        putenv('GITHUB_TOKEN=' . $originalToken);
    }
    @unlink($directory . DIRECTORY_SEPARATOR . '.agents' . DIRECTORY_SEPARATOR . 'skills' . DIRECTORY_SEPARATOR . 'test' . DIRECTORY_SEPARATOR . 'SKILL.md');
    @unlink($directory . DIRECTORY_SEPARATOR . '.agents' . DIRECTORY_SEPARATOR . 'skills' . DIRECTORY_SEPARATOR . 'test' . DIRECTORY_SEPARATOR . 'first.md');
    @unlink($directory . DIRECTORY_SEPARATOR . '.agents' . DIRECTORY_SEPARATOR . 'skills' . DIRECTORY_SEPARATOR . 'test' . DIRECTORY_SEPARATOR . 'second.md');
    @unlink($directory . DIRECTORY_SEPARATOR . '.agents' . DIRECTORY_SEPARATOR . 'skills' . DIRECTORY_SEPARATOR . 'test' . DIRECTORY_SEPARATOR . 'third.md');
    @unlink($directory . DIRECTORY_SEPARATOR . '.agents' . DIRECTORY_SEPARATOR . 'skills' . DIRECTORY_SEPARATOR . 'test' . DIRECTORY_SEPARATOR . 'first-process.md');
    @unlink($directory . DIRECTORY_SEPARATOR . '.agents' . DIRECTORY_SEPARATOR . 'skills' . DIRECTORY_SEPARATOR . 'test' . DIRECTORY_SEPARATOR . 'second-process.md');
    @unlink($directory . DIRECTORY_SEPARATOR . '.agents' . DIRECTORY_SEPARATOR . 'skills' . DIRECTORY_SEPARATOR . 'test' . DIRECTORY_SEPARATOR . 'third-process.md');
    @unlink($directory . DIRECTORY_SEPARATOR . 'api');
    @unlink($directory . DIRECTORY_SEPARATOR . 'process-counter');
    @rmdir($directory . DIRECTORY_SEPARATOR . '.agents' . DIRECTORY_SEPARATOR . 'skills' . DIRECTORY_SEPARATOR . 'test');
    @rmdir($directory . DIRECTORY_SEPARATOR . '.agents' . DIRECTORY_SEPARATOR . 'skills');
    @rmdir($directory . DIRECTORY_SEPARATOR . '.agents');
    @unlink($cache);
    @rmdir(dirname($cache));
    @rmdir($directory);
}
