<?php

declare(strict_types=1);

use Lyrasoft\Cli\Application;
use Lyrasoft\Cli\Command\Pstorm\CsFixerCommand;
use Lyrasoft\Cli\Services\PstormCsFixerService;
use PhpCsFixer\Config;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem as SymfonyFilesystem;
use Windwalker\Console\IO;
use Windwalker\DI\Container;
use Windwalker\Filesystem\Filesystem;

$autoload = __DIR__ . '/../vendor/autoload.php';
if (!is_file($autoload)) {
    $autoload = __DIR__ . '/../../../autoload.php';
}
require $autoload;

class TestCsFixerService extends PstormCsFixerService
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
}

function expectSame(mixed $expected, mixed $actual, string $reason): void
{
    if ($expected !== $actual) {
        throw new RuntimeException($reason . ': expected ' . var_export($expected, true) . ', got ' . var_export($actual, true));
    }
}

function runCsFixerCommand(string $project, TestCsFixerService $service): string
{
    chdir($project);
    $handler = new CsFixerCommand($service);
    $command = new Command('pstorm:cs-fixer');
    $handler->configure($command);
    $input = new ArrayInput([]);
    $input->setInteractive(false);
    $output = new BufferedOutput();

    expectSame(0, $handler->execute(new IO($input, $output, $command)), 'Command exit code');

    return $output->fetch();
}

