<?php
declare(strict_types=1);

namespace KramKit\MsiInventoryDiagnostics\Test\Unit;

use KramKit\MsiInventoryDiagnostics\Model\DiagnosticInput;
use Magento\Framework\Exception\InputException;
use PHPUnit\Framework\TestCase;

final class DiagnosticInputTest extends TestCase
{
    public function testUnicodeAndQuantityBoundaries(): void
    {
        $input = new DiagnosticInput();
        self::assertSame('Café-東京-42', $input->sku('Café-東京-42'));
        self::assertSame(str_repeat('東', 64), $input->sku(str_repeat('東', 64)));
        self::assertSame(0.0001, $input->quantity('0.0001'));
        self::assertSame(99999999.9999, $input->quantity('99999999.9999'));
        self::assertSame(1.5, $input->quantity('1.5000'));
    }

    public function testInvalidInputDoesNotRoundOrNormalizeSilently(): void
    {
        $input = new DiagnosticInput();
        foreach (['sku' => ["\x00", "a\n", "bad\xff", '  ', str_repeat('é', 65)],
            'quantity' => ['0', '0.0', '-1', '+1', '1e1', '1,5', '2.00001', '100000000', 'NaN', "1\n", '']] as $method => $values
        ) {
            foreach ($values as $value) {
                try {
                    $input->$method($value);
                    self::fail('Invalid input was accepted.');
                } catch (InputException $e) {
                    self::assertNotEmpty($e->getMessage());
                }
            }
        }
    }

    public function testExactWebsiteSelectionAndComparisonLimit(): void
    {
        $input = new DiagnosticInput();
        $sites = ['base' => new \stdClass(), 'eu' => new \stdClass()];
        self::assertSame([$sites['eu']], $input->websites($sites, 'eu'));
        self::assertSame(array_values($sites), $input->websites($sites, ''));
        self::assertSame([$sites['eu']], $input->websites($sites + array_fill(1, 21, new \stdClass()), 'eu'));
        foreach ([[$sites, 'admin'], [$sites, '1'], [[], ''], [array_fill(1, 21, new \stdClass()), '']] as $args) {
            try {
                $input->websites(...$args);
                self::fail('Invalid website scope was accepted.');
            } catch (InputException $e) {
                self::assertNotEmpty($e->getMessage());
            }
        }
    }
}
