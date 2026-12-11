<?php

declare(strict_types=1);

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Lyrasoft\Cli\Command\AgentsInstallCommand;
use Lyrasoft\Cli\Download\BlobDownloaderInterface;
use Lyrasoft\Cli\Download\GhBlobDownloader;
use PHPUnit\Framework\Assert;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Lyrasoft\Cli\Services\GithubService;
use Windwalker\Console\IO;
use Windwalker\Filesystem\FileObject;
use Windwalker\Console\IOInterface;

class TestGithubService extends GithubService
{
    public function __construct(private string $path) {}

    public function tokenFile(): FileObject
    {
        return new FileObject($this->path);
    }
}

class TestAgentsInstallCommand extends AgentsInstallCommand
{
    public array $tokens = [];
    public array $requests = [];
    public array $ghRequests = [];
    public array $ghResponses = [];
    public ?string $gh = null;
    private MockHandler $responses;

    public function __construct(array $responses, string $cachePath)
    {
        parent::__construct(new TestGithubService($cachePath));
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

    protected function createGhBlobDownloader(IOInterface $io, string $gh): BlobDownloaderInterface
    {
        return new class ($io, $gh, $this->ghApi(...)) extends GhBlobDownloader {
            public function __construct(IOInterface $io, string $gh, private Closure $api)
            {
                parent::__construct($io, $gh);
            }

            public function download(array $targets, callable $onComplete): void
            {
                foreach ($targets as $path => $endpoint) {
                    $blob = ($this->api)($this->io, $this->gh, $endpoint);
                    $onComplete($path, $blob === null ? null : $this->decode($path, $blob));
                }
            }
        };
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

    public function askSelect(string $question, array $options, mixed $default = null): mixed
    {
        return $default;
    }

    public function askAndHideAnswer(string|\Symfony\Component\Console\Question\Question $question): mixed
    {
        $this->hiddenQuestions++;
        Assert::assertTrue(
            $question instanceof \Symfony\Component\Console\Question\Question && !$question->isHiddenFallback(),
            'Token prompt must not fall back to visible input.'
        );

        return $this->answer;
    }
}

class ProcessTestAgentsInstallCommand extends AgentsInstallCommand
{
    public function __construct()
    {
        parent::__construct(new TestGithubService(sys_get_temp_dir() . '/lyra-test-token'));
    }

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

final class AgentsInstallCommandTest extends CommandTestCase
{
    private string|false $originalToken;
    private string $cache;

    protected function setUp(): void
    {
        parent::setUp();
        $this->originalToken = getenv('GITHUB_TOKEN');
        putenv('GITHUB_TOKEN');
        $this->cache = $this->directory . '/cache/token';
    }

    protected function tearDown(): void
    {
        try {
            putenv($this->originalToken === false ? 'GITHUB_TOKEN' : 'GITHUB_TOKEN=' . $this->originalToken);
        } finally {
            parent::tearDown();
        }
    }

    private function seedCachedToken(): void
    {
        $this->filesystem->dumpFile($this->cache, "test-token\n");
    }

    public function testSharedServiceUsesUnifiedTokenFileAndReadsLegacy(): void
    {
        $service = new class ($this->directory . '/.lyra/github-token') extends TestGithubService {};

        $this->filesystem->dumpFile($this->directory . '/.lyra/.github.token', "legacy\n");
        self::assertSame('legacy', $service->getStoredToken(), 'Legacy token file is still read');

        $service->storeToken('fresh');
        self::assertSame("fresh\n", file_get_contents($this->directory . '/.lyra/github-token'));
        self::assertSame('fresh', $service->getStoredToken(), 'Unified file wins');

        if (PHP_OS_FAMILY !== 'Windows') {
            self::assertSame(0600, fileperms($this->directory . '/.lyra/github-token') & 0777);
        }
    }

    private function rateLimit(): Response
    {
        return new Response(403, ['X-RateLimit-Remaining' => '0'], '{"message":"rate limit exceeded"}');
    }

    private function tree(): Response
    {
        return new Response(200, [], '{"tree":[{"type":"blob","path":"files/zh-TW/skills/test/SKILL.md"}]}');
    }

    private function content(): Response
    {
        return new Response(200, [], 'test skill');
    }

    private function runInstall(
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

    public function testRetriesRateLimitAndCachesAcceptedToken(): void
    {
        $handler = new TestAgentsInstallCommand([$this->rateLimit(), $this->tree(), $this->content()], $this->cache);
        [$status, $output, $io] = $this->runInstall($handler, ['--no-link' => true], [true], 'test-token');
        self::assertTrue($status === 0 && $io->hiddenQuestions === 1, 'Rate-limit retry did not succeed.');
        self::assertTrue($handler->tokens === [null, 'test-token'], 'Retry did not use the entered token.');
        self::assertTrue(file_get_contents($this->cache) === "test-token\n", 'Token was not cached.');
        self::assertTrue(file_get_contents('.agents/skills/test/SKILL.md') === 'test skill', 'File was not installed.');
        self::assertTrue(
            $handler->requests[2]['request']->getHeaderLine('Authorization') === 'Bearer test-token',
            'Downloaded file did not use the retry token.'
        );
        if (PHP_OS_FAMILY !== 'Windows') {
            self::assertTrue((fileperms($this->cache) & 0777) === 0600, 'Token cache permissions are not private.');
        }
    }

    public function testCreatesProjectInstructionLinks(): void
    {
        $handler = new TestAgentsInstallCommand([$this->tree(), $this->content()], $this->cache);
        [$status] = $this->runInstall($handler, []);

        self::assertSame(0, $status);
        self::assertSame("@.agents/main.instructions.md\n", file_get_contents('AGENTS.md'));
        self::assertSame("@.agents/instructions/review.instructions.md\n", file_get_contents('REVIEW.md'));
        self::assertSame(
            "@../.agents/main.instructions.md\n",
            file_get_contents('.github/copilot-instructions.md')
        );
    }

    public function testPreservesExistingAgentsInstructionsDuringForcedInstall(): void
    {
        $this->filesystem->dumpFile('AGENTS.md', "Project instructions\n");
        $handler = new TestAgentsInstallCommand([$this->tree(), $this->content()], $this->cache);
        [$status] = $this->runInstall($handler, ['--force' => true]);

        self::assertSame(0, $status);
        self::assertSame("Project instructions\n", file_get_contents('AGENTS.md'));
    }

    public function testSkipsProjectInstructionLinksWhenRequested(): void
    {
        $handler = new TestAgentsInstallCommand([$this->tree(), $this->content()], $this->cache);
        [$status] = $this->runInstall($handler, ['--no-link' => true]);

        self::assertSame(0, $status);
        self::assertFileDoesNotExist('AGENTS.md');
        self::assertFileDoesNotExist('REVIEW.md');
        self::assertFileDoesNotExist('.github/copilot-instructions.md');
    }

    public function testWritesMultipleHttpDownloads(): void
    {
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
            $this->cache
        );
        [$status, $output] = $this->runInstall($handler, ['--no-link' => true]);
        self::assertTrue($status === 0, 'Parallel downloads did not succeed.');
        self::assertTrue(
            file_get_contents('.agents/skills/test/first.md') === 'first file'
            && file_get_contents('.agents/skills/test/second.md') === 'second file'
            && file_get_contents('.agents/skills/test/third.md') === 'third file',
            'Parallel downloads were not written correctly.'
        );
        self::assertTrue(substr_count($output, 'Write') === 3, 'Files were not reported as each download completed.');
    }

    public function testChoosesTokenByPriority(): void
    {
        $this->seedCachedToken();
        $this->filesystem->dumpFile('.agents/skills/test/SKILL.md', 'test skill');
        $handler = new TestAgentsInstallCommand([$this->tree()], $this->cache);
        [$status] = $this->runInstall($handler, ['--no-link' => true], [], null, false);
        self::assertTrue($status === 0 && $handler->tokens === ['test-token'], 'Cached token was not reused.');

        putenv('GITHUB_TOKEN=env-token');
        $handler = new TestAgentsInstallCommand([$this->tree()], $this->cache);
        [$status] = $this->runInstall($handler, ['--no-link' => true, '--token' => 'option-token']);
        self::assertTrue($status === 0 && $handler->tokens === ['option-token'], 'Explicit token did not take precedence.');
        $handler = new TestAgentsInstallCommand([$this->tree()], $this->cache);
        [$status] = $this->runInstall($handler, ['--no-link' => true]);
        self::assertTrue($status === 0 && $handler->tokens === ['env-token'], 'Environment token did not take precedence.');
        putenv('GITHUB_TOKEN');
    }

    public function testNonInteractiveRateLimitDoesNotPrompt(): void
    {
        $handler = new TestAgentsInstallCommand([$this->rateLimit()], $this->cache);
        [$status, $output, $io] = $this->runInstall($handler, ['--no-link' => true], [], null, false);
        self::assertTrue($status === 1 && $io->hiddenQuestions === 0 && str_contains($output, 'rate limit'), 'Noninteractive failure.');
    }

    public function testUnrelatedForbiddenResponseDoesNotPrompt(): void
    {
        $handler = new TestAgentsInstallCommand([new Response(403, [], '{"message":"Forbidden"}')], $this->cache);
        [$status, $output, $io] = $this->runInstall($handler, ['--no-link' => true]);
        self::assertTrue($status === 1 && $io->hiddenQuestions === 0 && !str_contains($output, 'rate limit'), 'Unrelated 403 prompted.');
    }

    public function testUnauthorizedTokenDoesNotReplaceCache(): void
    {
        $this->seedCachedToken();
        $handler = new TestAgentsInstallCommand([$this->rateLimit(), new Response(401)], $this->cache);
        [$status] = $this->runInstall($handler, ['--no-link' => true], [true, true], 'invalid-token');
        self::assertTrue($status === 1 && file_get_contents($this->cache) === "test-token\n", 'Invalid token replaced cache.');
    }

    public function testPromptedTokenIsCachedAndUsedForSubsequentRepositories(): void
    {
        $this->seedCachedToken();
        $this->filesystem->dumpFile('.agents/skills/test/SKILL.md', 'test skill');
        $handler = new TestAgentsInstallCommand([$this->rateLimit(), $this->tree(), $this->tree()], $this->cache);
        [$status] = $this->runInstall(
            $handler,
            ['repo' => ['one/repo', 'two/repo'], '--no-link' => true],
            [true],
            'session-token'
        );
        self::assertTrue(
            $status === 0 && file_get_contents($this->cache) === "session-token\n",
            'Prompted token was not cached.'
        );
        self::assertTrue(
            $handler->requests[2]['request']->getHeaderLine('Authorization') === 'Bearer session-token',
            'Retry token was not retained for subsequent repositories.'
        );
    }

    public function testInvalidCachedTokenPromptsForReplacementAndCachesIt(): void
    {
        $this->seedCachedToken();
        $handler = new TestAgentsInstallCommand([new Response(401), $this->tree(), $this->content()], $this->cache);
        [$status, $output, $io] = $this->runInstall($handler, ['--no-link' => true], [], 'replacement-token');

        self::assertSame(0, $status);
        self::assertSame(1, $io->hiddenQuestions);
        self::assertSame("replacement-token\n", file_get_contents($this->cache));
        self::assertStringContainsString('GitHub token is invalid or expired.', $output);
        self::assertSame(['test-token', 'replacement-token'], $handler->tokens);
    }

    public function testInvalidTokenDoesNotPromptInNonInteractiveMode(): void
    {
        $this->seedCachedToken();
        $handler = new TestAgentsInstallCommand([new Response(401)], $this->cache);
        [$status, $output, $io] = $this->runInstall($handler, ['--no-link' => true], [], null, false);

        self::assertSame(1, $status);
        self::assertSame(0, $io->hiddenQuestions);
        self::assertStringContainsString('GitHub token is invalid or expired.', $output);
    }

    public function testDecliningRetryAfter429Fails(): void
    {
        $handler = new TestAgentsInstallCommand([new Response(429)], $this->cache);
        [$status, $output] = $this->runInstall($handler, ['--no-link' => true], [false]);
        self::assertTrue($status === 1 && str_contains($output, 'rate limit'), 'Declined rate-limit retry did not fail.');
    }

    public function testDetectsSecondaryRateLimit(): void
    {
        $handler = new TestAgentsInstallCommand([new Response(403, [], '{"message":"secondary rate limit"}')], $this->cache);
        [$status, $output] = $this->runInstall($handler, ['--no-link' => true], [false]);
        self::assertTrue($status === 1 && str_contains($output, 'rate limit'), 'Secondary rate limit was not detected.');
    }

    public function testRejectsEmptyToken(): void
    {
        $handler = new TestAgentsInstallCommand([$this->rateLimit()], $this->cache);
        [$status, $output] = $this->runInstall($handler, ['--no-link' => true], [true], ' ');
        self::assertTrue($status === 1 && str_contains($output, 'No GitHub token'), 'Empty token was not rejected.');
    }

    public function testRateLimitedTokenDoesNotReplaceCache(): void
    {
        $this->seedCachedToken();
        $handler = new TestAgentsInstallCommand([$this->rateLimit(), $this->rateLimit()], $this->cache);
        [$status] = $this->runInstall($handler, ['--no-link' => true], [true, true], 'limited-token');
        self::assertTrue($status === 1 && file_get_contents($this->cache) === "test-token\n", 'Rate-limited token replaced cache.');
    }

    public function testGhDownloadsWithoutHttp(): void
    {
        $sha = str_repeat('a', 40);
        $ghTree = json_encode([
            'tree' => [['type' => 'blob', 'path' => 'files/zh-TW/skills/test/SKILL.md', 'sha' => $sha]],
        ], JSON_THROW_ON_ERROR);
        $handler = new TestAgentsInstallCommand([], $this->cache);
        $handler->gh = 'gh';
        $ghContent = "gh downloaded content\0\r\n";
        $handler->ghResponses = [
            $ghTree,
            json_encode(['encoding' => 'base64', 'content' => base64_encode($ghContent)], JSON_THROW_ON_ERROR),
        ];
        [$status] = $this->runInstall($handler, ['--no-link' => true, '--force' => true, '--ref' => 'feature/test']);
        self::assertTrue($status === 0 && $handler->tokens === [], 'gh success should not create an HTTP client.');
        self::assertTrue(
            $handler->ghRequests === [
                ['gh', 'repos/lyrasoft/skills/git/trees/feature%2Ftest?recursive=1'],
                ['gh', "repos/lyrasoft/skills/git/blobs/$sha"],
            ],
            'gh did not request the tree and blob.'
        );
        self::assertTrue(file_get_contents('.agents/skills/test/SKILL.md') === $ghContent, 'gh blob was not installed byte-for-byte.');
    }

    public function testFallsBackToHttpWhenGhTreeFails(): void
    {
        $this->seedCachedToken();
        $handler = new TestAgentsInstallCommand([$this->tree(), $this->content()], $this->cache);
        $handler->gh = 'gh';
        $handler->ghResponses = [null];
        [$status] = $this->runInstall($handler, ['--no-link' => true, '--force' => true]);
        self::assertTrue($status === 0 && $handler->tokens === ['test-token'], 'gh tree failure did not fall back to HTTP.');
    }

    public function testFallsBackToHttpWhenGhBlobFails(): void
    {
        $this->seedCachedToken();
        $sha = str_repeat('a', 40);
        $ghTree = json_encode([
            'tree' => [['type' => 'blob', 'path' => 'files/zh-TW/skills/test/SKILL.md', 'sha' => $sha]],
        ], JSON_THROW_ON_ERROR);
        $handler = new TestAgentsInstallCommand([$this->content()], $this->cache);
        $handler->gh = 'gh';
        $handler->ghResponses = [$ghTree, null];
        [$status] = $this->runInstall($handler, ['--no-link' => true, '--force' => true]);
        self::assertTrue($status === 0 && $handler->tokens === ['test-token'], 'gh blob failure did not fall back to HTTP.');
    }

    public function testFallsBackToHttpWhenGhBlobIsInvalid(): void
    {
        $sha = str_repeat('a', 40);
        $ghTree = json_encode([
            'tree' => [['type' => 'blob', 'path' => 'files/zh-TW/skills/test/SKILL.md', 'sha' => $sha]],
        ], JSON_THROW_ON_ERROR);
        $handler = new TestAgentsInstallCommand([$this->content()], $this->cache);
        $handler->gh = 'gh';
        $handler->ghResponses = [$ghTree, '{"encoding":"base64","content":"!!"}'];
        [$status, $output] = $this->runInstall($handler, ['--no-link' => true, '--force' => true]);
        self::assertTrue($status === 0 && str_contains($output, 'Invalid gh api blob'), 'Invalid gh blob did not fall back to HTTP.');
    }

    public function testFallsBackToHttpWhenGhTreeIsInvalid(): void
    {
        $this->filesystem->dumpFile('.agents/skills/test/SKILL.md', 'test skill');
        $handler = new TestAgentsInstallCommand([$this->tree()], $this->cache);
        $handler->gh = 'gh';
        $handler->ghResponses = ['{"unexpected":true}'];
        [$status, $output] = $this->runInstall($handler, ['--no-link' => true]);
        self::assertTrue($status === 0 && str_contains($output, 'Invalid gh api'), 'Invalid gh tree did not fall back to HTTP.');
    }

    public function testRunsGhBlobProcessesConcurrently(): void
    {
        $this->filesystem->copy(__DIR__ . '/fixtures/gh-api.php', $this->directory . '/api');
        [$status] = $this->runInstall(new ProcessTestAgentsInstallCommand(), ['--no-link' => true, '--force' => true]);
        self::assertTrue($status === 0, 'gh subprocess invocation failed.');
        self::assertTrue(file_get_contents('.agents/skills/test/SKILL.md') === "process content\0\n", 'Subprocess content changed.');
        $counterPath = $this->directory . DIRECTORY_SEPARATOR . 'process-counter';
        file_put_contents($counterPath, '0,0');
        [$status, $concurrentOutput] = $this->runInstall(
            new ProcessTestAgentsInstallCommand(),
            ['--no-link' => true, '--force' => true, '--ref' => 'feature/concurrent']
        );
        self::assertTrue($status === 0, 'Concurrent gh subprocess invocation failed.');
        self::assertTrue(
            file_get_contents($counterPath) === '0,3',
            'gh blob processes were not run concurrently: ' . file_get_contents($counterPath) . "\n" . $concurrentOutput
        );
        self::assertTrue(
            file_get_contents('.agents/skills/test/first-process.md') === 'process content c'
            && file_get_contents('.agents/skills/test/second-process.md') === 'process content d'
            && file_get_contents('.agents/skills/test/third-process.md') === 'process content e',
            'Concurrent gh blob contents were not installed.'
        );
    }
}
