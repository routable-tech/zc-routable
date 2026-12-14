<?php

/**
 * Creates the payment for an order.
 */

declare(strict_types=1);

namespace Routable\ZenCart\Payments;

use Routable\ZenCart\Api\ClientFactory;
use Routable\ZenCart\Api\NotConnectedException;
use Routable\ZenCart\Checkout\Urls;
use Routable\ZenCart\Orders\Order;
use Routable\ZenCart\Settings\CheckoutLanguage;
use Routable\ZenCart\Settings\CheckoutMethods;
use Routable\ZenCart\Settings\Settings;
use Routable\ZenCart\Support\LogContext;
use Routable\ZenCart\Support\Logger;
use Routable\ZenCart\Support\Text;
use Routable\ZenCart\Vendor\Routable\Enum\PaymentStatus;
use Routable\ZenCart\Vendor\Routable\Enum\PayMethod;
use Routable\ZenCart\Vendor\Routable\Exception\ApiException;
use Routable\ZenCart\Vendor\Routable\Exception\ConflictException;
use Routable\ZenCart\Vendor\Routable\Exception\IdempotencyException;
use Routable\ZenCart\Vendor\Routable\Exception\InvalidRequestException;
use Routable\ZenCart\Vendor\Routable\Exception\NotFoundException;
use Routable\ZenCart\Vendor\Routable\Exception\RoutableException;
use Routable\ZenCart\Vendor\Routable\Resource\Payment;
use Routable\ZenCart\Vendor\Routable\RoutableClient;

/**
 * Pays an order Zen Cart has just created ("Awaiting payment"), under {@see OrderLock}:
 * 1. Refuses an order placed with another module, one that's paid, or one whose current payment is approved, refreshed from the API first.
 *    One still in progress (the shopper pressed Back from PayPal, or from their bank) is gone back to, never paid next to
 *    ({@see self::resume()}), unless it waits on its shopper at a method's or bank's page (`requires_action`) and they
 *    picked another way to pay: then it's cancelled where the API still lets it, else left, listed as earlier either way,
 *    and a new payment is made ({@see self::switched()}). If both are paid, the second is noted on the order, never
 *    refunded ({@see StatusSync}).
 * 2. Payment page: `POST /v1/payments` with amount, currency, `return_url` ({@see Urls::returnUrl()}), `cancel_url`
 *    ({@see Urls::payUrl()}), `locale`, routing profile and checkout brand when set, items when on and exact
 *    ({@see Items}), billing address, description, metadata (`zc_order_id`, `zc_site`); key
 *    {@see Idempotency::redirectKey()}. The same key (a replay, the same payment page) while the open payment's total
 *    and method are unchanged; otherwise it's cancelled first and a finished one left, both with the next attempt. A
 *    key the API says was used for other params moves to the next attempt once. Answers `checkout.url`.
 * 3. Card fields: the `otok_…` token (`^otok_[A-Za-z0-9]{24}$`, else a message), `card_token`, `return_url`,
 *    `sync: true`, routing profile, items, billing address, description, metadata; key
 *    {@see Idempotency::inlineKey()}. An open payment page payment of the order is cancelled first; a card fields'
 *    payment that's `declined` is left open, as the API puts this card on it and answers the same payment. Then by
 *    {@see StatusSync::apply()}: Approved → the "thank you" page; Action → `next_action.url`; Failed →
 *    {@see PaymentException} with the decline message; Pending → the confirming page.
 * Capture is automatic (the API captures after approval). Saves {@see OrderMeta} before answering.
 *
 * Lost answers (card fields): the request is saved on the order ({@see OrderMeta::PENDING_REQUEST}, with the order's
 * fingerprint) before it's sent and cleared once the API answers. The next attempt for the order replays it first,
 * with the same key and token, so a timeout, a 5xx after the retries or PHP stopping mid-call never leads to a second
 * payment. When the order's total changed since, the replayed payment never pays it ({@see self::replayedForOldTotal()}).
 * A payment whose answer never came back is also found by its webhook ({@see StatusSync::adopt()}). Every path pays the
 * order only for its own total ({@see StatusSync::pays()}).
 *
 * `customer` is {@see Customers::forOrder()}. A request the API refuses because of its customer is sent again with
 * {@see Customers::next()} under a new key, so customer data never stops a payment.
 *
 * Messages are for the shopper and never name the gateway; the order's notes are for the admin only.
 *
 * @phpstan-import-type CustomerParam from Customers
 * @phpstan-import-type Address from BillingAddress
 * @phpstan-type Line array{name: string, sku?: string, quantity: int, unit_amount: int}
 * @phpstan-type BaseParams array{amount: int, currency: string, return_url: string, description: string, metadata: array<string, string>, routing_profile?: string, items?: list<Line>, billing_address?: Address}
 * @phpstan-type InlineParams array{amount: int, currency: string, card_token: string, return_url: string, sync: true, description: string, metadata: array<string, string>, routing_profile?: string, items?: list<Line>, billing_address?: Address, customer?: CustomerParam}
 */
