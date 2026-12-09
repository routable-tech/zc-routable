<?php

declare(strict_types=1);

namespace Routable\ZenCart\Tests\Unit\Payments;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Routable\ZenCart\Payments\Items;

final class ItemsTest extends TestCase
{
    /**
     * A checkout as Zen Cart holds it: products (prices before tax, tax as a percentage) and order totals.
     *
     * @param list<array<string, mixed>> $products
     * @param list<array{code: string, title: string, value: float|int|string}> $totals
     * @param list<string> $credits
     * @return array<string, mixed>
     */
    private static function snapshot(array $products, array $totals, array $credits = ['ot_coupon', 'ot_gv']): array
    {
        return Items::snapshot($products, $totals, $credits);
    }

    public function testProductsShippingAndTaxThatAddUp(): void
    {
        $snapshot = self::snapshot(
            [['name' => 'Tea &amp; cups', 'model' => 'TEA-1', 'qty' => 2, 'final_price' => '10.00', 'tax' => 0, 'onetime_charges' => 0]],
            [
                ['code' => 'ot_subtotal', 'title' => 'Sub-Total:', 'value' => '20.00'],
                ['code' => 'ot_shipping', 'title' => 'Flat Rate:', 'value' => '5.00'],
                ['code' => 'ot_tax', 'title' => 'VAT:', 'value' => '2.50'],
                ['code' => 'ot_total', 'title' => 'Total:', 'value' => '27.50'],
            ]
        );

        $this->assertSame(
            [
                ['name' => 'Tea & cups', 'sku' => 'TEA-1', 'quantity' => 2, 'unit_amount' => 1000],
                ['name' => 'Flat Rate', 'quantity' => 1, 'unit_amount' => 500],
                ['name' => 'VAT', 'quantity' => 1, 'unit_amount' => 250],
            ],
            Items::forOrder($snapshot, 2750, 'EUR', 1.0)
        );
    }

    public function testADiscountIsANegativeLine(): void
    {
        $snapshot = self::snapshot(
            [['name' => 'Mug', 'model' => '', 'qty' => 1, 'final_price' => '30', 'tax' => 0, 'onetime_charges' => 0]],
            [
                ['code' => 'ot_subtotal', 'title' => 'Sub-Total:', 'value' => '30'],
                ['code' => 'ot_coupon', 'title' => 'Discount Coupon: SAVE5 :', 'value' => '5'],
                ['code' => 'ot_total', 'title' => 'Total:', 'value' => '25'],
            ]
        );

        $items = Items::forOrder($snapshot, 2500, 'EUR', 1.0);

        $this->assertSame(['name' => 'Discount Coupon: SAVE5', 'quantity' => 1, 'unit_amount' => -500], $items[1]);
        $this->assertArrayNotHasKey('sku', $items[0]);
    }

    public function testPricesWithTaxWhenThatIsWhatAddsUp(): void
    {
        // Zen Cart shows prices with tax, shipping too: the shipping row already holds its tax, so lines before tax
        // plus the tax row would count it twice; the tax is inside each line instead, and the tax row is left out.
        $snapshot = self::snapshot(
            [['name' => 'Book', 'model' => 'B1', 'qty' => 1, 'final_price' => '10.00', 'tax' => 20, 'onetime_charges' => 0]],
            [
                ['code' => 'ot_subtotal', 'title' => 'Sub-Total:', 'value' => '12.00'],
                ['code' => 'ot_shipping', 'title' => 'Post:', 'value' => '6.00'],
                ['code' => 'ot_tax', 'title' => 'VAT:', 'value' => '3.00'],
                ['code' => 'ot_total', 'title' => 'Total:', 'value' => '18.00'],
            ]
        );

        $this->assertSame(
            [['name' => 'Book', 'sku' => 'B1', 'quantity' => 1, 'unit_amount' => 1200], ['name' => 'Post', 'quantity' => 1, 'unit_amount' => 600]],
            Items::forOrder($snapshot, 1800, 'EUR', 1.0)
        );
    }

    public function testInTheShoppersCurrency(): void
    {
        $snapshot = self::snapshot(
            [['name' => 'Mug', 'model' => '', 'qty' => 2, 'final_price' => '10.00', 'tax' => 0, 'onetime_charges' => 0]],
            [['code' => 'ot_subtotal', 'title' => 'Sub-Total:', 'value' => '20'], ['code' => 'ot_total', 'title' => 'Total:', 'value' => '20']]
        );

        $this->assertSame([['name' => 'Mug', 'quantity' => 2, 'unit_amount' => 850]], Items::forOrder($snapshot, 1700, 'GBP', 0.85));
    }

    /**
     * @return iterable<string, array{array<string, mixed>, int}>
     */
    public static function notSent(): iterable
    {
        $one = [['name' => 'Mug', 'model' => '', 'qty' => 1, 'final_price' => '10', 'tax' => 0, 'onetime_charges' => 0]];
        $totals = [['code' => 'ot_subtotal', 'title' => 'Sub-Total:', 'value' => '10'], ['code' => 'ot_total', 'title' => 'Total:', 'value' => '10']];
        yield 'a total that differs' => [self::snapshot($one, $totals), 1001];
        yield 'no products' => [self::snapshot([], $totals), 1000];
        yield 'an unknown fee nobody can sign' => [
            self::snapshot($one, [['code' => 'ot_subtotal', 'title' => 'S', 'value' => '10'], ['code' => 'ot_mystery', 'title' => 'M', 'value' => '1'], ['code' => 'ot_total', 'title' => 'T', 'value' => '9']]),
            900,
        ];
        yield 'too many lines' => [self::snapshot(array_fill(0, 51, ['name' => 'X', 'model' => '', 'qty' => 1, 'final_price' => '1', 'tax' => 0, 'onetime_charges' => 0]), []), 5100];
        yield 'not a snapshot' => [['lines' => 'x'], 1000];
    }

    /**
     * @param array<string, mixed> $snapshot
     */
    #[DataProvider('notSent')]
    public function testNothingWhenItDoesNotAddUpExactly(array $snapshot, int $amount): void
    {
        $this->assertSame([], Items::forOrder($snapshot, $amount, 'EUR', 1.0));
    }

    public function testAQuantityThatDoesNotDivideIsOneLine(): void
    {
        $snapshot = self::snapshot(
            [['name' => 'Cheese', 'model' => '', 'qty' => '1.5', 'final_price' => '3.33', 'tax' => 0, 'onetime_charges' => 0]],
            [['code' => 'ot_subtotal', 'title' => 'S', 'value' => '5.00'], ['code' => 'ot_total', 'title' => 'T', 'value' => '5.00']]
        );

        $this->assertSame([['name' => 'Cheese × 1.5', 'quantity' => 1, 'unit_amount' => 500]], Items::forOrder($snapshot, 500, 'EUR', 1.0));
    }

    public function testOneTimeChargesAreInTheLine(): void
    {
        $snapshot = self::snapshot(
            [['name' => 'Print', 'model' => '', 'qty' => 2, 'final_price' => '5', 'tax' => 0, 'onetime_charges' => '3']],
            [['code' => 'ot_subtotal', 'title' => 'S', 'value' => '13'], ['code' => 'ot_total', 'title' => 'T', 'value' => '13']]
        );

        $this->assertSame([['name' => 'Print × 2', 'quantity' => 1, 'unit_amount' => 1300]], Items::forOrder($snapshot, 1300, 'EUR', 1.0));
    }
}
