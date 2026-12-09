<?php

/**
 * The store's webhook address.
 */

declare(strict_types=1);

namespace Routable\ZenCart\Webhooks;

use Routable\ZenCart\Api\NotConnectedException;
use Routable\ZenCart\Payments\OrderBusyException;
use Routable\ZenCart\Settings\Settings;
use Routable\ZenCart\Support\LogContext;
use Routable\ZenCart\Support\Logger;
use Routable\ZenCart\Vendor\Routable\Exception\ApiErrorException;
use Routable\ZenCart\Vendor\Routable\Exception\ApiException;
use Routable\ZenCart\Vendor\Routable\Exception\RateLimitException;
use Routable\ZenCart\Vendor\Routable\Exception\RoutableException;
use Routable\ZenCart\Vendor\Routable\Exception\TransportException;
use Routable\ZenCart\Vendor\Routable\Resource\Event;
use Routable\ZenCart\Vendor\Routable\Webhook;

/**
 * The signature is the authentication. Verifies the raw body with {@see Webhook::constructEvent()} against the saved
 * signing secret (400 `invalid_signature` when it fails, the body isn't an event, or no secret is saved; never says
 * why), then hands the event to {@see EventHandler::handle()} and answers 200 `{received: true}`. An event of the other
 * environment (livemode) is acknowledged and ignored. When the API can't be reached for the latest state (no answer,
 * 5xx, 429) the answer is 500 `processing_failed`, so the delivery is retried; an approval that couldn't be applied yet
 * ({@see OrderBusyException}) is 409 `order_busy`, retried the same way; any other API refusal is logged and
 * acknowledged. A signed event that isn't for this store ({@see EventHandler::skips()}) is acknowledged with nothing
 * logged. With "Log webhooks" on, every other delivery logs that it was received, the signature result, then applied,
 * ignored or retried, as a summary ({@see EventHandler::summary()}), never the raw body.
 */
final class WebhookReceiver
{
    private const RECEIVED = ['received' => true];

    public function __construct(
        private readonly Settings $settings,
        private readonly Logger $logger,
        private readonly EventHandler $events,
    ) {
    }

    /**
     * Handles one delivery.
     *
     * @param string $body      The raw request body, exactly as received.
     * @param string $signature The `Webhook-Signature` header.
     * @return array{int, array<string, mixed>} The HTTP status and the JSON body to answer.
     */
    public function receive(string $body, string $signature): array
    {
        $secret = $this->settings->get(Settings::WEBHOOK_SECRET);
        if ('' === $secret) {
            $this->logReceived();
            $this->logger->warning('Webhook refused: no signing secret saved.');
            $this->logger->webhook('Webhook signature checked.', ['event' => 'webhook_signature', 'result' => 'invalid', 'reason' => 'not_configured']);

            return [400, ['code' => 'invalid_signature']];
        }

        try {
            $event = Webhook::constructEvent($body, $signature, $secret);
        } catch (\UnexpectedValueException $e) {
            $this->logReceived();
            $this->logger->warning('Webhook refused: signature or body not valid.', ['error' => get_class($e)]);
            $this->logger->webhook('Webhook signature checked.', ['event' => 'webhook_signature', 'result' => 'invalid']);

            return [400, ['code' => 'invalid_signature']];
        }

        if ($this->events->skips($event)) {
            return [200, self::RECEIVED];
        }

        $this->logReceived();
        $summary = EventHandler::summary($event);
        $this->logger->webhook('Webhook signature checked.', ['event' => 'webhook_signature', 'result' => 'valid'] + $summary);

        return LogContext::with($summary, fn (): array => $this->process($event, $summary));
    }

    /**
     * @param array<string, string> $summary
     * @return array{int, array<string, mixed>}
     */
    private function process(Event $event, array $summary): array
    {
        if ($event->livemode !== $this->settings->yes(Settings::ACCOUNT_LIVEMODE)) {
            $this->logger->info('Webhook event of the other environment ignored.', ['event_id' => $event->id]);
            $this->logOutcome('ignored', 'other_environment', $summary);

            return [200, self::RECEIVED];
        }

        try {
            $this->events->handle($event);
        } catch (OrderBusyException) {
            $this->logger->info('Webhook event not applied: the order is busy; it will be retried.', ['event_id' => $event->id]);
            $this->logOutcome('retried', 'order_busy', $summary);

            return [409, ['code' => 'order_busy']];
        } catch (TransportException | ApiErrorException | RateLimitException $e) {
            $this->logger->error('Webhook event not applied; it will be retried.', self::context($event->id, $e));
            $this->logOutcome('retried', 'api_unavailable', $summary);

            return [500, ['code' => 'processing_failed']];
        } catch (RoutableException | NotConnectedException $e) {
            $this->logger->warning('Webhook event not applied.', self::context($event->id, $e));
            $this->logOutcome('ignored', $e instanceof NotConnectedException ? 'not_connected' : 'api_refused', $summary);
        }

        return [200, self::RECEIVED];
    }

    private function logReceived(): void
    {
        $this->logger->webhook('Webhook received.', ['event' => 'webhook_received']);
    }

    /**
     * @param array<string, string> $summary
     */
    private function logOutcome(string $outcome, string $reason, array $summary): void
    {
        $this->logger->webhook('Webhook event ' . $outcome . '.', ['event' => 'webhook_outcome', 'outcome' => $outcome, 'reason' => $reason] + $summary);
    }

    /**
     * @return array<string, mixed>
     */
    private static function context(string $eventId, \Throwable $e): array
    {
        $context = ['event_id' => $eventId, 'error' => get_class($e)];
        if ($e instanceof ApiException) {
            $context['http_status'] = $e->httpStatus;
            $context['code'] = (string) $e->errorCode;
            $context['request_id'] = (string) $e->requestId;
        }

        return $context;
    }
}