final class PaymentProcessor
{
    /** The module code orders paid here are placed with. */
    public const MODULE = 'routable';

    /** What a valid card fields token looks like. */
    public const TOKEN_PATTERN = '/^otok_[A-Za-z0-9]{24}$/D';

    /**
     * Statuses of a payment that may still be paid: never start another next to it, but for another way to pay picked
     * while it waits on its shopper ({@see self::switched()}).
     */
    private const IN_PROGRESS = ['processing', 'requires_action', 'requires_capture', 'partially_paid'];

    /** API codes that mean the card fields token can't be used again. */
    private const SPENT_TOKEN = ['card_token_used', 'card_token_expired', 'card_not_found'];

    /** The API's code for a key already used for a different request. */
    private const KEY_REUSED = 'idempotency_key_reused';

    private const EARLIER_KEPT = 20;

    /**
     * The most API calls one attempt makes under the order lock: the replay of a lost card fields request, the refresh
     * of the current payment ({@see self::guard()}), then on the payment page a cancel of the open payment (or, instead,
     * of one left for another way to pay: {@see self::switched()}) and five creates: three a customer is refused on ({@see Customers::next()}), one whose key the API says was used (it moves
     * to the next attempt once) and the last; card fields make one fewer (a cancel and four creates).
     */
    public const MAX_CALLS = 8;

    /**
     * How long the order lock holds if never released: every call at its slowest, plus a margin. Should the calls
     * outlast it anyway, a second attempt finds {@see OrderMeta::PENDING_REQUEST} and replays it rather than paying again.
     */
    public const LOCK_TTL = self::MAX_CALLS * ClientFactory::WORST_CASE_SECONDS + 30;

    private string $installId = '';

    /**
     * @param string $language The shopper's Zen Cart language code, for the payment page's language.
     */
    public function __construct(
        private readonly Settings $settings,
        private readonly ClientFactory $clients,
        private readonly OrderLock $locks,
        private readonly StatusSync $status,
        private readonly Urls $urls,
        private readonly Logger $logger,
        private readonly Customers $customers,
        private readonly string $language,
    ) {
    }

    /**
     * Pays an order.
     *
     * @param string $cardToken The posted `otok_…` (card fields), '' for the payment page.
     * @param string $method    What the shopper picked ({@see \Routable\ZenCart\Settings\CheckoutMethods}): `card`, a
     *                          method, or '' for the page's choice. A method besides card always goes to the payment
     *                          page; card with card fields on is the card fields.
     * @return string Where the shopper goes.
     * @throws PaymentException With a message for the shopper.
     */
    public function process(Order $order, string $cardToken = '', string $method = ''): string
    {
        $orderId = $order->id();
        if (self::MODULE !== $order->paymentModule()) {
            $this->logger->error('Payment not started: the order was placed with another module.', ['order_id' => $orderId]);

            throw new PaymentException(self::notStarted());
        }
        $inline = 'inline' === $this->settings->integration() && CheckoutMethods::isCards($this->settings, $method);
        if ($inline && 1 !== preg_match(self::TOKEN_PATTERN, $cardToken)) {
            throw new PaymentException(self::cardAgain());
        }
        if (!$this->locks->acquire($orderId, self::LOCK_TTL)) {
            throw new PaymentException(Text::get('MODULE_PAYMENT_ROUTABLE_TEXT_BEING_PAID', 'This order is being paid already.'));
        }

        try {
            return LogContext::with(['order_id' => $orderId], function () use ($order, $cardToken, $inline, $method): string {
                $replayed = $this->replayPending($order);
                if (null !== $replayed) {
                    return $replayed;
                }
                $client = $this->client($order);
                $resumed = $this->guard($client, $order, $inline ? CheckoutMethods::CARD : $method);
                if (null !== $resumed) {
                    return $resumed;
                }

                return $inline ? $this->inline($client, $order, $cardToken) : $this->redirect($client, $order, $method);
            });
        } finally {
            $this->locks->release($orderId);
        }
    }

