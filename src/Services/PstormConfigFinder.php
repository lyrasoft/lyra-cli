<?php

/**
 * Part of cli project.
 *
 * @copyright  Copyright (C) 2022 __ORGANIZATION__.
 * @license    __LICENSE__
 */

declare(strict_types=1);

namespace Lyrasoft\Cli\Services;

use Windwalker\Filesystem\Filesystem;

/**
 * The PstormConfigFinder class.
 */
class PstormConfigFinder
{
    public function __construct(protected EnvironmentAccessor $environmentAccessor) {}

    public function getConfigFolder(): string
    {
        $home = $this->environmentAccessor->getUserDir();

        // @see https://www.jetbrains.com/help/phpstorm/tuning-the-ide.html#config-directory
        if ($this->environmentAccessor->isMac()) {
            $folderPatterns = [
                $home . '/Library/Preferences/PhpStorm*',
                $home . '/Library/Application Support/JetBrains/PhpStorm*',
            ];
        } elseif ($this->environmentAccessor->isWindows()) {
            $folderPatterns = [
                $home . '/.PhpStorm*/config',
                $home . '/AppData/Roaming/JetBrains/PhpStorm*',
            ];
        } else {
            throw new \RuntimeException('Only support Mac and Windows now.');
        }

        $folders = Filesystem::globAll($folderPatterns)->toArray();

        $configFolder = array_pop($folders);

        if ($configFolder === null) {
            throw new \RuntimeException('Phpstorm config folder not found.');
        }

        return $configFolder;
    }
}
