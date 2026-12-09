<?php

declare(strict_types=1);

namespace Routable\ZenCart\Tests\Unit\Payments;

use PHPUnit\Framework\Attributes\DataProvider;
use Routable\ZenCart\Payments\OrderMeta;
use Routable\ZenCart\Payments\Voucher;
use Routable\ZenCart\Tests\Fakes\FakeApi;
use Routable\ZenCart\Tests\TestCase;
use Routable\ZenCart\Vendor\Routable\Resource\Payment;

final class VoucherTest extends TestCase
{
    public const GO_LINK = 'https://go.routable.sh/go/Vq3mY2xN8bR5tK1wE7uH0aPz4LcD6sJf';

    /**
     * A voucher as the API sends it.
     *
     * @param array<string, mixed> $override
     *
     * @return array<string, mixed>
     */
    public static function voucherJson(array $override = []): array
    {
        return $override + [
            'payment_method' => 'multibanco',
            'entity' => '12345',
            'reference' => '123 456 789',
            'amount' => 4999,
            'currency' => 'EUR',
            'expires_at' => '2026-12-16T10:00:00Z',
            'url' => self::GO_LINK,
        ];
    }

    /**
     * A payment waiting on a voucher, as the API sends it.
     *
     * @param array<string, mixed> $voucher
     * @param array<string, mixed> $payment
     *
     * @return array<string, mixed>
     */
    public static function waitingJson(array $voucher = [], array $payment = []): array
    {
        return FakeApi::payment($payment + [
            'status' => 'requires_action',
            'next_action' => [
                'type' => 'voucher',
                'expires_at' => '2026-12-20T10:00:00Z',
                'voucher' => self::voucherJson($voucher),
            ],
        ]);
    }

    public function testItReadsTheVoucherAPaymentWaitsOn(): void
    {
        $voucher = Voucher::ofPayment(Payment::fromArray(self::waitingJson()));

        $this->assertNotNull($voucher);
        $this->assertSame('multibanco', $voucher->method);
        $this->assertSame('Multibanco', $voucher->methodName());
        $this->assertSame('12345', $voucher->entity);
        $this->assertSame('123 456 789', $voucher->reference);
        $this->assertSame(4999, $voucher->amount);
        $this->assertSame('49.99 EUR', $voucher->amountText());
        $this->assertSame('2026-12-16 10:00 UTC', $voucher->payBy());
        $this->assertSame(self::GO_LINK, $voucher->url);
    }

    public function testAPaymentWaitingOnAnythingElseHasNone(): void
    {
        $this->assertNull(Voucher::ofPayment(self::payment()));
        $this->assertNull(Voucher::ofPayment(self::payment(['status' => 'requires_action', 'next_action' => ['type' => 'redirect_to_url', 'expires_at' => '2026-12-20T10:00:00Z', 'redirect_to_url' => ['url' => 'https://example.com/3ds']]])));
    }

    public function testTheAmountFollowsTheCurrencysDecimals(): void
    {
        $voucher = Voucher::ofPayment(Payment::fromArray(self::waitingJson(['amount' => 5000, 'currency' => 'KRW', 'payment_method' => 'kakao_pay'])));

        $this->assertNotNull($voucher);
        $this->assertSame('5000 KRW', $voucher->amountText());
        $this->assertSame('Kakao Pay', $voucher->methodName());
    }