    /**
     * Replays a card fields payment whose answer was lost, with its own key and token, before anything else: the API
     * hands back the payment that request made, or makes it now, never a second one. A payment that's approved or
     * still going answers the shopper as it would have; a failed one, or a request the API refused, lets this attempt
     * go on. Still no answer: nothing new is tried.
     *
     * @return string|null Null to go on with this attempt.
     * @throws PaymentException Still no answer, or an earlier total's payment still open.
     */
    private function replayPending(Order $order): ?string
    {
        $pending = $this->pending($order);
        if (null === $pending) {
            return null;
        }
        if (StatusSync::isPaid($order)) {
            $this->forgetPending($order);

            return null;
        }

        $this->logger->warning('Replaying a card fields payment whose answer was lost.', ['order_id' => $order->id()]);
        $payment = $this->createInline($this->client($order), $order, $pending['params'], $pending['key'], true);
        if (null === $payment) {
            return null;
        }
        if (self::fingerprintOf($order) !== $pending['fingerprint']) {
            return $this->replayedForOldTotal($order, $payment, $pending['key'], $pending['fingerprint']);
        }
        $outcome = $this->answered($order, $payment, $pending['key'], $order->meta(OrderMeta::PAYMENT_ID));
        if (Outcome::Failed === $outcome) {
            return null;
        }

        return $this->inlineAnswer($order, $payment, $outcome);
    }

    /**
     * A replayed payment made for another total than the order's now: it never pays the order.
     * - approved: listed as earlier and noted for a refund ({@see StatusSync::apply()}); this attempt goes on;
     * - failed: nothing to do; this attempt goes on;
     * - still in progress: it can't be cancelled and may yet be paid, so it becomes the order's current payment (with
     *   its own total's fingerprint); should it succeed it's let go and noted for a refund, never paid twice next to the
     *   new total. Waiting on 3-D Secure with an https `next_action.url`, the shopper is sent to finish it; otherwise
     *   they're told it's still open and {@see self::guard()} refuses new payments until it ends.
     *
     * @return string|null The 3-D Secure page, or null to go on with this attempt.
     * @throws PaymentException Still in progress with nothing the shopper can do.
     */
    private function replayedForOldTotal(Order $order, Payment $payment, string $key, string $fingerprint): ?string
    {
        $this->logger->warning('A replayed card fields payment was made for an earlier total of the order.', self::context($order, $payment));
        $outcome = PaymentStatus::Declined === $payment->status ? Outcome::Failed : StatusSync::outcomeOf($payment);
        if (Outcome::Failed === $outcome) {
            $order->save();

            return null;
        }
        if (Outcome::Approved === $outcome) {
            StatusSync::listEarlier($order, $payment->id);
            $this->status->apply($order, $payment);

            return null;
        }

        $previous = $order->meta(OrderMeta::PAYMENT_ID);
        $this->remember($order, $payment, $key, 'inline');
        $order->setMeta(OrderMeta::PAYMENT_FINGERPRINT, $fingerprint);
        $this->noteCreated($order, $payment, $previous);
        $order->save();
        $this->status->apply($order, $payment);

        $url = $payment->nextAction?->url;
        if (Outcome::Action === $outcome && is_string($url) && str_starts_with($url, 'https://')) {
            return $url;
        }

        throw new PaymentException(Text::get(
            'MODULE_PAYMENT_ROUTABLE_TEXT_EARLIER_OPEN',
            'An earlier payment for this order is still open. Please try again in about 30 minutes.'
        ));
    }

    /**
     * The order's fingerprint now, '' when its total isn't a number.
     */
    private static function fingerprintOf(Order $order): string
    {
        try {
            return Idempotency::fingerprint($order->totalMinor(), $order->currency());
        } catch (\InvalidArgumentException) {
            return '';
        }
    }

    /**
     * The order's pending card fields request.
     *
     * @return array{key: string, fingerprint: string, params: InlineParams}|null
     */
    private function pending(Order $order): ?array
    {
        $raw = $order->meta(OrderMeta::PENDING_REQUEST);
        if ('' === $raw) {
            return null;
        }
        $pending = json_decode($raw, true);
        $params = is_array($pending) && is_array($pending['params'] ?? null) ? self::replayable($pending['params']) : null;
        if (null === $params || !is_array($pending) || !is_string($pending['key'] ?? null) || '' === $pending['key']) {
            $this->logger->error('Unreadable pending card fields payment dropped.', ['order_id' => $order->id()]);
            $this->forgetPending($order);

            return null;
        }
        $fingerprint = is_string($pending['fingerprint'] ?? null) && '' !== $pending['fingerprint']
            ? $pending['fingerprint']
            : Idempotency::fingerprint($params['amount'], $params['currency']);

        return ['key' => $pending['key'], 'fingerprint' => $fingerprint, 'params' => $params];
    }

