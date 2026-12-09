<?php

/**
 * Finds orders.
 */

declare(strict_types=1);

namespace Routable\ZenCart\Orders;

use Routable\ZenCart\Db\Database;
use Routable\ZenCart\Db\Schema;

/**
 * Orders by ID or by any payment made for them; always read fresh from the database.
 */
final class Orders
{
    public function __construct(private readonly Database $db)
    {
    }

    /**
     * An order, or null.
     */
    public function find(int $orderId): ?Order
    {
        if ($orderId < 1) {
            return null;
        }
        $rows = $this->db->select(
            'SELECT orders_id, customers_id, customers_name, customers_email_address, customers_telephone, billing_name, billing_street_address,'
            . ' billing_suburb, billing_city, billing_postcode, billing_state, billing_country, payment_module_code, currency, currency_value,'
            . ' order_total, orders_status FROM ' . $this->db->table('orders') . ' WHERE orders_id = ?',
            [$orderId]
        );
        if ([] === $rows) {
            return null;
        }
        $meta = [];
        foreach ($this->db->select('SELECT meta_key, meta_value FROM ' . $this->db->table(Schema::ORDER_META) . ' WHERE orders_id = ?', [$orderId]) as $row) {
            $meta[(string) $row['meta_key']] = (string) $row['meta_value'];
        }

        return new Order($this->db, $rows[0], $meta);
    }

    /**
     * The order a payment was made for (its current one or an earlier one), or null.
     */
    public function byPayment(string $paymentId): ?Order
    {
        if ('' === $paymentId) {
            return null;
        }
        $rows = $this->db->select('SELECT orders_id FROM ' . $this->db->table(Schema::PAYMENTS) . ' WHERE payment_id = ?', [$paymentId]);

        return [] === $rows ? null : $this->find((int) $rows[0]['orders_id']);
    }
}