    public function testNoEntityIsKeptAsNone(): void
    {
        $voucher = Voucher::ofPayment(Payment::fromArray(self::waitingJson(['entity' => null])));

        $this->assertNotNull($voucher);
        $this->assertSame('', $voucher->entity);
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function unusable(): iterable
    {
        yield 'unknown method' => [['payment_method' => 'cash']];
        yield 'empty reference' => [['reference' => '']];
        yield 'markup in the reference' => [['reference' => '<b>1</b>']];
        yield 'reference too long' => [['reference' => str_repeat('1', 65)]];
        yield 'reference starting with a space' => [['reference' => ' 123']];
        yield 'letters in the entity' => [['entity' => '12a45']];
        yield 'entity too long' => [['entity' => str_repeat('1', 17)]];
        yield 'zero amount' => [['amount' => 0]];
        yield 'negative amount' => [['amount' => -1]];
        yield 'lower case currency' => [['currency' => 'eur']];
        yield 'currency too long' => [['currency' => 'EURO']];
    }

    /**
     * @param array<string, mixed> $override
     */
    #[DataProvider('unusable')]
    public function testAVoucherThatCantBeRightIsNone(array $override): void
    {
        $this->assertNull(Voucher::ofPayment(Payment::fromArray(self::waitingJson($override))));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function notGoLinks(): iterable
    {
        yield 'the gateway page' => ['https://payments.stripe.com/multibanco/voucher/abc'];
        yield 'http' => ['http://go.routable.sh/go/Vq3mY2xN8bR5tK1wE7uH0aPz4LcD6sJf'];
        yield 'javascript' => ['javascript:alert(1)'];
        yield 'with a query' => [self::GO_LINK . '?next=https://evil.example'];
        yield 'with a fragment' => [self::GO_LINK . '#x'];
        yield 'with a user' => ['https://user:pass@go.routable.sh/go/Vq3mY2xN8bR5tK1wE7uH0aPz4LcD6sJf'];
        yield 'code too short' => ['https://go.routable.sh/go/abc'];
        yield 'code too long' => ['https://go.routable.sh/go/' . str_repeat('a', 129)];
        yield 'path after the code' => [self::GO_LINK . '/more'];
        yield 'dots in the code' => ['https://go.routable.sh/go/../../Vq3mY2xN8bR5tK1wE7uH0aPz4LcD6sJf'];
        yield 'no host' => ['https:///go/Vq3mY2xN8bR5tK1wE7uH0aPz4LcD6sJf'];
        yield 'empty' => [''];
    }

    #[DataProvider('notGoLinks')]
    public function testOnlyOurGoLinkIsKept(string $url): void
    {
        $voucher = Voucher::ofPayment(Payment::fromArray(self::waitingJson(['url' => $url])));

        $this->assertNotNull($voucher, 'the details still show');
        $this->assertSame('', $voucher->url);
    }

    public function testAGoLinkOnALiteDomainIsKept(): void
    {
        $url = 'https://pay.shop-checkout.example/go/' . str_repeat('A1_-', 10);
        $voucher = Voucher::ofPayment(Payment::fromArray(self::waitingJson(['url' => $url])));

        $this->assertNotNull($voucher);
        $this->assertSame($url, $voucher->url);
    }

    public function testItIsKeptOnTheOrderAndReadBack(): void
    {
        $order = $this->order();
        $voucher = Voucher::ofPayment(Payment::fromArray(self::waitingJson()));
        $this->assertNotNull($voucher);
        $order->setMeta(OrderMeta::VOUCHER, $voucher->json());
        $order->save();

        $read = Voucher::ofOrder($this->fresh($order));

        $this->assertEquals($voucher, $read);
    }

    public function testAnOrderWithoutOneHasNone(): void
    {
        $this->assertNull(Voucher::ofOrder($this->order()));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function badlyKept(): iterable
    {
        $good = self::voucherJson(['method' => 'multibanco']);
        unset($good['payment_method']);

        yield 'not JSON' => ['{'];
        yield 'a list' => ['["multibanco"]'];
        yield 'no expiry' => [(string) json_encode(['expires_at' => ''] + $good)];
        yield 'bad expiry' => [(string) json_encode(['expires_at' => 'soon'] + $good)];
        yield 'markup reference' => [(string) json_encode(['reference' => '<script>'] + $good)];
        yield 'string amount' => [(string) json_encode(['amount' => '4999'] + $good)];
        yield 'unknown method' => [(string) json_encode(['method' => 'cash'] + $good)];
    }

    #[DataProvider('badlyKept')]
    public function testAKeptValueThatIsntAVoucherIsNone(string $kept): void
    {
        $order = $this->order();
        $order->setMeta(OrderMeta::VOUCHER, $kept);
        $order->save();

        $this->assertNull(Voucher::ofOrder($this->fresh($order)));
    }

    public function testAKeptGatewayLinkIsDroppedOnRead(): void
    {
        $kept = self::voucherJson(['method' => 'multibanco', 'url' => 'https://payments.stripe.com/voucher']);
        unset($kept['payment_method']);
        $order = $this->order();
        $order->setMeta(OrderMeta::VOUCHER, (string) json_encode($kept));
        $order->save();

        $voucher = Voucher::ofOrder($this->fresh($order));

        $this->assertNotNull($voucher);
        $this->assertSame('', $voucher->url);
    }

    public function testItExpiresAtItsTime(): void
    {
        $voucher = Voucher::ofPayment(Payment::fromArray(self::waitingJson()));
        $this->assertNotNull($voucher);

        $this->assertFalse($voucher->expired(new \DateTimeImmutable('2026-12-16T09:59:59Z')));
        $this->assertTrue($voucher->expired(new \DateTimeImmutable('2026-12-16T10:00:00Z')));
    }
}