    /**
     * A saved card fields request read back exactly as {@see self::inline()} built it (same fields, same order), or
     * null when it isn't one.
     *
     * @param array<mixed> $saved
     * @return InlineParams|null
     */
    private static function replayable(array $saved): ?array
    {
        if (
            !is_int($saved['amount'] ?? null) || !is_string($saved['currency'] ?? null) || !is_string($saved['card_token'] ?? null)
            || !is_string($saved['return_url'] ?? null) || true !== ($saved['sync'] ?? null) || !is_string($saved['description'] ?? null)
            || !is_array($saved['metadata'] ?? null)
        ) {
            return null;
        }
        $metadata = [];
        foreach ($saved['metadata'] as $name => $value) {
            if (!is_string($name) || !is_string($value)) {
                return null;
            }
            $metadata[$name] = $value;
        }

        $params = [
            'amount' => $saved['amount'],
            'currency' => $saved['currency'],
            'card_token' => $saved['card_token'],
            'return_url' => $saved['return_url'],
            'sync' => true,
            'description' => $saved['description'],
            'metadata' => $metadata,
        ];
        if (array_key_exists('routing_profile', $saved)) {
            if (!is_string($saved['routing_profile'])) {
                return null;
            }
            $params['routing_profile'] = $saved['routing_profile'];
        }
        if (array_key_exists('items', $saved)) {
            $items = self::itemsBack($saved['items']);
            if (null === $items) {
                return null;
            }
            $params['items'] = $items;
        }
        if (array_key_exists('billing_address', $saved)) {
            $address = BillingAddress::readBack($saved['billing_address']);
            if (null === $address) {
                return null;
            }
            $params['billing_address'] = $address;
        }
        if (array_key_exists('customer', $saved)) {
            $customer = Customers::readBack($saved['customer']);
            if (null === $customer) {
                return null;
            }
            $params['customer'] = $customer;
        }

        return $params;
    }

    /**
     * @return list<Line>|null
     */
    private static function itemsBack(mixed $saved): ?array
    {
        if (!is_array($saved)) {
            return null;
        }
        $items = [];
        foreach ($saved as $item) {
            if (!is_array($item) || !is_string($item['name'] ?? null) || !is_int($item['quantity'] ?? null) || !is_int($item['unit_amount'] ?? null)) {
                return null;
            }
            $line = ['name' => $item['name']];
            if (array_key_exists('sku', $item)) {
                if (!is_string($item['sku'])) {
                    return null;
                }
                $line['sku'] = $item['sku'];
            }
            $line['quantity'] = $item['quantity'];
            $line['unit_amount'] = $item['unit_amount'];
            $items[] = $line;
        }

        return $items;
    }

    private function forgetPending(Order $order): void
    {
        if ('' !== $order->meta(OrderMeta::PENDING_REQUEST)) {
            $order->deleteMeta(OrderMeta::PENDING_REQUEST);
            $order->save();
        }
    }

    /**
     * Refuses an order that's paid, and takes the shopper back to a payment still in progress, unless they picked another
     * way to pay than the one it waits on them for ({@see self::switched()}): that one is let go.
     *
     * @param string $picked The way to pay picked now: `card` for the card fields, else as {@see self::process()}.
     * @return string|null Where to finish it; null when a payment can be made.
     * @throws PaymentException Refused.
     */
    private function guard(RoutableClient $client, Order $order, string $picked): ?string
    {
        $failed = Outcome::Failed === $this->status->savedOutcome($order) && StatusSync::isFailed($order);
        $payment = $failed || StatusSync::isPaid($order) ? null : $this->status->refreshPayment($order);
        if (StatusSync::isPaid($order) || (null !== $payment && Outcome::Approved === StatusSync::outcomeOn($order, $payment))) {
            throw new PaymentException(Text::get('MODULE_PAYMENT_ROUTABLE_TEXT_ALREADY_PAID', 'This order is paid already.'));
        }
        if (!in_array($order->meta(OrderMeta::PAYMENT_STATUS), self::IN_PROGRESS, true)) {
            return null;
        }
        if (null !== $payment && self::switched($order, $payment, $picked)) {
            $this->letGoForAnother($client, $order, $payment);

            return null;
        }
        $url = null === $payment ? '' : $this->resume($order, $payment);
        if ('' === $url) {
            throw new PaymentException(Text::get(
                'MODULE_PAYMENT_ROUTABLE_TEXT_IN_PROGRESS',
                'A payment for this order is still in progress. Please wait a moment and try again.'
            ));
        }
        $this->logger->info('Shopper sent back to the payment still open.', self::context($order, $payment));

        return $url;
    }

    /**
     * Whether the shopper picked another way to pay than the one the order's payment waits on them for: a method's or
     * bank's page left open (`requires_action`; a Multibanco voucher or crypto address not paid yet too). Money already
     * moving (being decided, approved, part paid) is never paid next to, whatever they picked.
     *
     * @param string $picked The way to pay picked now ({@see self::guard()}).
     */
    private static function switched(Order $order, Payment $payment, string $picked): bool
    {
        if (PaymentStatus::RequiresAction !== $payment->status) {
            return false;
        }
        $madeFor = 'inline' === $order->meta(OrderMeta::INTEGRATION) ? CheckoutMethods::CARD : $order->meta(OrderMeta::METHOD);

        return $picked !== $madeFor;
    }

