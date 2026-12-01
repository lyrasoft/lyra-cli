<?php

declare(strict_types=1);

use Github\Client;
use GuzzleHttp\Client as HttpClient;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Lyrasoft\Cli\Services\EnvironmentAccessor;
use Lyrasoft\Cli\Services\GithubService;
use Windwalker\Console\IO;
use Windwalker\DI\Container;
use Windwalker\Environment\Environment;

final class GithubCommandsTest extends CommandTestCase
{
    private RecordingApplication $app;
    private MockHandler $responses;
    private array $requests = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->responses = new MockHandler();
        $stack = HandlerStack::create($this->responses);
        $stack->push(Middleware::history($this->requests));

        $container = new Container();
        $this->app = new RecordingApplication($container);
        $this->app->boot();
        $env = new class ($this->directory) extends EnvironmentAccessor {
            public function __construct(private readonly string $home) {}

            public function getUserDir(): string
            {
                return $this->home;
            }
        };
        $github = new class ($env, Client::createWithHttpClient(new HttpClient(['handler' => $stack]))) extends GithubService {
            public function __construct(EnvironmentAccessor $env, Client $client)
            {
                $this->environmentAccessor = $env;
                $this->client = $client;
            }

            public function generateToken(IO $io): string
            {
                return 'refreshed-fixture';
            }

            public function deviceAuth(IO $io): string
            {
                throw new RuntimeException('Unexpected device sign-in.');
            }
        };
        $container->share(EnvironmentAccessor::class, $env);
        $container->share(GithubService::class, $github);
        $this->app->registerCommands(require dirname(__DIR__) . '/etc/commands.php');
    }

    public function testTokenCanBeShownRefreshedCopiedAndCleared(): void
    {
        $tokenFile = $this->directory . '/.lyra/github-token';
        $this->filesystem->dumpFile($tokenFile, "stored-fixture\n");
        $output = $this->runTestCommand($this->app, 'github:token', []);
        self::assertStringContainsString("TOKEN:\nstored-fixture", $output, 'Display the cached fixture');
        $output = $this->runTestCommand($this->app, 'github:token', ['--refresh' => true, '--copy' => true]);
        self::assertStringContainsString('Copy token text to clipboard.', $output, 'Report clipboard action');
        self::assertSame([['text', 'refreshed-fixture']], $this->app->clipboard, 'Copy the refreshed fixture');
        self::assertSame(false, str_contains($output, 'refreshed-fixture'), 'Do not print copied text');
        $output = $this->runTestCommand($this->app, 'github:token', ['--clear' => true]);
        self::assertStringContainsString('Clear Github token.', $output, 'Report cache deletion');
        self::assertSame(false, is_file($tokenFile), 'Delete the cached fixture');
    }

    public function testAddSshRegistersTheSelectedPublicKey(): void
    {
        $tokenFile = $this->directory . '/.lyra/github-token';
        $this->filesystem->dumpFile($tokenFile, "stored-fixture\n");
        $publicKey = $this->directory . '/custom.pub';
        $this->filesystem->dumpFile($publicKey, "public key fixture\n");
        $this->responses->append(new Response(201, ['Content-Type' => 'application/json'], '{"id":1}'));
        $output = $this->runTestCommand($this->app, 'github:add-ssh', [
            'title' => 'Workstation',
            '--identify' => $publicKey,
            '--refresh' => true,
        ]);
        self::assertStringContainsString('Added SSH Key: Workstation', $output, 'Report account key registration');
        self::assertSame([['ssh-key', ['--mute' => true, '-r' => true]]], $this->app->commands, 'Forward refresh to ssh-key');
        self::assertSame('POST', $this->requests[0]['request']->getMethod(), 'Account key HTTP method');
        self::assertSame('/user/keys', $this->requests[0]['request']->getUri()->getPath(), 'Account key endpoint');
        self::assertSame(
            ['title' => 'Workstation', 'key' => "public key fixture\n"],
            json_decode((string) $this->requests[0]['request']->getBody(), true, flags: JSON_THROW_ON_ERROR),
            'Send the selected public file'
        );
    }

    public function testDeployKeyRejectsInvalidRepository(): void
    {
        $output = $this->runTestCommand($this->app, 'github:deploy-key', ['repo' => 'invalid'], 1);
        self::assertStringContainsString('Unknown GitHub repository: invalid', $output, 'Reject invalid repo input');
        self::assertSame(0, count($this->requests), 'Invalid repo does not reach GitHub');
        self::assertSame([], $this->app->processes, 'Invalid repo does not invoke SSH');
    }

    public function testDeployKeyReportsMissingSshAgent(): void
    {
        if (Environment::isWindows()) {
            self::markTestSkipped('The SSH agent prerequisite only applies outside Windows.');
        }

        $arguments = $this->deployKeyArguments();
        $this->app->processExitCode = 2;
        $output = $this->runTestCommand($this->app, 'github:deploy-key', $arguments, 1);
        self::assertStringContainsString('ssh-agent', $output, 'Explain missing ssh-agent');
        self::assertSame(['ssh-add'], $this->app->processes, 'Stop after the failed ssh-agent check');
        self::assertSame(0, count($this->requests), 'Missing ssh-agent does not reach GitHub');
    }

    public function testDeployKeyRegistersTheRequestedKey(): void
    {
        $arguments = $this->deployKeyArguments();
        $key = $arguments['--path'];
        $this->responses->append(new Response(201, ['Content-Type' => 'application/json'], '{"id":2}'));
        $output = $this->runTestCommand($this->app, 'github:deploy-key', $arguments);
        self::assertStringContainsString('Deploy key has successfully added', $output, 'Report deploy key registration');
        self::assertSame(
            [['ssh-key', ['rsa_file' => $key, '-m' => true, '-r' => false, '--comment' => 'example/project']]],
            $this->app->commands,
            'Forward the key path and comment'
        );
        self::assertSame(true, in_array(sprintf('ssh-add "%s"', $key), $this->app->processes, true), 'Register the key with SSH');
        self::assertSame('POST', $this->requests[0]['request']->getMethod(), 'Deploy key HTTP method');
        self::assertSame('/repos/example/project/keys', $this->requests[0]['request']->getUri()->getPath(), 'Deploy key endpoint');
        self::assertSame(
            ['title' => 'CI', 'key' => "deploy fixture\n"],
            json_decode((string) $this->requests[0]['request']->getBody(), true, flags: JSON_THROW_ON_ERROR),
            'Send the deploy key fixture'
        );
    }

    public function testDeployKeyReportsApiRejection(): void
    {
        $arguments = $this->deployKeyArguments();
        $this->responses->append(new Response(422, ['Content-Type' => 'application/json'], '{"message":"Key rejected"}'));
        $output = $this->runTestCommand($this->app, 'github:deploy-key', $arguments, 422);
        self::assertStringContainsString('Key rejected', $output, 'Surface an API error');
        self::assertStringNotContainsString('Deploy key has successfully added', $output);
    }

    private function deployKeyArguments(): array
    {
        $this->filesystem->dumpFile($this->directory . '/.lyra/github-token', "stored-fixture\n");
        $key = $this->directory . '/deploy/id_rsa';
        $this->filesystem->dumpFile($key . '.pub', "deploy fixture\n");

        foreach (['.bashrc', '.zshrc'] as $profile) {
            $this->filesystem->dumpFile($this->directory . '/' . $profile, "# profile fixture\n");
        }

        return ['repo' => 'example/project', 'title' => 'CI', '--path' => $key];
    }
}
