<?php

/**
 * A Zen Cart order, as the plugin sees it.
 */

declare(strict_types=1);

namespace Routable\ZenCart\Orders;

use Routable\ZenCart\Db\Database;
use Routable\ZenCart\Db\Schema;
use Routable\ZenCart\Payments\OrderMeta;
use Routable\ZenCart\Support\Money;

/**
 * The `orders` row and the plugin's meta for it. Meta changes are kept until {@see self::save()}, which writes them
 * in one go (and records a new current payment in `routable_payments`); read the order again with
 * {@see Orders::find()} to see what other requests saved.
 *
 * Zen Cart keeps an order's total in the store's default currency with the rate it was placed at; the shopper paid
 * in `currency`, so the amount is `order_total × currency_value`, rounded to that currency's minor units.
 *
 * History: {@see self::note()} adds a row the shopper never sees (`customer_notified` -1); {@see self::changeStatus()}
 * adds one with the new status and no comment that the shopper sees in their account, then the note, hidden.
 * Both go through Zen Cart's own `zen_update_orders_history()`, so its notifiers run; neither emails the shopper.
 */
final class Order
{
    public const HISTORY_BY = 'Routable';

    /** @var array<string, string> */
    private array $changed = [];

    /** @var array<string, true> */
    private array $deleted = [];

    /**
     * @param array<string, string|null> $row  The `orders` row.
     * @param array<string, string>      $meta Its saved meta.
     */
    public function __construct(private readonly Database $db, private array $row, private array $meta)
    {
    }

    public function id(): int
    {
        return (int) ($this->row['orders_id'] ?? 0);
    }

    /**
     * The order number shoppers see.
     */
    public function number(): string
    {
        return (string) $this->id();
    }

    public function customerId(): int
    {
        return (int) ($this->row['customers_id'] ?? 0);
    }

    public function email(): string
    {
        return trim((string) ($this->row['customers_email_address'] ?? ''));
    }

    public function phone(): string
    {
        return trim((string) ($this->row['customers_telephone'] ?? ''));
    }

    public function billingName(): string
    {
        $billing = trim((string) ($this->row['billing_name'] ?? ''));

        return '' === $billing ? trim((string) ($this->row['customers_name'] ?? '')) : $billing;
    }

    /**
     * A billing address field: `street_address`, `suburb`, `city`, `postcode` or `state`.
     */
    public function billing(string $field): string
    {
        return trim((string) ($this->row['billing_' . $field] ?? ''));
    }

    /**
     * The billing country's ISO code, '' when the country isn't known.
     */
    public function billingCountry(): string
    {
        $name = $this->billing('country');
        if ('' === $name) {
            return '';
        }
        $rows = $this->db->select('SELECT countries_iso_code_2 FROM ' . $this->db->table('countries') . ' WHERE countries_name = ?', [$name]);

        return strtoupper(trim((string) ($rows[0]['countries_iso_code_2'] ?? '')));
    }

    /**
     * The payment module the order was placed with.
     */
    public function paymentModule(): string
    {
        return (string) ($this->row['payment_module_code'] ?? '');
    }

    /**
     * The shopper's currency.
     */
    public function currency(): string
    {
        return strtoupper(trim((string) ($this->row['currency'] ?? '')));
    }

    /**
     * The total in the shopper's currency, in minor units.
     *
     * @throws \InvalidArgumentException The total or rate isn't a number.
     */
    public function totalMinor(): int
    {
        $total = (string) ($this->row['order_total'] ?? '');
        $rate = (string) ($this->row['currency_value'] ?? '');
        if (!is_numeric($total) || !is_numeric($rate) || (float) $rate <= 0) {
            throw new \InvalidArgumentException('The order total is not a number.');
        }

        return Money::toMinor((float) $total * (float) $rate, $this->currency());
    }

    /**
     * The rate the order was placed at (store currency → shopper's); 1 when it isn't a usable number.
     */
    public function currencyRate(): float
    {
        $rate = (string) ($this->row['currency_value'] ?? '');

        return is_numeric($rate) && (float) $rate > 0 ? (float) $rate : 1.0;
    }

    public function statusId(): int
    {
        return (int) ($this->row['orders_status'] ?? 0);
    }

    /**
     * A meta value, '' when unset.
     */
    public function meta(string $key): string
    {
        if (isset($this->deleted[$key])) {
            return '';
        }

        return $this->changed[$key] ?? $this->meta[$key] ?? '';
    }

    public function setMeta(string $key, string $value): void
    {
        unset($this->deleted[$key]);
        $this->changed[$key] = $value;
    }

    public function deleteMeta(string $key): void
    {
        unset($this->changed[$key]);
        $this->deleted[$key] = true;
    }

    /**
     * Writes the meta changes.
     */
    public function save(): void
    {
        $id = $this->id();
        $table = $this->db->table(Schema::ORDER_META);
        foreach (array_keys($this->deleted) as $key) {
            $this->db->execute('DELETE FROM ' . $table . ' WHERE orders_id = ? AND meta_key = ?', [$id, $key]);
            unset($this->meta[$key]);
        }
        foreach ($this->changed as $key => $value) {
            if (0 === $this->db->execute('UPDATE ' . $table . ' SET meta_value = ? WHERE orders_id = ? AND meta_key = ?', [$value, $id, $key])) {
                if (!$this->db->insertIgnore(Schema::ORDER_META, ['orders_id' => $id, 'meta_key' => $key, 'meta_value' => $value])) {
                    // Same value saved by another request meanwhile (MySQL counts an unchanged row as 0 changed).
                    $this->db->execute('UPDATE ' . $table . ' SET meta_value = ? WHERE orders_id = ? AND meta_key = ?', [$value, $id, $key]);
                }
            }
            $this->meta[$key] = $value;
            if (OrderMeta::PAYMENT_ID === $key && '' !== $value) {
                $this->db->insertIgnore(Schema::PAYMENTS, ['payment_id' => $value, 'orders_id' => $id]);
            }
        }
        $this->changed = [];
        $this->deleted = [];
    }

    /**
     * The payment method the order shows, when the shopper pays again with another.
     */
    public function showPaymentMethod(string $title): void
    {
        $this->db->execute('UPDATE ' . $this->db->table('orders') . ' SET payment_method = ? WHERE orders_id = ?', [$title, $this->id()]);
    }

    /**
     * Adds a history note the shopper never sees.
     */
    public function note(string $text): void
    {
        zen_update_orders_history($this->id(), $text, self::HISTORY_BY, -1, -1);
    }

    /**
     * Moves the order to a status (the shopper sees the status, not the note) and notes why. Status 0 only notes.
     */
    public function changeStatus(int $statusId, string $note): void
    {
        if ($statusId > 0 && $statusId !== $this->statusId()) {
            zen_update_orders_history($this->id(), '', self::HISTORY_BY, $statusId, 0);
            $this->row['orders_status'] = (string) $statusId;
        }
        $this->note($note);
    }
}
