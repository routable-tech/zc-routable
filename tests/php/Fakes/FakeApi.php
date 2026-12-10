<?php

declare(strict_types=1);

namespace Routable\ZenCart\Tests\Fakes;

use Routable\ZenCart\Vendor\Routable\Exception\TransportException;
use Routable\ZenCart\Vendor\Routable\Http\HttpClient;
use Routable\ZenCart\Vendor\Routable\Http\Request;
use Routable\ZenCart\Vendor\Routable\Http\Response;

/**
 * The API, answering by route (`POST /payments`). A route with several answers gives them in turn and keeps the
 * last; a route with none answers 404. Every request is kept.
 */
final class FakeApi implements HttpClient
{
    /** @var array<string, list<Response|\Throwable>> */
    private array $routes = [];

    /** @var list<Request> */
    public array $requests = [];

    private ?\Closure $onSend = null;

    /**
     * @param array<string, mixed> $body
     */
    public function json(string $route, array $body, int $status = 200): self
    {
        $this->routes[$route][] = new Response($status, ['content-type' => 'application/json'], (string) json_encode($body));

        return $this;
    }

    /**
     * From now on a route answers this, whatever it was to answer.
     *
     * @param array<string, mixed> $body
     */
    public function now(string $route, array $body, int $status = 200): self
    {
        unset($this->routes[$route]);

        return $this->json($route, $body, $status);
    }

    public function error(string $route, int $status, string $type, string $code = 'some_code', string $param = ''): self
    {
        $error = ['type' => $type, 'code' => $code, 'message' => 'Raw API message sk_test_leak', 'request_id' => 'req_123'];

        return $this->json($route, ['error' => $error + ('' === $param ? [] : ['param' => $param])], $status);
    }

    public function unreachable(string $route): self
    {
        $this->routes[$route][] = new TransportException('Could not resolve host');

        return $this;
    }

    /**
     * The call ends with this (e.g. PHP's time limit, an \Error nothing catches).
     */
    public function throws(string $route, \Throwable $error): self
    {
        $this->routes[$route][] = $error;

        return $this;
    }

    public function serverError(string $route, int $status = 503): self
    {
        $error = ['type' => 'api_error', 'code' => 'service_unavailable', 'message' => 'Try again', 'request_id' => 'req_503'];
        $this->routes[$route][] = new Response($status, ['content-type' => 'application/json', 'retry-after' => '0'], (string) json_encode(['error' => $error]));

        return $this;
    }

    /**
     * Runs before each answer (e.g. to change the database meanwhile).
     */
    public function onSend(callable $callback): self
    {
        $this->onSend = \Closure::fromCallable($callback);

        return $this;
    }

    public function send(Request $request): Response
    {
        $this->requests[] = $request;
        if (null !== $this->onSend) {
            ($this->onSend)($request);
        }
        $path = (string) preg_replace('#^.*?/v1#', '', (string) parse_url($request->url, PHP_URL_PATH));
        $route = $request->method . ' ' . $path;
        $answers = $this->routes[$route] ?? [];
        if ([] === $answers) {
            return new Response(404, [], (string) json_encode(['error' => ['type' => 'invalid_request_error', 'code' => 'not_found', 'message' => 'No route']]));
        }
        $answer = $answers[0];
        if (count($answers) > 1) {
            array_shift($this->routes[$route]);
        }
        if ($answer instanceof \Throwable) {
            throw $answer;
        }

        return $answer;
    }

    /**
     * The requests to a route.
     *
     * @return list<Request>
     */
    public function to(string $route): array
    {
        return array_values(array_filter($this->requests, static function (Request $request) use ($route): bool {
            $path = (string) preg_replace('#^.*?/v1#', '', (string) parse_url($request->url, PHP_URL_PATH));

            return $request->method . ' ' . $path === $route;
        }));
    }

    /**
     * A request's JSON body.
     *
     * @return array<string, mixed>
     */
    public static function body(Request $request): array
    {
        $body = json_decode((string) $request->body, true);

        return is_array($body) ? $body : [];
    }

    public function last(): Request
    {
        $last = end($this->requests);
        if (false === $last) {
            throw new \LogicException('No request was sent.');
        }

        return $last;
    }