    /**
     * Lets the order's payment go for another way to pay: cancelled where the API still lets it, else left as it is,
     * listed as earlier either way, so whatever it becomes is applied ({@see StatusSync}). The order keeps it as its
     * payment until the new one is made, so a new key is used.
     */
    private function letGoForAnother(RoutableClient $client, Order $order, Payment $payment): void
    {
        $cancelled = $this->cancel($client, $order, $payment->id);
        $order->note($cancelled
            ? sprintf('The shopper chose another way to pay: Routable payment %s was cancelled.', $payment->id)
            : sprintf('The shopper chose another way to pay: Routable payment %s could not be cancelled. If it is paid too, it will be noted on this order.', $payment->id));
        $this->logger->info('Shopper chose another way to pay; payment left.', ['cancelled' => $cancelled] + self::context($order, $payment));
    }

    /**
     * Where the shopper goes on with the order's payment still in progress: a payment page one's page, which carries on
     * with the method they started or lets them pick another; a card fields one's bank, waiting on 3-D Secure; the
     * confirming page for one being decided. The same way to pay picked again, or money already moving, it's the same
     * payment.
     *
     * @return string '' for nowhere: made for another total, or no link to it.
     */
    private function resume(Order $order, Payment $payment): string
    {
        if (self::fingerprintOf($order) !== $order->meta(OrderMeta::PAYMENT_FINGERPRINT)) {
            return '';
        }
        $url = 'redirect' === $order->meta(OrderMeta::INTEGRATION) ? self::checkoutUrl($order, $payment) : (string) $payment->nextAction?->url;
        if (str_starts_with($url, 'https://')) {
            return $url;
        }

        return in_array($payment->status, [PaymentStatus::Processing, PaymentStatus::RequiresCapture], true) ? $this->urls->returnUrl($order) : '';
    }

    /**
     * The link to a payment's page, '' when it isn't kept, or won't open any more: a link with a secret in it (Pro) works
     * until the page's own expiry.
     */
    private static function checkoutUrl(Order $order, Payment $payment): string
    {
        $saved = explode(' ', $order->meta(OrderMeta::CHECKOUT_URL), 2);
        $url = $saved[1] ?? '';
        if ($payment->id !== $saved[0]) {
            return '';
        }
        $expires = $payment->checkout?->expiresAt;

        return null !== $expires && str_contains($url, '#') && $expires->getTimestamp() <= time() ? '' : $url;
    }

