<?php

declare(strict_types=1);

namespace Lyrasoft\Cli\Services;

use Lyrasoft\Cli\Application;
use Windwalker\Filesystem\Filesystem;

class PstormCsFixerConfigurator
{
    private const PACKAGE = 'friendsofphp/php-cs-fixer';

    private const GIT_HOOK_URL = 'https://raw.githubusercontent.com/lyrasoft/earth/master/.githooks/pre-commit';

    public function __construct(private readonly Application $app) {}

    public function setup(string $project, bool $idea = true): string
    {
        if (!$idea) {
            $ruleset = $this->installTools($project);
            $this->ensureGitHook($project);
            $this->ensureComposerScripts($project);
            $this->ensureGitignore($project);

            return $ruleset;
        }

        $ideaDir = $project . '/.idea';

        if (!is_dir($ideaDir)) {
            throw new \RuntimeException('Open the project in PhpStorm first, then run this command from its root.');
        }

        $phpFile = $ideaDir . '/php.xml';
        $php = $this->loadXml($phpFile, '<project version="4" />');
        $profilesDir = $ideaDir . '/inspectionProfiles';
        $settingsFile = $profilesDir . '/profiles_settings.xml';
        $settings = is_file($settingsFile) ? $this->loadXml($settingsFile, '<component />') : null;
        $profileOptions = $settings->settings[0] ?? $settings;
        [$profileFile, $profileXml] = $this->loadProfile($profilesDir, $profileOptions);
        $profile = $profileXml->profile[0] ?? throw new \RuntimeException("Missing profile in $profileFile.");

        $toolPath = $this->ensureBinary($project);
        $ruleset = $this->ensureRuleset($project);
        $this->ensureGitHook($project);
        $this->ensureComposerScripts($project);
        $this->ensureGitignore($project);
        $fixer = $this->namedChild($php, 'component', 'name', 'PhpCSFixer');
        $toolSettings = $fixer->phpcsfixer_settings[0] ?? $fixer->addChild('phpcsfixer_settings');
        $configuration = $toolSettings->PhpCSFixerConfiguration[0]
            ?? $toolSettings->addChild('PhpCSFixerConfiguration');
        $configuration['tool_path'] = $toolPath;

        foreach ($toolSettings->xpath('./phpcs_fixer_by_interpreter[@asDefaultInterpreter="true"]') as $default) {
            $default['tool_path'] = $toolPath;
        }

        $options = $this->namedChild($php, 'component', 'name', 'PHPCSFixerOptionsConfiguration');
        $this->setOption($options, 'codingStandard', 'Custom');
        $this->setOption($options, 'rulesetPath', '$PROJECT_DIR$/' . $ruleset);
        $this->setOption($options, 'transferred', 'true');
        $formatter = $this->namedChild($php, 'component', 'name', 'PhpExternalFormatter');
        $this->setOption($formatter, 'externalFormatter', 'PHP_CS_FIXER');

        $inspection = $this->namedChild($profile, 'inspection_tool', 'class', 'PhpCSFixerValidationInspection');
        $inspection['enabled'] = 'true';
        $inspection['enabled_by_default'] = 'true';
        $inspection['level'] ??= 'WEAK WARNING';

        $sniffer = $profile->xpath('./inspection_tool[@class="PhpCSValidationInspection"]')[0] ?? null;

        if ($sniffer !== null) {
            $sniffer['enabled'] = 'false';
            $sniffer['enabled_by_default'] = 'false';
        }

        $this->saveXml($phpFile, $php);
        $this->saveXml($profileFile, $profileXml);

        if ($profileOptions?->xpath('./option[@name="USE_PROJECT_PROFILE"][@value="false"]')) {
            $this->setOption($profileOptions, 'USE_PROJECT_PROFILE', 'true');
            $this->saveXml($settingsFile, $settings);
        }

        return $ruleset;
    }

    private function installTools(string $project): string
    {
        $this->ensureBinary($project);

        return $this->ensureRuleset($project);
    }

    private function ensureBinary(string $project): string
    {
        $binary = $project . '/vendor/bin/php-cs-fixer';

        if (!is_file($binary)) {
            $manifest = $project . '/composer.json';

            if (!is_file($manifest)) {
                throw new \RuntimeException('Cannot install PHP CS Fixer without a composer.json in the project root.');
            }

            $binDir = trim($this->runComposer($project, ['config', 'bin-dir', '--absolute']));

            if ($binDir === '') {
                throw new \RuntimeException('Composer did not report a binary directory.');
            }

            $binary = $binDir . '/php-cs-fixer';

            if (!is_file($binary)) {
                $json = json_decode(file_get_contents($manifest), true, flags: JSON_THROW_ON_ERROR);
                $declared = isset($json['require-dev'][self::PACKAGE]) || isset($json['require'][self::PACKAGE]);

                $this->runComposer(
                    $project,
                    $declared ? ['install', '--no-progress'] : ['require', '--dev', '--no-progress', self::PACKAGE],
                    true
                );

                if (!is_file($binary)) {
                    throw new \RuntimeException("Composer did not install the PHP CS Fixer binary at $binary.");
                }
            }
        }

        $binary = str_replace('\\', '/', $binary);
        $prefix = str_replace('\\', '/', $project) . '/';

        return str_starts_with($binary, $prefix) ? '$PROJECT_DIR$/' . substr($binary, strlen($prefix)) : $binary;
    }

    protected function runComposer(string $project, array $arguments, bool $showOutput = false): string
    {
        $process = $this->app->createProcess(['composer', '--no-interaction', ...$arguments]);
        $process->setWorkingDirectory($project);
        $process->mustRun($showOutput ? $this->app->getProcessOutputCallback() : null);

        return $process->getOutput();
    }

