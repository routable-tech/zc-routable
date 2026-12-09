<?php

/**
 * The payment's customer.
 */

declare(strict_types=1);

namespace Routable\ZenCart\Payments;

use Routable\ZenCart\Db\Database;
use Routable\ZenCart\Db\Schema;
use Routable\ZenCart\Orders\Order;
use Routable\ZenCart\Settings\Settings;
use Routable\ZenCart\Vendor\Routable\Exception\ApiException;
use Routable\ZenCart\Vendor\Routable\Exception\RoutableException;
use Routable\ZenCart\Vendor\Routable\Resource\Payment;

/**
 * A shopper with an account is a customer of the connected account: the first payment makes one (`create: true`
 * with their email, name, phone and the store's IDs in metadata), and its `cus_…` is kept per account and mode
 * (`routable_customers`) and sent after. An order without a shopper account sends their email, name and phone with
 * `create: false`, so the payment page shows them. Only what's filled in is sent.
 *
 * A request the API refuses because of its customer is sent again with {@see self::next()}: a refused ID is
 * forgotten and the details sent instead; a refused field is left out; refused details send no customer. Customer
 * data never stops a payment.
 *
 * @phpstan-type CustomerParam array{create?: bool, id?: string, email?: string, name?: string, phone?: string, metadata?: array<string, string>}
 */
final class Customers
{
    private const ID_PATTERN = '/^cus_[A-Za-z0-9]{16,32}$/D';
    private const SENT_NONE = 'none';
    private const MAX_NAME = 200;
    private const MAX_PHONE = 32;
    private const MIN_PHONE_DIGITS = 5;
    private const REFUSALS = [400, 404, 422];

    public function __construct(private readonly Settings $settings, private readonly Database $db, private readonly string $site)
    {
    }

    /**
     * What to send as `customer` for a new payment of the order.
     *
     * @return CustomerParam|null
     */
    public function forOrder(Order $order): ?array
    {
        if (!$this->keeps($order)) {
            return self::notKept($order);
        }
        $id = $this->savedId($order);

        return '' === $id ? $this->details($order) : ['id' => $id];
    }

    /**
     * What to send again for the order's open payment page payment: what it was made with, so its key still answers.
     *
     * @return CustomerParam|null
     */
    public function forOpenPayment(Order $order): ?array
    {
        $raw = $order->meta(OrderMeta::CUSTOMER_SENT);
        if (self::SENT_NONE === $raw || ('' === $raw && !$this->keeps($order))) {
            return null;
        }
        $sent = '' === $raw ? null : self::readBack(json_decode($raw, true));
        if (null === $sent || (!$this->keeps($order) && !array_key_exists('create', $sent))) {
            return $this->forOrder($order);
        }
        // The shopper's email changed since: send what a new payment sends, so the API refuses the key and a new one is made.
        $email = $sent['email'] ?? null;

        return null === $email || $order->email() === $email ? $sent : $this->forOrder($order);
    }

    /**
     * Keeps what the order's payment was made with (saved with the order).
     *
     * @param CustomerParam|null $sent
     */
    public function pin(Order $order, ?array $sent): void
    {
        $order->setMeta(OrderMeta::CUSTOMER_SENT, null === $sent ? self::SENT_NONE : (string) json_encode($sent));
    }

    /**
     * Keeps the shopper's customer ID from a payment's answer.
     */
    public function remember(Order $order, Payment $payment): void
    {
        $this->rememberId($order, (string) $payment->customer);
    }

    /**
     * Keeps a shopper's customer ID.
     */
    public function rememberId(Order $order, string $id): void
    {
        if (!$this->keeps($order) || 1 !== preg_match(self::ID_PATTERN, $id) || $id === $this->savedId($order)) {
            return;
        }
        $table = $this->db->table(Schema::CUSTOMERS);
        if (0 === $this->db->execute('UPDATE ' . $table . ' SET customer_ref = ? WHERE customers_id = ? AND account_key = ?', [$id, $order->customerId(), $this->accountKey()])) {
            $this->db->insertIgnore(Schema::CUSTOMERS, ['customers_id' => $order->customerId(), 'account_key' => $this->accountKey(), 'customer_ref' => $id]);
        }
    }

    /**
     * Whether the API refused the request because of the customer sent.
     *
     * @param CustomerParam|null $sent
     */
    public function isRefusal(?array $sent, RoutableException $e): bool
    {
        if (null === $sent || !$e instanceof ApiException || !in_array($e->httpStatus, self::REFUSALS, true)) {
            return false;
        }
        $param = (string) $e->param;

        return 'customer' === $param || str_starts_with($param, 'customer.');
    }

