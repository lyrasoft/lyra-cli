<?php

declare(strict_types=1);

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Exception\InvalidArgumentException;
use Symfony\Component\Console\Helper\HelperSet;
use Symfony\Component\Console\Helper\QuestionHelper;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Windwalker\Console\IO;

$autoload = __DIR__ . '/../vendor/autoload.php';
if (!is_file($autoload)) {
    $autoload = __DIR__ . '/../../../autoload.php';
}
require $autoload;

function checkSelect(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$command = new Command('test:select');
$command->setHelperSet(new HelperSet([new QuestionHelper()]));
$input = new ArrayInput([]);
$output = new BufferedOutput();
$io = new IO($input, $output, $command);
$options = ['local' => 'Same label', 7 => 'Same label'];

$input->setInteractive(false);
checkSelect($io->askSelect('Select?', $options, 7) === 7, 'Non-interactive mode should return the default key.');
checkSelect($io->askSelect('Select?', $options) === null, 'Non-interactive mode should not guess a key.');
checkSelect($output->fetch() === '', 'Non-interactive mode should not display a prompt.');

foreach ([[], $options] as $invalidOptions) {
    try {
        $io->askSelect('Select?', $invalidOptions, 'missing');

        throw new RuntimeException('Invalid selections should be rejected.');
    } catch (InvalidArgumentException) {
    }
}

$input->setInteractive(true);
foreach (
    [
        ["9\n2\n", $options, null, 7],
        ["\n", $options, 'local', 'local'],
        ["2\n", ['First', 'Second'], 0, 1],
    ] as [$answer, $choices, $default, $expected]
) {
    $stream = fopen('php://memory', 'r+');

    try {
        fwrite($stream, $answer);
        rewind($stream);
        $input->setStream($stream);

        checkSelect(
            $io->askSelect('Select?', $choices, $default) === $expected,
            'The numbered menu should return the original key, not the label.'
        );
        $display = $output->fetch();
        checkSelect(str_contains($display, 'Select?'), 'The numbered menu should display the prompt.');

        if ($answer === "9\n2\n") {
            checkSelect(
                str_contains($display, 'Enter one of the displayed option numbers.'),
                'The numbered menu should reject an out-of-range answer.'
            );
        }
    } finally {
        fclose($stream);
    }
}

echo "IOSelectTest passed.\n";
