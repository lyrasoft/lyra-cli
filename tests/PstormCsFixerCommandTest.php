<?php

declare(strict_types=1);

use Lyrasoft\Cli\Application;
use Lyrasoft\Cli\Command\Pstorm\CsFixerCommand;
use Lyrasoft\Cli\Services\PstormCsFixerConfigurator;
use PhpCsFixer\Config;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Tester\CommandTester;
use Windwalker\Console\IO;
use Windwalker\DI\Container;
use Windwalker\Filesystem\Filesystem;

class TestCsFixerConfigurator extends PstormCsFixerConfigurator
{
    public array $calls = [];
    public bool $fail = false;

    public function __construct() {}

    protected function runComposer(string $project, array $arguments, bool $showOutput = false): string
    {
        $this->calls[] = $arguments;
        $binDir = $project . '/tools/bin';

        if ($arguments[0] === 'config') {
            return $binDir . PHP_EOL;
        }

        if ($this->fail) {
            throw new RuntimeException('Composer failed.');
        }

        Filesystem::write($binDir . '/php-cs-fixer', '<?php');

        return '';
    }

    protected function downloadGitHook(): string
    {
        return "#!/usr/bin/env bash\nexit 0\n";
    }
}

final class PstormCsFixerCommandTest extends CommandTestCase
{
    public function testSnifferCompatibilityDoesNotChangeTheProject(): void
    {
        $legacy = $this->directory . '/legacy';
        mkdir($legacy . '/.idea', recursive: true);
        Filesystem::write($legacy . '/composer.json', '{}');
        Filesystem::write($legacy . '/.idea/php.xml', '<project version="4" />');
        chdir($legacy);

        $app = new Application(new Container());
        $app->boot();
        $app->registerCommands(require __DIR__ . '/../etc/commands.php');
        $command = $app->find('pstorm:sniffer');
        $tester = new CommandTester($command);
        self::assertSame(true, $command->isHidden(), 'Keep the compatibility command hidden');
        self::assertSame(0, $tester->execute(['-p' => true, '--ww3' => true], ['interactive' => false]), 'Legacy call succeeds');
        self::assertSame(
            'pstorm:sniffer is deprecated and does nothing. Run lyra pstorm:cs-fixer to configure PHP CS Fixer.' . "\n",
            $tester->getDisplay(true),
            'Only print the deprecation notice'
        );
        self::assertSame('{}', file_get_contents($legacy . '/composer.json'), 'Preserve Composer configuration');
        self::assertSame('<project version="4" />', file_get_contents($legacy . '/.idea/php.xml'), 'Preserve PhpStorm configuration');
        self::assertSame(['.', '..', '.idea', 'composer.json'], scandir($legacy), 'Do not create project files');
        self::assertSame(['.', '..', 'php.xml'], scandir($legacy . '/.idea'), 'Do not create PhpStorm files');
    }

    public function testAddsComposerScriptsWithoutRewritingObjects(): void
    {
        $project = $this->directory . '/scripts';
        mkdir($project . '/.idea', recursive: true);
        Filesystem::write($project . '/composer.json', '{"require":{},"scripts":{"test":"phpunit"}}');
        Filesystem::write($project . '/.githooks/pre-commit', '#!/bin/sh');
        $this->runCsFixerCommand($project, new TestCsFixerConfigurator());
        $manifest = json_decode((string) file_get_contents($project . '/composer.json'));
        self::assertSame('phpunit', $manifest->scripts->test, 'Keep existing composer scripts');
        self::assertSame('git config core.hooksPath .githooks', $manifest->scripts->{'prepare-hooks'}, 'Add prepare-hooks');
        self::assertInstanceOf(\stdClass::class, $manifest->require, 'Keep empty composer objects as objects');
    }