    /**
     * @param array<string, mixed> $override
     * @return array<string, mixed>
     */
    public static function account(array $override = []): array
    {
        return $override + ['object' => 'account', 'id' => 'acct_1', 'name' => 'Example Shop', 'mode' => 'pro', 'livemode' => false];
    }

    /**
     * @param list<array<string, mixed>> $data
     * @return array<string, mixed>
     */
    public static function page(array $data, bool $hasMore = false): array
    {
        return ['object' => 'list', 'data' => $data, 'has_more' => $hasMore];
    }

    /**
     * @param array<string, mixed> $override
     * @return array<string, mixed>
     */
    public static function payment(array $override = []): array
    {
        return $override + [
            'id' => 'pay_1',
            'object' => 'payment',
            'status' => 'requires_payment_method',
            'amount' => 1999,
            'currency' => 'EUR',
            'capture_mode' => 'automatic',
            'type' => 'one_off',
            'max_cards' => 1,
            'cards' => [],
            'attempts' => [],
            'amount_captured' => 0,
            'amount_refunded' => 0,
            'created_at' => '2026-12-08T10:00:00Z',
            'livemode' => false,
            'metadata' => ['zc_order_id' => '1', 'zc_site' => 'https://shop.example/'],
        ];
    }

    /**
     * A declined payment's fields.
     *
     * @return array<string, mixed>
     */
    public static function declined(?string $message = 'Your card was declined.'): array
    {
        return [
            'status' => 'failed',
            'failure_code' => 'hard_decline',
            'decline' => ['category' => 'hard_decline', 'advice' => 'update_card', 'code' => '05', 'message' => $message],
        ];
    }

    /**
     * @param array<string, mixed> $override
     * @return array<string, mixed>
     */
    public static function refund(array $override = []): array
    {
        return $override + [
            'id' => 're_1',
            'object' => 'refund',
            'payment_id' => 'pay_1',
            'amount' => 500,
            'currency' => 'EUR',
            'status' => 'pending',
            'created_at' => '2026-12-08T11:00:00Z',
            'livemode' => false,
            'metadata' => ['zc_order_id' => '1', 'zc_site' => 'https://shop.example/'],
        ];
    }

    /**
     * @param array<string, mixed> $override
     * @return array<string, mixed>
     */
    public static function webhookEndpoint(array $override = []): array
    {
        return $override + [
            'id' => 'we_1',
            'object' => 'webhook_endpoint',
            'url' => 'https://shop.example/routable_webhook.php',
            'enabled_events' => ['payment.succeeded', 'payment.failed', 'payment.canceled', 'payment.expired', 'payment.requires_action', 'payment.partially_paid', 'payment.late_payment', 'refund.succeeded', 'refund.failed', 'dispute.opened', 'dispute.won', 'dispute.lost'],
            'status' => 'enabled',
            'description' => 'Zen Cart',
            'created_at' => '2026-12-08T10:00:00Z',
            'livemode' => false,
            'failing_since' => null,
            'secret' => null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function routingProfile(string $id, string $name): array
    {
        return [
            'id' => $id,
            'object' => 'routing_profile',
            'name' => $name,
            'is_default' => false,
            'max_cards' => 3,
            'default_expires_in' => 1800,
            'rules' => [['name' => 'All', 'when' => new \stdClass(), 'candidates' => ['strategy' => 'priority', 'mids' => [['id' => 'mid_1']]]]],
            'cascade' => ['enabled' => false, 'max_attempts' => 1, 'time_budget_seconds' => 10, 'retry_on' => [], 'retry_on_insufficient_funds' => false, 'skip_same_acquirer' => false],
            'version' => 1,
            'updated_at' => '2026-10-01T08:00:00Z',
            'livemode' => false,
            'cascade_limits' => ['max_attempts' => 5, 'min_time_budget_seconds' => 10, 'max_time_budget_seconds' => 90],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function checkoutBrand(string $id, string $name): array
    {
        return [
            'id' => $id,
            'object' => 'checkout_brand',
            'name' => $name,
            'display_name' => $name . ' Display',
            'button_color' => null,
            'logo' => ['light' => null, 'dark' => null],
            'show_saved_cards' => false,
            'routing_profile' => null,
            'is_default' => false,
            'version' => 1,
            'created_at' => '2026-10-02T10:00:00Z',
            'updated_at' => '2026-10-02T10:00:00Z',
            'livemode' => false,
        ];
    }
}