    /**
     * A payment page payment.
     *
     * @throws PaymentException The payment couldn't be created.
     */
    private function redirect(RoutableClient $client, Order $order, string $method): string
    {
        $current = $order->meta(OrderMeta::PAYMENT_ID);
        $fingerprint = self::fingerprintOf($order);
        $attempt = max(1, (int) $order->meta(OrderMeta::ATTEMPT));
        $open = '' !== $current && StatusSync::awaitsCard($order);
        // Another method picked since (or none): the open payment's page would start the old one.
        $reuse = $open
            && 'redirect' === $order->meta(OrderMeta::INTEGRATION)
            && $fingerprint === $order->meta(OrderMeta::PAYMENT_FINGERPRINT)
            && $method === $order->meta(OrderMeta::METHOD);

        if ('' !== $current && !$reuse) {
            if ($open) {
                $this->cancel($client, $order, $current);
            }
            ++$attempt;
        }

        $params = $this->params($order);
        // The checkout's methods ({@see \Routable\ZenCart\Settings\CheckoutMethods}) are the SDK's PayMethod values.
        $payMethod = PayMethod::tryFrom($method);
        if (null !== $payMethod && PayMethod::Unknown !== $payMethod) {
            $params['payment_method'] = $payMethod->value;
        }
        if ('' !== $this->settings->get(Settings::CHECKOUT_BRAND)) {
            $params['checkout_brand'] = $this->settings->get(Settings::CHECKOUT_BRAND);
        }
        // The payment page's way back to the store (an expired page has no other). Payment page only.
        $params['cancel_url'] = $this->urls->payUrl($order);
        // The payment page's language. Card fields are told in the browser, and a card_token payment takes no locale.
        $params['locale'] = CheckoutLanguage::forCustomer($this->settings, $this->language);
        $customer = $reuse ? $this->customers->forOpenPayment($order) : $this->customers->forOrder($order);

        $keyMoved = false;
        for (;;) {
            $key = Idempotency::redirectKey($this->installId(), $order->id(), $attempt);
            unset($params['customer']);
            if (null !== $customer) {
                $params['customer'] = $customer;
            }
            try {
                $payment = $client->payments->create($params, $key);
                break;
            } catch (IdempotencyException $e) {
                if ($keyMoved) {
                    throw $this->failure($order, $e, self::notStarted());
                }
                $keyMoved = true;
                if ($reuse) {
                    $this->cancel($client, $order, $current);
                    $reuse = false;
                }
                ++$attempt;
            } catch (RoutableException $e) {
                if ($e instanceof ApiException && 'payment_method_unavailable' === $e->errorCode) {
                    throw $this->failure($order, $e, Text::get(
                        'MODULE_PAYMENT_ROUTABLE_TEXT_METHOD_UNAVAILABLE',
                        "This payment method isn't available right now. Please choose another."
                    ));
                }
                if (null === $customer || !$this->customers->isRefusal($customer, $e)) {
                    throw $this->failure($order, $e, self::notStarted());
                }
                $customer = $this->nextCustomer($order, $customer, $e);
                if ($reuse) {
                    $this->cancel($client, $order, $current);
                    $reuse = false;
                }
                ++$attempt;
            }
        }

        if ($reuse && $payment->id !== $current) {
            // The first answer under this key was forgotten and a new payment made: close the old one.
            $this->cancel($client, $order, $current);
        }
        $this->customers->remember($order, $payment);
        $this->customers->pin($order, $customer);
        $this->remember($order, $payment, $key, 'redirect');
        $order->setMeta(OrderMeta::METHOD, $method);
        $order->setMeta(OrderMeta::PAYMENT_FINGERPRINT, $fingerprint);
        $order->setMeta(OrderMeta::ATTEMPT, (string) $attempt);
        $this->noteCreated($order, $payment, $current);

        $url = $payment->checkout?->url;
        if (is_string($url) && '' !== $url) {
            $order->setMeta(OrderMeta::CHECKOUT_URL, $payment->id . ' ' . $url);
        }
        if (PaymentStatus::RequiresPaymentMethod === $payment->status && is_string($url) && str_starts_with($url, 'https://')) {
            $order->setMeta(OrderMeta::PAYMENT_STATUS, $payment->status->value);
            $order->setMeta(OrderMeta::LIVEMODE, $payment->livemode ? 'yes' : 'no');
            $order->save();
            $this->logger->info('Payment page payment ready.', self::context($order, $payment));

            return $url;
        }

        $order->save(); // The status change reads the order back: the payment must be its current one there.
        $outcome = $this->status->apply($order, $payment);
        if (Outcome::Approved === $outcome) {
            return $this->urls->success($order);
        }
        if (Outcome::Failed === $outcome) {
            throw new PaymentException(StatusSync::messageOf($payment));
        }
        if (PaymentStatus::RequiresPaymentMethod === $payment->status) {
            $this->logger->error('Payment page payment has no usable link.', self::context($order, $payment));

            throw new PaymentException(self::notStarted());
        }

        return $this->urls->returnUrl($order);
    }

    /**
     * A card fields payment.
     *
     * @param string $token The `otok_…` token, already checked.
     * @throws PaymentException Declined, or the payment couldn't be made.
     */
    private function inline(RoutableClient $client, Order $order, string $token): string
    {
        $current = $order->meta(OrderMeta::PAYMENT_ID);
        // A card fields' payment declined stays open for this card (the API joins them); a payment page one is closed first.
        if ('' !== $current && StatusSync::awaitsCard($order) && 'inline' !== $order->meta(OrderMeta::INTEGRATION)) {
            $this->cancel($client, $order, $current);
        }

        $base = $this->params($order);
        $customer = $this->customers->forOrder($order);

        for ($retry = 0;; ++$retry) {
            $params = [
                'amount' => $base['amount'],
                'currency' => $base['currency'],
                'card_token' => $token,
                'return_url' => $base['return_url'],
                'sync' => true,
            ] + $base;
            if (null !== $customer) {
                $params['customer'] = $customer;
            }
            $key = Idempotency::inlineKey($this->installId(), $order->id(), $token, $retry);

            // Saved before the call: if its answer is lost, the next attempt replays it ({@see self::replayPending()}).
            $order->setMeta(OrderMeta::PENDING_REQUEST, (string) json_encode([
                'key' => $key,
                'fingerprint' => self::fingerprintOf($order),
                'params' => $params,
            ]));
            $order->save();

            try {
                $payment = $this->createInline($client, $order, $params, $key);
                break;
            } catch (CustomerRefusedException $e) {
                $customer = null === $customer ? null : $this->nextCustomer($order, $customer, $e->refusal);
            }
        }
        if (null === $payment) {
            throw new PaymentException(self::cardAgain());
        }

        return $this->inlineAnswer($order, $payment, $this->answered($order, $payment, $key, $current));
    }