    /**
     * What to send after the API refused the customer sent.
     *
     * @param CustomerParam $sent
     * @return CustomerParam|null
     */
    public function next(Order $order, array $sent, RoutableException $e): ?array
    {
        if (isset($sent['id'])) {
            $this->db->execute('DELETE FROM ' . $this->db->table(Schema::CUSTOMERS) . ' WHERE customers_id = ? AND account_key = ?', [$order->customerId(), $this->accountKey()]);

            return $this->details($order);
        }
        if (true !== ($sent['create'] ?? null)) {
            return null;
        }
        $customer = self::notKept($order);
        $refused = $e instanceof ApiException ? substr((string) $e->param, strlen('customer.')) : '';
        if (null !== $customer && in_array($refused, ['email', 'name', 'phone'], true)) {
            unset($customer[$refused]);
        }

        return null === $customer || ['create' => false] === $customer ? null : $customer;
    }

    /**
     * A saved `customer` read back exactly as it's sent, or null.
     *
     * @return CustomerParam|null
     */
    public static function readBack(mixed $saved): ?array
    {
        if (!is_array($saved) || [] === $saved || [] !== array_diff(array_keys($saved), ['create', 'id', 'email', 'name', 'phone', 'metadata'])) {
            return null;
        }
        $customer = [];
        if (array_key_exists('create', $saved)) {
            if (!is_bool($saved['create'])) {
                return null;
            }
            $customer['create'] = $saved['create'];
        }
        foreach (['id', 'email', 'name', 'phone'] as $field) {
            if (array_key_exists($field, $saved)) {
                if (!is_string($saved[$field])) {
                    return null;
                }
                $customer[$field] = $saved[$field];
            }
        }
        if (array_key_exists('metadata', $saved)) {
            if (!is_array($saved['metadata'])) {
                return null;
            }
            $metadata = [];
            foreach ($saved['metadata'] as $key => $text) {
                if (!is_string($key) || !is_string($text)) {
                    return null;
                }
                $metadata[$key] = $text;
            }
            $customer['metadata'] = $metadata;
        }

        return $customer;
    }

    /**
     * Whether the order's shopper is kept as a customer: they have an account and an account is connected.
     */
    private function keeps(Order $order): bool
    {
        return $order->customerId() > 0 && '' !== $this->settings->get(Settings::ACCOUNT_ID);
    }

    private function savedId(Order $order): string
    {
        $rows = $this->db->select(
            'SELECT customer_ref FROM ' . $this->db->table(Schema::CUSTOMERS) . ' WHERE customers_id = ? AND account_key = ?',
            [$order->customerId(), $this->accountKey()]
        );
        $id = (string) ($rows[0]['customer_ref'] ?? '');

        return 1 === preg_match(self::ID_PATTERN, $id) ? $id : '';
    }

    private function accountKey(): string
    {
        return $this->settings->get(Settings::ACCOUNT_ID) . '_' . ($this->settings->yes(Settings::ACCOUNT_LIVEMODE) ? 'live' : 'test');
    }

    /**
     * @return CustomerParam|null
     */
    private static function notKept(Order $order): ?array
    {
        $contact = self::contact($order);

        return [] === $contact ? null : ['create' => false] + $contact;
    }

    /**
     * @return array{email?: string, name?: string, phone?: string}
     */
    private static function contact(Order $order): array
    {
        $contact = [];
        if ('' !== $order->email()) {
            $contact['email'] = $order->email();
        }
        $name = mb_substr($order->billingName(), 0, self::MAX_NAME);
        if ('' !== $name) {
            $contact['name'] = $name;
        }
        if (self::validPhone($order->phone())) {
            $contact['phone'] = $order->phone();
        }

        return $contact;
    }

    /**
     * @return CustomerParam|null
     */
    private function details(Order $order): ?array
    {
        $contact = self::contact($order);
        if (!isset($contact['email'])) {
            return self::notKept($order);
        }

        return ['create' => true] + $contact + ['metadata' => ['zc_customer_id' => (string) $order->customerId(), 'zc_site' => $this->site]];
    }

    private static function validPhone(string $phone): bool
    {
        return strlen($phone) <= self::MAX_PHONE
            && 1 === preg_match('/^[0-9 +()\-.]+$/D', $phone)
            && strlen((string) preg_replace('/[^0-9]/', '', $phone)) >= self::MIN_PHONE_DIGITS;
    }
}
