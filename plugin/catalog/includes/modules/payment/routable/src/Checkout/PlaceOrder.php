<?php

/**
 * Pays an order Zen Cart has created, or again from its pay page.
 */

declare(strict_types=1);

namespace Routable\ZenCart\Checkout;

use Routable\ZenCart\Orders\Orders;
use Routable\ZenCart\Payments\PaymentException;
use Routable\ZenCart\Payments\PaymentProcessor;
use Routable\ZenCart\Support\Logger;
use Routable\ZenCart\Support\Text;

/**
 * The order is read fresh; one not placed with this module is not found. {@see PaymentProcessor::process()} answers
 * where the shopper goes (the payment page, 3-D Secure, the confirming or "thank you" page). A refusal sends the
 * shopper to the order's pay page with its message; anything unexpected too, with a plain message, logged without
 * its text (which may carry a request's details).
 */
final class PlaceOrder
{
    public function __construct(
        private readonly Orders $orders,
        private readonly PaymentProcessor $processor,
        private readonly Urls $urls,
        private readonly Logger $logger,
    ) {
    }

    public function pay(int $orderId, string $cardToken, string $method): PageResult
    {
        $order = $this->orders->find($orderId);
        if (null === $order || PaymentProcessor::MODULE !== $order->paymentModule()) {
            return PageResult::notFound();
        }
        try {
            return PageResult::redirect($this->processor->process($order, $cardToken, $method));
        } catch (PaymentException $e) {
            return PageResult::redirect($this->urls->payUrl($order), $e->getMessage());
        } catch (\Throwable $e) {
            $this->logger->error('Payment could not start.', ['order_id' => $orderId, 'error' => $e::class]);

            return PageResult::redirect(
                $this->urls->payUrl($order),
                Text::get('MODULE_PAYMENT_ROUTABLE_TEXT_NOT_PROCESSED', 'Your payment could not be processed. Please try again.')
            );
        }
    }
}