    /**
     * Sends a card fields payment. Clears {@see OrderMeta::PENDING_REQUEST} once the API answered (a payment, or a
     * refusal of the request); keeps it when nothing is known (no answer, 5xx after the retries, 401, 409, 429).
     *
     * @param InlineParams $params
     * @param bool         $replay Whether it's a lost request sent again (any refusal lets the attempt go on).
     * @return Payment|null Null when the API refused the token (spent or expired), or refused a replay.
     * @throws PaymentException          The payment couldn't be made, or nothing is known yet.
     * @throws CustomerRefusedException  The API refused its customer: send it again with another.
     */
    private function createInline(RoutableClient $client, Order $order, array $params, string $key, bool $replay = false): ?Payment
    {
        try {
            $payment = $client->payments->create($params, $key);
        } catch (RoutableException $e) {
            if (!self::refused($e)) {
                throw $this->failure($order, $e, self::notProcessed());
            }
            $this->forgetPending($order);
            $code = $e instanceof ApiException ? (string) $e->errorCode : '';
            if ($replay || self::KEY_REUSED === $code || ($e instanceof InvalidRequestException && in_array($code, self::SPENT_TOKEN, true))) {
                $this->logger->info($replay ? 'Lost card fields payment refused on replay.' : 'Card fields token refused.', ['order_id' => $order->id(), 'code' => $code]);

                return null;
            }
            if ($this->customers->isRefusal($params['customer'] ?? null, $e)) {
                throw new CustomerRefusedException($e);
            }

            throw $this->failure($order, $e, self::notProcessed());
        }
        $order->deleteMeta(OrderMeta::PENDING_REQUEST);
        $this->customers->remember($order, $payment);

        return $payment;
    }

    /**
     * Whether the API answered and refused the request, so it made no payment: a 4xx other than 401 (checked before
     * the key is looked up), 409 (the first request still running) and 429. A key already used for another request is
     * refused too: a token sent again after the shopper's customer ID was saved, and that token is spent.
     */
    private static function refused(RoutableException $e): bool
    {
        if (!$e instanceof ApiException) {
            return false;
        }

        return self::KEY_REUSED === $e->errorCode
            || ($e->httpStatus >= 400 && $e->httpStatus < 500 && !in_array($e->httpStatus, [401, 409, 429], true));
    }

    /**
     * @param CustomerParam $sent
     * @return CustomerParam|null
     */
    private function nextCustomer(Order $order, array $sent, RoutableException $e): ?array
    {
        $this->logger->info('Customer refused: sending the payment again.', ['order_id' => $order->id()] + self::errorContext($e));

        return $this->customers->next($order, $sent, $e);
    }

    /**
     * Saves a card fields payment the API answered as the order's current one, and applies it.
     */
    private function answered(Order $order, Payment $payment, string $key, string $previous): Outcome
    {
        $this->remember($order, $payment, $key, 'inline');
        $order->setMeta(OrderMeta::PAYMENT_FINGERPRINT, self::fingerprintOf($order));
        $this->noteCreated($order, $payment, $previous);
        $order->save(); // The status change reads the order back: the payment must be its current one there.
        $outcome = $this->status->apply($order, $payment);
        $this->logger->info('Card fields payment answered.', self::context($order, $payment));

        return $outcome;
    }

    /**
     * Where the shopper goes after a card fields payment.
     *
     * @throws PaymentException Declined.
     */
    private function inlineAnswer(Order $order, Payment $payment, Outcome $outcome): string
    {
        $url = $payment->nextAction?->url;

        return match ($outcome) {
            Outcome::Approved => $this->urls->success($order),
            Outcome::Failed => throw new PaymentException(StatusSync::messageOf($payment)),
            Outcome::Action => is_string($url) && str_starts_with($url, 'https://') ? $url : $this->urls->returnUrl($order),
            default => $this->urls->returnUrl($order),
        };
    }

    /**
     * What every payment of an order sends. Only what's there is sent.
     *
     * @return BaseParams
     * @throws PaymentException The total can't be paid.
     */
    private function params(Order $order): array
    {
        $currency = $order->currency();
        try {
            $amount = $order->totalMinor();
        } catch (\InvalidArgumentException) {
            $amount = 0;
        }
        if ($amount < 1) {
            $this->logger->error('Order total is not payable.', ['order_id' => $order->id()]);

            throw new PaymentException(Text::get('MODULE_PAYMENT_ROUTABLE_TEXT_NOTHING_TO_PAY', 'This order has nothing to pay.'));
        }

        $params = [
            'amount' => $amount,
            'currency' => $currency,
            'return_url' => $this->urls->returnUrl($order),
            'description' => mb_substr(Text::format('MODULE_PAYMENT_ROUTABLE_TEXT_ORDER_DESCRIPTION', 'Order %s', $order->number()), 0, 255),
            'metadata' => ['zc_order_id' => (string) $order->id(), 'zc_site' => $this->urls->site()],
        ];
        if ('' !== $this->settings->get(Settings::ROUTING_PROFILE)) {
            $params['routing_profile'] = $this->settings->get(Settings::ROUTING_PROFILE);
        }
        if ($this->settings->yes(Settings::SEND_ITEMS)) {
            $snapshot = json_decode($order->meta(OrderMeta::SNAPSHOT), true);
            $items = is_array($snapshot) ? Items::forOrder($snapshot, $amount, $currency, $order->currencyRate()) : [];
            if ([] !== $items) {
                $params['items'] = $items;
            }
        }
        $address = BillingAddress::forOrder($order);
        if (null !== $address) {
            $params['billing_address'] = $address;
        }

        return $params;
    }