    public function testInstallsAndConfiguresFixerIdempotently(): void
    {
        $fresh = $this->directory . '/fresh';
        mkdir($fresh . '/.idea', recursive: true);
        Filesystem::write($fresh . '/composer.json', '{}');
        $service = new TestCsFixerConfigurator();
        $output = $this->runCsFixerCommand($fresh, $service);
        self::assertSame(true, str_contains($output, 'PHP CS Fixer is enabled'), 'Success output');
        self::assertSame(
            [
                ['config', 'bin-dir', '--absolute'],
                ['require', '--dev', '--no-progress', 'friendsofphp/php-cs-fixer'],
            ],
            $service->calls,
            'Install a missing fixer as a development dependency'
        );
        $freshConfig = $fresh . '/.php-cs-fixer.dist.php';
        $rules = require $freshConfig;
        self::assertSame(['@PER-CS' => true], $rules->getRules(), 'Generated ruleset fallback');
        Filesystem::write($fresh . '/vendor/windwalker/core/.php-cs-fixer.rules.php', "<?php return ['single_quote' => true];");
        $rules = require $freshConfig;
        self::assertSame(['single_quote' => true], $rules->getRules(), 'Generated ruleset can use Windwalker rules');

        $phpFile = $fresh . '/.idea/php.xml';
        $profileFile = $fresh . '/.idea/inspectionProfiles/Project_Default.xml';
        $php = simplexml_load_file($phpFile);
        $profile = simplexml_load_file($profileFile);
        self::assertSame(
            '$PROJECT_DIR$/tools/bin/php-cs-fixer',
            (string) $php->xpath('./component[@name="PhpCSFixer"]/phpcsfixer_settings/PhpCSFixerConfiguration/@tool_path')[0],
            'Quality tool path'
        );
        $options = $php->xpath('./component[@name="PHPCSFixerOptionsConfiguration"]')[0];
        self::assertSame('Custom', (string) $options->xpath('./option[@name="codingStandard"]/@value')[0], 'Coding standard');
        self::assertSame(
            '$PROJECT_DIR$/.php-cs-fixer.dist.php',
            (string) $options->xpath('./option[@name="rulesetPath"]/@value')[0],
            'Root ruleset path'
        );
        $formatter = $php->xpath('./component[@name="PhpExternalFormatter"]/option[@name="externalFormatter"]')[0];
        self::assertSame('PHP_CS_FIXER', (string) $formatter['value'], 'External formatter');
        $inspection = $profile->xpath('./profile/inspection_tool[@class="PhpCSFixerValidationInspection"]')[0];
        self::assertSame('true', (string) $inspection['enabled'], 'Fixer inspection enabled');
        self::assertSame('WEAK WARNING', (string) $inspection['level'], 'Default severity');
        self::assertSame('true', (string) $inspection['enabled_by_default'], 'Fixer inspection enabled by default');
        $snapshot = [file_get_contents($phpFile), file_get_contents($profileFile), file_get_contents($freshConfig)];
        $service->calls = [];
        $this->runCsFixerCommand($fresh, $service);
        self::assertSame([['config', 'bin-dir', '--absolute']], $service->calls, 'Do not reinstall custom-bin fixer');
        self::assertSame($snapshot, [file_get_contents($phpFile), file_get_contents($profileFile), file_get_contents($freshConfig)], 'Rerun is idempotent');
    }

