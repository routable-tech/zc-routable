<?php

declare(strict_types=1);

namespace Routable\ZenCart\Tests\Unit\Payments;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Routable\ZenCart\Orders\Order;
use Routable\ZenCart\Orders\Orders;
use Routable\ZenCart\Payments\BillingAddress;
use Routable\ZenCart\Payments\Customers;
use Routable\ZenCart\Payments\OrderMeta;
use Routable\ZenCart\Settings\Settings;
use Routable\ZenCart\Tests\Fakes\SqliteDatabase;
use Routable\ZenCart\Vendor\Routable\Exception\InvalidRequestException;

final class CustomersTest extends TestCase
{
    private const SITE = 'https://shop.example/';

    private SqliteDatabase $db;

    protected function setUp(): void
    {
        $this->db = new SqliteDatabase();
    }

    /**
     * @param array<string, scalar> $fields
     */
    private function order(array $fields = []): Order
    {
        $order = (new Orders($this->db))->find($this->db->addOrder($fields));
        $this->assertNotNull($order);

        return $order;
    }

    private function customers(string $account = 'acct_1'): Customers
    {
        return new Customers(new Settings(['ROUTABLE_ACCOUNT_ID' => $account]), $this->db, self::SITE);
    }

    public function testAShopperWithAnAccountIsMadeACustomerTheFirstTime(): void
    {
        $this->assertSame(
            [
                'create' => true,
                'email' => 'ada@example.com',
                'name' => 'Ada Lovelace',
                'phone' => '+44 20 7946 0000',
                'metadata' => ['zc_customer_id' => '5', 'zc_site' => self::SITE],
            ],
            $this->customers()->forOrder($this->order())
        );
    }

    public function testThenTheirCustomerIdIsSent(): void
    {
        $customers = $this->customers();
        $customers->rememberId($this->order(), 'cus_0123456789abcdef');

        $this->assertSame(['id' => 'cus_0123456789abcdef'], $customers->forOrder($this->order()));
        $this->assertSame(['create' => true], array_intersect_key((array) $this->customers('acct_2')->forOrder($this->order()), ['create' => 1]), 'another account has its own');
    }