    /**
     * The client for the saved connection.
     *
     * @throws PaymentException No saved connection.
     */
    private function client(Order $order): RoutableClient
    {
        try {
            return $this->clients->client();
        } catch (NotConnectedException $e) {
            $this->logger->error('Payment not started: no saved connection.', ['order_id' => $order->id()]);

            throw new PaymentException(self::notStarted(), $e);
        }
    }

    /**
     * This store's install ID, made and saved now if it's missing.
     */
    private function installId(): string
    {
        if ('' === $this->installId) {
            $this->installId = $this->settings->ensureInstallId()->installId();
        }

        return $this->installId;
    }

    /**
     * Cancels an open payment of the order and lists it as earlier. One that can't be cancelled any more is fine:
     * {@see StatusSync} sorts out whatever it became.
     *
     * @return bool Whether the API cancelled it.
     */
    private function cancel(RoutableClient $client, Order $order, string $paymentId): bool
    {
        $cancelled = false;
        try {
            $client->payments->cancel($paymentId);
            $cancelled = true;
        } catch (ConflictException | NotFoundException $e) {
            $this->logger->info('Earlier payment not cancelled.', ['code' => (string) $e->errorCode] + self::ids($order, $paymentId));
        } catch (RoutableException $e) {
            $this->logger->warning('Earlier payment not cancelled.', self::ids($order, $paymentId) + self::errorContext($e));
        }

        $canceled = StatusSync::canceled($order);
        if (!in_array($paymentId, $canceled, true)) {
            $canceled[] = $paymentId;
            $order->setMeta(OrderMeta::CANCELED_PAYMENTS, implode(',', array_slice($canceled, -self::EARLIER_KEPT)));
        }

        return $cancelled;
    }

    /**
     * Saves the payment as the order's current one.
     */
    private function remember(Order $order, Payment $payment, string $key, string $integration): void
    {
        $order->setMeta(OrderMeta::PAYMENT_ID, $payment->id);
        $order->setMeta(OrderMeta::IDEMPOTENCY_KEY, $key);
        $order->setMeta(OrderMeta::INTEGRATION, $integration);
        $order->deleteMeta(OrderMeta::CHECKOUT_URL); // The payment before's.
    }

    /**
     * A note when the payment is a new one.
     */
    private function noteCreated(Order $order, Payment $payment, string $previous): void
    {
        if ($payment->id !== $previous) {
            $order->note(sprintf('Routable payment %s started.', $payment->id));
        }
    }

    /**
     * Logs an API failure and makes the shopper's exception.
     */
    private function failure(Order $order, RoutableException $e, string $message): PaymentException
    {
        $this->logger->error('Payment not created.', ['order_id' => $order->id()] + self::errorContext($e));

        return new PaymentException($message, $e);
    }

    private static function notStarted(): string
    {
        return Text::get('MODULE_PAYMENT_ROUTABLE_TEXT_NOT_STARTED', 'Your payment could not be started. Please try again.');
    }

    private static function notProcessed(): string
    {
        return Text::get('MODULE_PAYMENT_ROUTABLE_TEXT_NOT_PROCESSED', 'Your payment could not be processed. Please try again.');
    }

    private static function cardAgain(): string
    {
        return Text::get('MODULE_PAYMENT_ROUTABLE_TEXT_CARD_AGAIN', 'Please enter your card details again.');
    }

    /**
     * Log context of an API failure: status, code, request ID; never the message or body.
     *
     * @return array<string, mixed>
     */
    private static function errorContext(RoutableException $e): array
    {
        if ($e instanceof ApiException) {
            return ['http_status' => $e->httpStatus, 'code' => (string) $e->errorCode, 'param' => (string) $e->param, 'request_id' => (string) $e->requestId];
        }

        return ['error' => get_class($e)];
    }

    /**
     * @return array<string, mixed>
     */
    private static function ids(Order $order, string $paymentId): array
    {
        return ['order_id' => $order->id(), 'payment_id' => $paymentId];
    }

    /**
     * @return array<string, mixed>
     */
    private static function context(Order $order, Payment $payment): array
    {
        return ['order_id' => $order->id(), 'payment_id' => $payment->id, 'status' => $payment->status->value];
    }
}