    public function testPreservesExistingRulesAndInspectionSettings(): void
    {
        $existing = $this->directory . '/existing';
        $profiles = $existing . '/.idea/inspectionProfiles';
        Filesystem::write($existing . '/vendor/bin/php-cs-fixer', '<?php');
        $existingRules = '<?php return new \\' . Config::class . '();';
        Filesystem::write($existing . '/.php-cs-fixer.php', $existingRules);
        Filesystem::write(
            $existing . '/.idea/php.xml',
            <<<'XML'
            <project version="4">
              <component name="PhpCSFixer">
                <phpcsfixer_settings>
                  <phpcs_fixer_by_interpreter asDefaultInterpreter="true" interpreter_id="fixture" tool_path="old" />
                </phpcsfixer_settings>
              </component>
              <component name="Unrelated"><option name="rulesetPath" value="keep" /></component>
            </project>
            XML
        );
        Filesystem::write(
            $profiles . '/profiles_settings.xml',
            '<component name="InspectionProjectProfileManager"><settings>'
            . '<option name="PROJECT_PROFILE" value="Custom profile" />'
            . '<option name="USE_PROJECT_PROFILE" value="false" />'
            . '</settings></component>'
        );
        Filesystem::write(
            $profiles . '/Custom.xml',
            <<<'XML'
            <component name="InspectionProjectProfileManager">
              <profile version="1.0">
                <option name="myName" value="Custom profile" />
                <inspection_tool class="PhpCSFixerValidationInspection" enabled="false" level="WARNING" />
                <inspection_tool class="PhpCSValidationInspection" enabled="true" enabled_by_default="true" />
              </profile>
            </component>
            XML
        );
        $service = new TestCsFixerConfigurator();
        $this->runCsFixerCommand($existing, $service);
        self::assertSame([], $service->calls, 'Use existing default-bin fixer without Composer');
        self::assertSame($existingRules, file_get_contents($existing . '/.php-cs-fixer.php'), 'Preserve existing ruleset bytes');
        self::assertSame(false, file_exists($existing . '/.php-cs-fixer.dist.php'), 'Do not generate a competing ruleset');
        self::assertSame(false, file_exists($profiles . '/Project_Default.xml'), 'Use the selected project profile');
        $profile = simplexml_load_file($profiles . '/Custom.xml')->profile;
        self::assertSame('WARNING', (string) $profile->inspection_tool[0]['level'], 'Keep customized severity');
        self::assertSame('true', (string) $profile->inspection_tool[0]['enabled'], 'Enable the selected profile inspection');
        self::assertSame('false', (string) $profile->inspection_tool[1]['enabled'], 'Disable legacy Sniffer inspection');
        $settings = simplexml_load_file($profiles . '/profiles_settings.xml')->settings;
        self::assertSame('true', (string) $settings->option[1]['value'], 'Activate project profile');
        $php = simplexml_load_file($existing . '/.idea/php.xml');
        self::assertSame('keep', (string) $php->xpath('./component[@name="Unrelated"]/option/@value')[0], 'Preserve unrelated settings');
        $interpreter = $php->xpath('./component[@name="PhpCSFixer"]/phpcsfixer_settings/phpcs_fixer_by_interpreter')[0];
        self::assertSame('fixture', (string) $interpreter['interpreter_id'], 'Preserve existing interpreter ID');
        self::assertSame('$PROJECT_DIR$/vendor/bin/php-cs-fixer', (string) $interpreter['tool_path'], 'Update existing default interpreter');
    }

    public function testComposerFailureDoesNotModifyProjectSettings(): void
    {
        $failed = $this->directory . '/failed';
        mkdir($failed . '/.idea', recursive: true);
        Filesystem::write($failed . '/composer.json', '{"require-dev":{"friendsofphp/php-cs-fixer":"^3.0"}}');
        $service = new TestCsFixerConfigurator();
        $service->fail = true;

        try {
            $this->runCsFixerCommand($failed, $service);
            throw new LogicException('Expected an installation error.');
        } catch (RuntimeException $e) {
            self::assertSame('Composer failed.', $e->getMessage(), 'Report Composer failure');
        }

        self::assertSame(['install', '--no-progress'], $service->calls[1], 'Restore the already-declared package');
        self::assertSame(false, file_exists($failed . '/.idea/php.xml'), 'Do not configure PhpStorm after failed installation');
        self::assertSame(false, file_exists($failed . '/.php-cs-fixer.dist.php'), 'Do not generate rules after failed installation');
    }

    public function testNoIdeaSkipsPhpStormSettingsAndIdeaRequiresDirectory(): void
    {
        $project = $this->directory . '/noidea';
        mkdir($project, recursive: true);
        Filesystem::write($project . '/composer.json', '{}');
        $output = $this->runCsFixerCommand($project, new TestCsFixerConfigurator(), []);
        self::assertSame(true, str_contains($output, 'git hook are installed'), 'Skip PhpStorm without .idea');
        self::assertSame(false, is_dir($project . '/.idea'), 'Do not create .idea');
        self::assertSame(true, is_file($project . '/.githooks/pre-commit'), 'Install git hook');

        $this->expectException(RuntimeException::class);
        $this->runCsFixerCommand($project, new TestCsFixerConfigurator());
    }

    private function runCsFixerCommand(string $project, TestCsFixerConfigurator $service, array $args = ['--idea' => true]): string
    {
        chdir($project);
        $handler = new CsFixerCommand($service);
        $command = new Command('pstorm:cs-fixer');
        $handler->configure($command);
        $input = new ArrayInput($args, $command->getDefinition());
        $input->setInteractive(false);
        $output = new BufferedOutput();

        self::assertSame(0, $handler->execute(new IO($input, $output, $command)), 'Command exit code');

        return $output->fetch();
    }
}