$cwd = getcwd();
$tmp = sys_get_temp_dir() . '/lyra-cs-fixer-' . bin2hex(random_bytes(8));
mkdir($tmp);
try {
    $legacy = $tmp . '/legacy';
    mkdir($legacy . '/.idea', recursive: true);
    Filesystem::write($legacy . '/composer.json', '{}');
    Filesystem::write($legacy . '/.idea/php.xml', '<project version="4" />');
    chdir($legacy);

    $app = new Application(new Container());
    $app->boot();
    $app->registerCommands(require __DIR__ . '/../etc/commands.php');
    $command = $app->find('pstorm:sniffer');
    $tester = new CommandTester($command);
    expectSame(true, $command->isHidden(), 'Keep the compatibility command hidden');
    expectSame(0, $tester->execute(['-p' => true, '--ww3' => true], ['interactive' => false]), 'Legacy call succeeds');
    expectSame(
        'pstorm:sniffer is deprecated and does nothing. Run lyra pstorm:cs-fixer to configure PHP CS Fixer.' . "\n",
        $tester->getDisplay(true),
        'Only print the deprecation notice'
    );
    expectSame('{}', file_get_contents($legacy . '/composer.json'), 'Preserve Composer configuration');
    expectSame('<project version="4" />', file_get_contents($legacy . '/.idea/php.xml'), 'Preserve PhpStorm configuration');
    expectSame(['.', '..', '.idea', 'composer.json'], scandir($legacy), 'Do not create project files');
    expectSame(['.', '..', 'php.xml'], scandir($legacy . '/.idea'), 'Do not create PhpStorm files');

    $fresh = $tmp . '/fresh';
    mkdir($fresh . '/.idea', recursive: true);
    Filesystem::write($fresh . '/composer.json', '{}');
    $service = new TestCsFixerService();
    $output = runCsFixerCommand($fresh, $service);
    expectSame(true, str_contains($output, 'PHP CS Fixer is enabled'), 'Success output');
    expectSame(
        [
            ['config', 'bin-dir', '--absolute'],
            ['require', '--dev', '--no-progress', 'friendsofphp/php-cs-fixer'],
        ],
        $service->calls,
        'Install a missing fixer as a development dependency'
    );
    $freshConfig = $fresh . '/.php-cs-fixer.dist.php';
    $rules = require $freshConfig;
    expectSame(['@PSR12' => true], $rules->getRules(), 'Generated ruleset fallback');
    Filesystem::write($fresh . '/vendor/windwalker/core/.php-cs-fixer.rules.php', "<?php return ['single_quote' => true];");
    $rules = require $freshConfig;
    expectSame(['single_quote' => true], $rules->getRules(), 'Generated ruleset can use Windwalker rules');

    $phpFile = $fresh . '/.idea/php.xml';
    $profileFile = $fresh . '/.idea/inspectionProfiles/Project_Default.xml';
    $php = simplexml_load_file($phpFile);
    $profile = simplexml_load_file($profileFile);
    expectSame(
        '$PROJECT_DIR$/tools/bin/php-cs-fixer',
        (string) $php->xpath('./component[@name="PhpCSFixer"]/phpcsfixer_settings/PhpCSFixerConfiguration/@tool_path')[0],
        'Quality tool path'
    );
    $options = $php->xpath('./component[@name="PHPCSFixerOptionsConfiguration"]')[0];
    expectSame('Custom', (string) $options->xpath('./option[@name="codingStandard"]/@value')[0], 'Coding standard');
    expectSame(
        '$PROJECT_DIR$/.php-cs-fixer.dist.php',
        (string) $options->xpath('./option[@name="rulesetPath"]/@value')[0],
        'Root ruleset path'
    );
    $formatter = $php->xpath('./component[@name="PhpExternalFormatter"]/option[@name="externalFormatter"]')[0];
    expectSame('PHP_CS_FIXER', (string) $formatter['value'], 'External formatter');
    $inspection = $profile->xpath('./profile/inspection_tool[@class="PhpCSFixerValidationInspection"]')[0];
    expectSame('true', (string) $inspection['enabled'], 'Fixer inspection enabled');
    expectSame('WEAK WARNING', (string) $inspection['level'], 'Default severity');
    expectSame('true', (string) $inspection['enabled_by_default'], 'Fixer inspection enabled by default');
    $snapshot = [file_get_contents($phpFile), file_get_contents($profileFile), file_get_contents($freshConfig)];
    $service->calls = [];
    runCsFixerCommand($fresh, $service);
    expectSame([['config', 'bin-dir', '--absolute']], $service->calls, 'Do not reinstall custom-bin fixer');
    expectSame($snapshot, [file_get_contents($phpFile), file_get_contents($profileFile), file_get_contents($freshConfig)], 'Rerun is idempotent');

    $existing = $tmp . '/existing';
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
    $service->calls = [];
    runCsFixerCommand($existing, $service);
    expectSame([], $service->calls, 'Use existing default-bin fixer without Composer');
    expectSame($existingRules, file_get_contents($existing . '/.php-cs-fixer.php'), 'Preserve existing ruleset bytes');
    expectSame(false, file_exists($existing . '/.php-cs-fixer.dist.php'), 'Do not generate a competing ruleset');
    expectSame(false, file_exists($profiles . '/Project_Default.xml'), 'Use the selected project profile');
    $profile = simplexml_load_file($profiles . '/Custom.xml')->profile;
    expectSame('WARNING', (string) $profile->inspection_tool[0]['level'], 'Keep customized severity');
    expectSame('true', (string) $profile->inspection_tool[0]['enabled'], 'Enable the selected profile inspection');
    expectSame('false', (string) $profile->inspection_tool[1]['enabled'], 'Disable legacy Sniffer inspection');
    $settings = simplexml_load_file($profiles . '/profiles_settings.xml')->settings;
    expectSame('true', (string) $settings->option[1]['value'], 'Activate project profile');
    $php = simplexml_load_file($existing . '/.idea/php.xml');
    expectSame('keep', (string) $php->xpath('./component[@name="Unrelated"]/option/@value')[0], 'Preserve unrelated settings');
    $interpreter = $php->xpath('./component[@name="PhpCSFixer"]/phpcsfixer_settings/phpcs_fixer_by_interpreter')[0];
    expectSame('fixture', (string) $interpreter['interpreter_id'], 'Preserve existing interpreter ID');
    expectSame('$PROJECT_DIR$/vendor/bin/php-cs-fixer', (string) $interpreter['tool_path'], 'Update existing default interpreter');

    $failed = $tmp . '/failed';
    mkdir($failed . '/.idea', recursive: true);
    Filesystem::write($failed . '/composer.json', '{"require-dev":{"friendsofphp/php-cs-fixer":"^3.0"}}');
    $service->calls = [];
    $service->fail = true;

    try {
        runCsFixerCommand($failed, $service);
        throw new LogicException('Expected an installation error.');
    } catch (RuntimeException $e) {
        expectSame('Composer failed.', $e->getMessage(), 'Report Composer failure');
    }

    expectSame(['install', '--no-progress'], $service->calls[1], 'Restore the already-declared package');
    expectSame(false, file_exists($failed . '/.idea/php.xml'), 'Do not configure PhpStorm after failed installation');
    expectSame(false, file_exists($failed . '/.php-cs-fixer.dist.php'), 'Do not generate rules after failed installation');
} finally {
    chdir($cwd);
    new SymfonyFilesystem()->remove($tmp);
}

echo "PstormCsFixerCommandTest passed.\n";