    public function testAGuestOrderSendsTheirDetailsWithoutMakingACustomer(): void
    {
        $this->assertSame(
            ['create' => false, 'email' => 'ada@example.com', 'name' => 'Ada Lovelace', 'phone' => '+44 20 7946 0000'],
            $this->customers()->forOrder($this->order(['customers_id' => 0]))
        );
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function phones(): iterable
    {
        yield 'international' => ['+44 20 7946 0000', true];
        yield 'too short' => ['123', false];
        yield 'letters' => ['call me', false];
        yield 'too long' => [str_repeat('1', 33), false];
    }

    #[DataProvider('phones')]
    public function testAPhoneIsSentOnlyWhenItLooksLikeOne(string $phone, bool $sent): void
    {
        $customer = $this->customers()->forOrder($this->order(['customers_id' => 0, 'customers_telephone' => $phone]));

        $this->assertSame($sent, isset($customer['phone']));
    }

    public function testARefusedIdIsForgottenAndDetailsSentInstead(): void
    {
        $customers = $this->customers();
        $order = $this->order();
        $customers->rememberId($order, 'cus_0123456789abcdef');
        $refusal = new InvalidRequestException('No such customer.', 404, 'invalid_request_error', 'resource_missing', 'customer');

        $this->assertTrue($customers->isRefusal(['id' => 'cus_0123456789abcdef'], $refusal));
        $next = $customers->next($order, ['id' => 'cus_0123456789abcdef'], $refusal);

        $this->assertSame(true, $next['create'] ?? null);
        $this->assertSame(true, $customers->forOrder($order)['create'] ?? null, 'forgotten');
    }

    public function testARefusedFieldIsLeftOutThenNothing(): void
    {
        $customers = $this->customers();
        $order = $this->order();
        $refusal = new InvalidRequestException('Bad phone.', 400, 'invalid_request_error', 'invalid_phone', 'customer.phone');

        $next = $customers->next($order, ['create' => true, 'email' => 'ada@example.com', 'phone' => 'x'], $refusal);
        $this->assertSame(['create' => false, 'email' => 'ada@example.com', 'name' => 'Ada Lovelace'], $next);

        $this->assertNull($customers->next($order, ['create' => false, 'email' => 'ada@example.com'], $refusal), 'details refused: nothing');
    }

    public function testOtherFailuresAreNotRefusals(): void
    {
        $this->assertFalse($this->customers()->isRefusal(['id' => 'cus_x'], new InvalidRequestException('Bad amount.', 400, 'invalid_request_error', 'invalid_amount', 'amount')));
        $this->assertFalse($this->customers()->isRefusal(null, new InvalidRequestException('x', 400, 'invalid_request_error', 'x', 'customer')));
    }

    public function testWhatWasSentIsPinnedAndReadBack(): void
    {
        $customers = $this->customers();
        $order = $this->order();
        $customers->pin($order, ['id' => 'cus_0123456789abcdef']);
        $order->save();

        $this->assertSame(['id' => 'cus_0123456789abcdef'], $customers->forOpenPayment($order));
        $this->assertSame('{"id":"cus_0123456789abcdef"}', $order->meta(OrderMeta::CUSTOMER_SENT));

        $customers->pin($order, null);
        $this->assertNull($customers->forOpenPayment($order));
    }

    private const DETAILS = '{"create":true,"email":"ada@example.com","name":"Ada Lovelace","phone":"+44 20 7946 0000","metadata":{"zc_customer_id":"5","zc_site":"https://shop.example/"}}';

    /**
     * What an open payment page payment is sent again with: what it was made with, unless the shopper's email
     * changed since (then what a new payment sends, so the API refuses the key and a new payment is made).
     *
     * @return iterable<string, array{int, string, string, array<string, mixed>|null}>
     */
    public static function openPayments(): iterable
    {
        $notKept = ['create' => false, 'email' => 'ada@example.com', 'name' => 'Ada Lovelace', 'phone' => '+44 20 7946 0000'];
        $details = ['create' => true, 'email' => 'ada@example.com', 'name' => 'Ada Lovelace', 'phone' => '+44 20 7946 0000', 'metadata' => ['zc_customer_id' => '5', 'zc_site' => self::SITE]];

        yield 'details, same email: as made' => [5, 'ada@example.com', self::DETAILS, $details];
        yield 'details, email changed: what a new payment sends' => [5, 'new@example.com', self::DETAILS, ['create' => true, 'email' => 'new@example.com'] + $details];
        yield 'an ID alone: as made' => [5, 'new@example.com', '{"id":"cus_0123456789abcdef"}', ['id' => 'cus_0123456789abcdef']];
        yield 'none sent: none' => [5, 'ada@example.com', 'none', null];
        yield 'nothing pinned: what a new payment sends' => [5, 'ada@example.com', '', $details];
        yield 'unreadable: what a new payment sends' => [5, 'ada@example.com', '{"id":1}', $details];
        yield 'a guest, nothing pinned: none' => [0, 'ada@example.com', '', null];
        yield 'a guest, details pinned: as made' => [0, 'ada@example.com', (string) json_encode($notKept), $notKept];
        yield 'a guest, an ID pinned: what a new payment sends' => [0, 'ada@example.com', '{"id":"cus_0123456789abcdef"}', $notKept];
    }

    /**
     * @param array<string, mixed>|null $want
     */
    #[DataProvider('openPayments')]
    public function testAnOpenPaymentIsSentAgainWithWhatItWasMadeWith(int $shopper, string $email, string $pinned, ?array $want): void
    {
        $order = $this->order(['customers_id' => $shopper, 'customers_email_address' => $email]);
        $order->setMeta(OrderMeta::CUSTOMER_SENT, $pinned);

        $this->assertSame($want, $this->customers()->forOpenPayment($order));
    }

    /**
     * @return iterable<string, array{mixed, bool}>
     */
    public static function readBack(): iterable
    {
        yield 'an id' => [['id' => 'cus_1'], true];
        yield 'details' => [['create' => false, 'email' => 'a@b.c', 'metadata' => ['k' => 'v']], true];
        yield 'an unknown field' => [['id' => 'cus_1', 'evil' => 'x'], false];
        yield 'a number for an email' => [['email' => 5], false];
        yield 'empty' => [[], false];
        yield 'not an array' => ['x', false];
    }

    #[DataProvider('readBack')]
    public function testReadBackTakesOnlyWhatItSends(mixed $saved, bool $ok): void
    {
        $this->assertSame($ok, null !== Customers::readBack($saved));
    }

    public function testTheBillingAddress(): void
    {
        $order = $this->order(['billing_street_address' => '1 Main St', 'billing_suburb' => '', 'billing_state' => 'Berlin']);

        $this->assertSame(
            ['line1' => '1 Main St', 'city' => 'Berlin', 'region' => 'Berlin', 'postal_code' => '10115', 'country' => 'DE'],
            BillingAddress::forOrder($order)
        );
        $this->assertNull(BillingAddress::forOrder($this->order(['billing_country' => 'Atlantis'])), 'no country, no address');
    }
}
