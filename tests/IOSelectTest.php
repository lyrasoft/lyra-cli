<?php

declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Exception\InvalidArgumentException;
use Symfony\Component\Console\Helper\HelperSet;
use Symfony\Component\Console\Helper\QuestionHelper;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Windwalker\Console\IO;

final class IOSelectTest extends TestCase
{
    private const OPTIONS = ['local' => 'Same label', 7 => 'Same label'];

    private ArrayInput $input;
    private BufferedOutput $output;
    private IO $io;

    protected function setUp(): void
    {
        $command = new Command('test:select');
        $command->setHelperSet(new HelperSet([new QuestionHelper()]));
        $this->input = new ArrayInput([]);
        $this->output = new BufferedOutput();
        $this->io = new IO($this->input, $this->output, $command);
    }

    public function testNonInteractiveSelectionUsesDefaultWithoutPrompting(): void
    {
        $this->input->setInteractive(false);

        self::assertSame(7, $this->io->askSelect('Select?', self::OPTIONS, 7));
        self::assertNull($this->io->askSelect('Select?', self::OPTIONS));
        self::assertSame('', $this->output->fetch());
    }

    public static function invalidOptions(): iterable
    {
        yield 'empty choices' => [[]];
        yield 'unknown default' => [self::OPTIONS];
    }

    #[DataProvider('invalidOptions')]
    public function testInvalidOptionsAreRejected(array $options): void
    {
        $this->input->setInteractive(false);
        $this->expectException(InvalidArgumentException::class);
        $this->io->askSelect('Select?', $options, 'missing');
    }

    public static function numberedSelections(): iterable
    {
        yield 'retry invalid index' => ["9\n2\n", self::OPTIONS, null, 7, true];
        yield 'accept default' => ["\n", self::OPTIONS, 'local', 'local', false];
        yield 'indexed list' => ["2\n", ['First', 'Second'], 0, 1, false];
    }

    #[DataProvider('numberedSelections')]
    public function testNumberedMenuReturnsOriginalKey(
        string $answer,
        array $choices,
        string|int|null $default,
        string|int $expected,
        bool $retries,
    ): void {
        $this->input->setInteractive(true);
        $stream = fopen('php://memory', 'r+');

        try {
            fwrite($stream, $answer);
            rewind($stream);
            $this->input->setStream($stream);

            self::assertSame($expected, $this->io->askSelect('Select?', $choices, $default));
            $display = $this->output->fetch();
            self::assertStringContainsString('Select?', $display);

            if ($retries) {
                self::assertStringContainsString('Enter one of the displayed option numbers.', $display);
            }
        } finally {
            fclose($stream);
        }
    }
}
