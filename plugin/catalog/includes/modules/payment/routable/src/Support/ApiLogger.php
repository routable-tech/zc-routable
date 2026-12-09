<?php

/**
 * The SDK's log events in the plugin's log.
 */

declare(strict_types=1);

namespace Routable\ZenCart\Support;

use Routable\ZenCart\Vendor\Routable\Log\LogEvent;
use Routable\ZenCart\Vendor\Routable\Log\LogEventType;
use Routable\ZenCart\Vendor\Routable\Log\Logger as SdkLogger;
use Routable\ZenCart\Vendor\Routable\Log\LogSanitizer;

/**
 * Requests and answers (bodies already sanitised by the SDK) with their payment or refund ID, status, request ID,
 * attempt and time taken.
 */
final class ApiLogger implements SdkLogger
{
    public function __construct(private readonly Logger $logger)
    {
    }

    public function log(LogEvent $event): void
    {
        $context = self::context($event);
        match ($event->type) {
            LogEventType::Request => $this->logger->request('API request.', ['event' => 'api_request'] + $context, $event->body),
            LogEventType::Response => $this->logger->response('API response.', ['event' => 'api_response'] + $context, $event->body),
            LogEventType::Error => $this->logger->apiError('API error.', ['event' => 'api_error'] + $context, $event->willRetry, $event->body),
        };
    }

    /**
     * @return array<string, scalar>
     */
    private static function context(LogEvent $event): array
    {
        $context = self::ids($event) + [
            'method' => $event->method,
            'path' => $event->path,
            'status' => $event->status,
            'request_id' => $event->requestId,
            'code' => $event->errorCode,
            'error_type' => $event->errorType,
            'attempt' => $event->attempt,
            'duration_ms' => $event->durationMs,
            'will_retry' => $event->willRetry ? true : null,
        ];

        return array_filter($context, static fn ($value): bool => null !== $value);
    }

    /**
     * @return array<string, string>
     */
    private static function ids(LogEvent $event): array
    {
        $body = $event->body ?? [];
        $object = $body['object'] ?? null;
        $id = is_string($body['id'] ?? null) && LogSanitizer::REMOVED !== $body['id'] ? $body['id'] : null;
        $parent = is_string($body['payment_id'] ?? null) && LogSanitizer::REMOVED !== $body['payment_id'] ? $body['payment_id'] : null;
        $paymentId = 1 === preg_match('#/payments/(pay_[^/]+)#', $event->path, $match) ? $match[1] : ('payment' === $object ? $id : $parent);
        $refundId = 1 === preg_match('#/refunds/(re_[^/]+)#', $event->path, $match) ? $match[1] : ('refund' === $object ? $id : null);

        return array_filter(['payment_id' => $paymentId, 'refund_id' => $refundId], static fn (?string $value): bool => null !== $value);
    }
}
