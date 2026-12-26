<?php
declare(strict_types=1);

namespace KramKit\MsiInventoryDiagnostics\Test\Unit;

use KramKit\MsiInventoryDiagnostics\Console\WatchlistCommand;
use KramKit\MsiInventoryDiagnostics\Model\Watchlist\Import;
use KramKit\MsiInventoryDiagnostics\Model\Watchlist\Labels;
use Magento\Framework\App\Area;
use Magento\Framework\App\State;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

class WatchlistCommandTest extends TestCase
{
    /**
     * Exercise the CLI status contract for read-only and explicit apply operations.
     *
     * @return iterable
     */
    public static function examples(): iterable
    {
        yield 'preview' => [false, 'ready', Command::SUCCESS];
        yield 'apply' => [true, 'applied', Command::SUCCESS];
        yield 'invalid' => [false, 'blocked', Command::INVALID];
        yield 'failure' => [true, 'error', Command::FAILURE];
    }

    /**
     * Route the supplied stdin resource through the Admin area and write one JSON result.
     *
     * @param bool $apply
     * @param string $status
     * @param int $exitCode
     */
    #[DataProvider('examples')]
    public function testJsonOutputAndExitCode(bool $apply, string $status, int $exitCode): void
    {
        $state = $this->createMock(State::class);
        $state->expects(self::once())->method('emulateAreaCode')->with(Area::AREA_ADMINHTML)
            ->willReturnCallback(static fn ($area, $callback) => $callback());
        $output = new BufferedOutput();
        $input = new ArrayInput($apply ? ['--json' => true, '--apply' => true] : ['--json' => true]);
        $report = [
            'schema_version' => 1, 'mode' => $apply ? 'apply' : 'preview', 'status' => $status,
            'error' => null, 'counts' => [], 'rows' => [],
        ];
        $import = $this->createMock(Import::class);
        // phpcs:ignore Magento2.Functions.DiscouragedFunction
        $stream = fopen('php://memory', 'w+');
        $input->setStream($stream);
        $import->expects(self::once())->method('execute')->with($stream, $apply)->willReturn($report);
        try {
            $command = new WatchlistCommand($state, $import, new Labels());
            self::assertSame('kramkit:msi:watchlist', $command->getName());
            self::assertSame($exitCode, $command->run($input, $output));
        } finally {
            // phpcs:ignore Magento2.Functions.DiscouragedFunction
            fclose($stream);
        }
        self::assertSame($report, json_decode($output->fetch(), true, 8, JSON_THROW_ON_ERROR));
    }
}
