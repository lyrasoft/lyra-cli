<?php

declare(strict_types=1);

namespace Lyrasoft\Cli\Services;

class PstormVcsScanner
{
    private const PROJECT_DIR = '$PROJECT_DIR$';

    /**
     * @return  array{added: string[], removed: string[], kept: string[]}
     */
    public function scan(string $project): array
    {
        $idea = $project . '/.idea';

        if (!is_dir($idea)) {
            throw new \RuntimeException('Open the project in PhpStorm first, then run this command from its root.');
        }

        $file = $idea . '/vcs.xml';
        $content = is_file($file) ? file_get_contents($file) : '<project version="4" />';
        $xml = simplexml_load_string($content);

        if ($xml === false) {
            throw new \RuntimeException("Invalid XML: $file");
        }

        $component = $xml->xpath('./component[@name="VcsDirectoryMappings"]')[0]
            ?? $xml->addChild('component');
        $component['name'] = 'VcsDirectoryMappings';

        $project = $this->normalize($project);
        $found = $this->findRepositories($project);
        $existing = [];
        $removed = [];
        $kept = [];

        $vendorDir = $project . '/vendor/';

        foreach ($component->xpath('./mapping') as $mapping) {
            $absolute = $this->toAbsolute((string) $mapping['directory'], $project);

            if ($absolute === $project) {
                $existing[$absolute] = true;
                continue;
            }

            $valid = str_starts_with($absolute, $vendorDir) ? isset($found[$absolute]) : file_exists($absolute);

            if (!$valid) {
                $dom = dom_import_simplexml($mapping);
                $dom->parentNode->removeChild($dom);
                $removed[] = $this->display($absolute, $project);
                continue;
            }

            $existing[$absolute] = true;
            $kept[] = $this->display($absolute, $project);
        }

        $added = [];

        foreach (array_keys($found) as $absolute) {
            if (isset($existing[$absolute])) {
                continue;
            }

            $relative = substr($absolute, strlen($project) + 1);
            $mapping = $component->addChild('mapping');
            $mapping['directory'] = self::PROJECT_DIR . '/' . $relative;
            $mapping['vcs'] = 'Git';
            $added[] = $relative;
        }

        if ($added !== [] || $removed !== []) {
            $dom = new \DOMDocument('1.0', 'UTF-8');
            $dom->preserveWhiteSpace = false;
            $dom->formatOutput = true;
            $dom->loadXML($xml->asXML());
            file_put_contents($file, $dom->saveXML());
        }

        return compact('added', 'removed', 'kept');
    }

    /**
     * @return  array<string, true>  Absolute paths of vendor repositories.
     */
    private function findRepositories(string $project): array
    {
        $found = [];

        foreach (glob($project . '/vendor/*/*', GLOB_ONLYDIR) ?: [] as $dir) {
            if (file_exists($dir . '/.git')) {
                $found[$this->normalize($dir)] = true;
            }
        }

        ksort($found);

        return $found;
    }

    private function toAbsolute(string $directory, string $project): string
    {
        $directory = $this->normalize($directory);

        if ($directory === '' || $directory === self::PROJECT_DIR) {
            return $project;
        }

        if (str_starts_with($directory, self::PROJECT_DIR . '/')) {
            return $project . substr($directory, strlen(self::PROJECT_DIR));
        }

        if (str_starts_with($directory, '/') || preg_match('#^[A-Za-z]:/#', $directory)) {
            return $directory;
        }

        return $project . '/' . $directory;
    }

    private function display(string $absolute, string $project): string
    {
        return str_starts_with($absolute, $project . '/')
            ? substr($absolute, strlen($project) + 1)
            : $absolute;
    }

    private function normalize(string $path): string
    {
        $path = rtrim(str_replace('\\', '/', $path), '/');
        $real = $path === '' ? false : realpath($path);

        return $real === false ? $path : rtrim(str_replace('\\', '/', $real), '/');
    }
}