    private function ensureGitignore(string $project): void
    {
        $file = $project . '/.gitignore';
        $contents = is_file($file) ? (string) file_get_contents($file) : '';

        foreach (preg_split('/\R/', $contents) as $line) {
            if (in_array(trim($line), ['.php-cs-fixer.cache', '/.php-cs-fixer.cache'], true)) {
                return;
            }
        }

        $separator = $contents !== '' && !str_ends_with($contents, "\n") ? "\n" : '';
        file_put_contents($file, $contents . $separator . ".php-cs-fixer.cache\n");
    }

    private function ensureComposerScripts(string $project): void
    {
        $file = $project . '/composer.json';

        if (!is_file($file)) {
            return;
        }

        $json = json_decode(file_get_contents($file), false);

        if (!$json instanceof \stdClass) {
            return;
        }

        $scripts = $json->scripts ?? new \stdClass();

        if (!$scripts instanceof \stdClass) {
            return;
        }

        $defaults = [
            'cs-check' => '@php vendor/bin/php-cs-fixer check --diff',
            'cs-fix' => '@php vendor/bin/php-cs-fixer fix',
            'prepare-hooks' => 'git config core.hooksPath .githooks',
        ];
        $changed = false;

        foreach ($defaults as $name => $command) {
            if (!isset($scripts->{$name})) {
                $scripts->{$name} = $command;
                $changed = true;
            }
        }

        if ($changed) {
            $json->scripts = $scripts;
            file_put_contents(
                $file,
                json_encode($json, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n"
            );
        }
    }

    private function ensureGitHook(string $project): void
    {
        $hook = $project . '/.githooks/pre-commit';

        if (is_file($hook)) {
            return;
        }

        $contents = $this->downloadGitHook();

        if (!str_starts_with($contents, '#!')) {
            throw new \RuntimeException('Downloaded .githooks/pre-commit is invalid.');
        }

        Filesystem::write($hook, $contents);
        chmod($hook, 0755);
    }

    protected function downloadGitHook(): string
    {
        $contents = @file_get_contents(
            self::GIT_HOOK_URL,
            false,
            stream_context_create(['http' => ['timeout' => 15]])
        );

        return is_string($contents)
            ? $contents
            : throw new \RuntimeException('Cannot download .githooks/pre-commit from ' . self::GIT_HOOK_URL);
    }

    private function ensureRuleset(string $project): string
    {
        foreach (['.php-cs-fixer.php', '.php-cs-fixer.dist.php'] as $ruleset) {
            if (is_file($project . '/' . $ruleset)) {
                return $ruleset;
            }
        }

        $ruleset = '.php-cs-fixer.dist.php';
        $template = dirname(__DIR__, 2) . '/resources/installer/php-cs-fixer.dist.php';
        $contents = file_get_contents($template);

        if ($contents === false) {
            throw new \RuntimeException('Cannot read the PHP CS Fixer ruleset template.');
        }

        Filesystem::write($project . '/' . $ruleset, $contents);

        return $ruleset;
    }

    private function loadProfile(string $dir, ?\SimpleXMLElement $settings): array
    {
        $defaultFile = $dir . '/Project_Default.xml';
        $selected = (string) ($settings?->xpath('./option[@name="PROJECT_PROFILE"]')[0]['value'] ?? '');

        if ($selected !== '') {
            foreach (Filesystem::glob($dir . '/*.xml') as $file) {
                $file = (string) $file;

                if (basename($file) === 'profiles_settings.xml') {
                    continue;
                }

                $xml = $this->loadXml($file, '<component />');
                $name = $xml->xpath('./profile/option[@name="myName"]')[0]['value'] ?? '';

                if ((string) $name === $selected) {
                    return [$file, $xml];
                }
            }

            throw new \RuntimeException("Could not find the selected project inspection profile: $selected.");
        }

        return [
            $defaultFile,
            $this->loadXml(
                $defaultFile,
                <<<'XML'
                <component name="InspectionProjectProfileManager">
                  <profile version="1.0">
                    <option name="myName" value="Project Default" />
                  </profile>
                </component>
                XML
            ),
        ];
    }

    private function loadXml(string $file, string $default): \SimpleXMLElement
    {
        if (!file_exists($file)) {
            return new \SimpleXMLElement($default, LIBXML_NOBLANKS);
        }

        $xml = simplexml_load_file($file, options: LIBXML_NONET | LIBXML_NOBLANKS | LIBXML_NOERROR | LIBXML_NOWARNING);

        return $xml === false ? throw new \RuntimeException("Cannot read PhpStorm XML: $file.") : $xml;
    }

    private function saveXml(string $file, \SimpleXMLElement $xml): void
    {
        $document = dom_import_simplexml($xml)->ownerDocument;
        $document->formatOutput = true;
        $contents = $document->saveXML();

        if ($contents === false) {
            throw new \RuntimeException("Cannot serialize PhpStorm XML: $file.");
        }

        if (!is_file($file) || file_get_contents($file) !== $contents) {
            Filesystem::write($file, $contents);
        }
    }

    private function namedChild(
        \SimpleXMLElement $parent,
        string $element,
        string $attribute,
        string $value,
    ): \SimpleXMLElement {
        $child = $parent->xpath('./' . $element . '[@' . $attribute . '="' . $value . '"]')[0] ?? null;

        if ($child === null) {
            $child = $parent->addChild($element);
            $child[$attribute] = $value;
        }

        return $child;
    }

    private function setOption(\SimpleXMLElement $parent, string $name, string $value): void
    {
        $this->namedChild($parent, 'option', 'name', $name)['value'] = $value;
    }
}
