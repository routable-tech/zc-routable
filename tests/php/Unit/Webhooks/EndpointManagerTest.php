<?php

declare(strict_types=1);

namespace Routable\ZenCart\Tests\Unit\Webhooks;

use PHPUnit\Framework\Attributes\DataProvider;
use Routable\ZenCart\Admin\ConnectionException;
use Routable\ZenCart\Tests\Fakes\FakeApi;
use Routable\ZenCart\Tests\TestCase;
use Routable\ZenCart\Webhooks\EndpointManager;

final class EndpointManagerTest extends TestCase
{
    private const URL = 'https://shop.example/routable_webhook.php';

    /**
     * @param array<string, string> $settings
     */
    private function manager(array $settings = [], string $url = self::URL): EndpointManager
    {
        return new EndpointManager($this->settings($settings), $this->clients(), $this->logger(), $url);
    }

    /**
     * No endpoint saved yet.
     *
     * @return array<string, string>
     */
    private static function none(): array
    {
        return ['ROUTABLE_WEBHOOK_ENDPOINT_ID' => '', 'ROUTABLE_WEBHOOK_SECRET' => ''];
    }

    /**
     * @return array<string, string>
     */
    private static function saved(string $secret = 'whsec_saved'): array
    {
        return ['ROUTABLE_WEBHOOK_ENDPOINT_ID' => 'we_1', 'ROUTABLE_WEBHOOK_SECRET' => $secret];
    }

    private function refuse(string $message, callable $work): void
    {
        try {
            $work();
            $this->fail('No refusal.');
        } catch (ConnectionException $e) {
            $this->assertSame($message, $e->getMessage());
        }
    }

    private function savedNow(): array
    {
        return [$this->store->values['ROUTABLE_WEBHOOK_ENDPOINT_ID'] ?? '', $this->store->values['ROUTABLE_WEBHOOK_SECRET'] ?? ''];
    }

    private function logText(): string
    {
        return implode("\n", array_column($this->log->lines, 1));
    }

    public function testTheEventsAreTheOnesThePluginActsOn(): void
    {
        $this->assertSame(
            ['payment.succeeded', 'payment.failed', 'payment.canceled', 'payment.expired', 'payment.requires_action', 'payment.partially_paid', 'payment.late_payment', 'refund.succeeded', 'refund.failed', 'dispute.opened', 'dispute.won', 'dispute.lost'],
            EndpointManager::EVENTS
        );
    }

    public function testAStoreNotOnHttpsIsRefusedWithoutACall(): void
    {
        $this->refuse(
            "Webhooks need your store on https. Switch the store's address to https and try again.",
            fn () => $this->manager(self::none(), 'http://shop.example/routable_webhook.php')->ensure()
        );

        $this->assertSame([], $this->api->requests);
    }

    public function testNotConnectedIsAShortMessage(): void
    {
        $this->refuse('Connect your Routable account first.', fn () => $this->manager(self::none() + ['ROUTABLE_SECRET_KEY' => ''])->ensure());
    }

    public function testCreatesTheEndpointAndSavesItsSecret(): void
    {
        $this->api->json('GET /webhook-endpoints', FakeApi::page([]));
        $this->api->json('POST /webhook-endpoints', FakeApi::webhookEndpoint(['secret' => 'whsec_new']), 201);

        $endpoint = $this->manager(self::none())->ensure();

        $this->assertSame('we_1', $endpoint->id);
        $this->assertSame(
            ['url' => self::URL, 'enabled_events' => EndpointManager::EVENTS, 'description' => 'Zen Cart'],
            FakeApi::body($this->api->last())
        );
        $this->assertSame(['we_1', 'whsec_new'], $this->savedNow());
        $this->assertStringNotContainsString('whsec_new', $this->logText());
    }

    public function testASavedEnabledEndpointAtThisUrlIsKept(): void
    {
        $this->api->json('GET /webhook-endpoints/we_1', FakeApi::webhookEndpoint());

        $this->manager(self::saved())->ensure();

        $this->assertCount(1, $this->api->requests);
        $this->assertSame(['we_1', 'whsec_saved'], $this->savedNow());
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function stale(): iterable
    {
        yield 'off' => [['status' => 'disabled']];
        yield 'another address' => [['url' => 'https://old.example/routable_webhook.php']];
        yield 'short of events' => [['enabled_events' => ['payment.succeeded']]];
    }

    /**
     * @param array<string, mixed> $fields
     */
    #[DataProvider('stale')]
    public function testAStaleSavedEndpointIsPutRightKeepingItsSecret(array $fields): void
    {
        $this->api->json('GET /webhook-endpoints/we_1', FakeApi::webhookEndpoint($fields));
        $this->api->json('PATCH /webhook-endpoints/we_1', FakeApi::webhookEndpoint());

        $this->manager(self::saved())->ensure();

        $this->assertSame(['url' => self::URL, 'enabled_events' => EndpointManager::EVENTS, 'status' => 'enabled'], FakeApi::body($this->api->last()));
        $this->assertSame(['we_1', 'whsec_saved'], $this->savedNow());
    }

    public function testAddEventsKeepsTheMerchantsOwnAndEverythingElse(): void
    {
        $this->api->json('GET /webhook-endpoints/we_1', FakeApi::webhookEndpoint(['status' => 'disabled', 'enabled_events' => ['customer.created', 'payment.succeeded']]));
        $this->api->json('PATCH /webhook-endpoints/we_1', FakeApi::webhookEndpoint());

        $this->manager(self::saved())->addEvents();

        $this->assertSame(
            ['enabled_events' => array_merge(['customer.created', 'payment.succeeded'], array_values(array_diff(EndpointManager::EVENTS, ['payment.succeeded'])))],
            FakeApi::body($this->api->last())
        );
        $this->assertSame(['we_1', 'whsec_saved'], $this->savedNow());
    }

    /**
     * @return iterable<string, array{list<string>}>
     */
    public static function complete(): iterable
    {
        yield 'all of them' => [EndpointManager::EVENTS];
        yield 'every event' => [['*']];
    }

    /**
     * @param list<string> $events
     */
    #[DataProvider('complete')]
    public function testAddEventsChangesNothingWhenNoneIsMissing(array $events): void
    {
        $this->api->json('GET /webhook-endpoints/we_1', FakeApi::webhookEndpoint(['enabled_events' => $events]));

        $this->manager(self::saved())->addEvents();

        $this->assertCount(1, $this->api->requests);
    }

    public function testAddEventsNeverMakesAnEndpoint(): void
    {
        $this->manager(self::none())->addEvents();
        $this->assertSame([], $this->api->requests, 'none saved');

        $this->api->error('GET /webhook-endpoints/we_1', 404, 'invalid_request_error');
        $this->manager(self::saved())->addEvents();
        $this->assertCount(1, $this->api->requests, 'deleted by the merchant');
    }

    public function testAddEventsRefusedIsOnlyLogged(): void
    {
        $this->api->json('GET /webhook-endpoints/we_1', FakeApi::webhookEndpoint(['enabled_events' => ['payment.succeeded']]));
        $this->api->error('PATCH /webhook-endpoints/we_1', 403, 'permission_error');

        $this->manager(self::saved())->addEvents();

        $this->assertStringContainsString('Webhook events not added', $this->logText());
        $this->manager(self::saved() + ['ROUTABLE_SECRET_KEY' => ''])->addEvents();
    }

    public function testAnEndpointTakingEveryEventIsKept(): void
    {
        $this->api->json('GET /webhook-endpoints/we_1', FakeApi::webhookEndpoint(['enabled_events' => ['*']]));

        $this->manager(self::saved())->ensure();

        $this->assertCount(1, $this->api->requests);
    }

    public function testASavedEndpointWithoutItsSecretIsRolled(): void
    {
        $this->api->json('GET /webhook-endpoints/we_1', FakeApi::webhookEndpoint());
        $this->api->json('POST /webhook-endpoints/we_1/roll-secret', FakeApi::webhookEndpoint(['secret' => 'whsec_rolled']));

        $this->manager(self::saved(''))->ensure();

        $this->assertSame(['we_1', 'whsec_rolled'], $this->savedNow());
    }

    public function testADeletedSavedEndpointIsMadeAgain(): void
    {
        $this->api->error('GET /webhook-endpoints/we_1', 404, 'invalid_request_error', 'resource_missing');
        $this->api->json('GET /webhook-endpoints', FakeApi::page([]));
        $this->api->json('POST /webhook-endpoints', FakeApi::webhookEndpoint(['id' => 'we_2', 'secret' => 'whsec_new']), 201);

        $this->manager(self::saved())->ensure();

        $this->assertSame(['we_2', 'whsec_new'], $this->savedNow());
    }

    public function testAnEndpointAlreadyAtThisAddressIsReusedWithANewSecret(): void
    {
        $this->api->json('GET /webhook-endpoints', FakeApi::page([FakeApi::webhookEndpoint(['id' => 'we_0', 'url' => 'https://other.example/x']), FakeApi::webhookEndpoint(['id' => 'we_7'])]));
        $this->api->json('POST /webhook-endpoints/we_7/roll-secret', FakeApi::webhookEndpoint(['id' => 'we_7', 'secret' => 'whsec_rolled']));

        $this->manager(self::none())->ensure();

        $this->assertSame([], $this->api->to('POST /webhook-endpoints'));
        $this->assertSame(['we_7', 'whsec_rolled'], $this->savedNow());
    }

    /**
     * @return iterable<string, array{callable(FakeApi): void, string}>
     */
    public static function failures(): iterable
    {
        yield 'no answer' => [static fn (FakeApi $api) => $api->unreachable('POST /webhook-endpoints'), 'Could not reach Routable. Please try again.'];
        yield 'key refused' => [static fn (FakeApi $api) => $api->error('POST /webhook-endpoints', 401, 'authentication_error', 'invalid_api_key'), 'The secret key was refused. Check it on the Connection page.'];
        yield 'key may not' => [static fn (FakeApi $api) => $api->error('POST /webhook-endpoints', 403, 'permission_error', 'forbidden'), "The secret key can't manage webhooks. Use a key with full access."];
        yield 'address refused' => [static fn (FakeApi $api) => $api->error('POST /webhook-endpoints', 400, 'invalid_request_error', 'invalid_url', 'url'), "Routable refused this store's webhook address. It must be public and use https."];
        yield 'too many' => [static fn (FakeApi $api) => $api->error('POST /webhook-endpoints', 400, 'invalid_request_error', 'limit_reached'), 'Routable refused the webhook endpoint. Delete an unused endpoint in your Routable dashboard and try again.'];
        yield 'anything else' => [static fn (FakeApi $api) => $api->serverError('POST /webhook-endpoints'), 'Could not set up the webhook. Please try again.'];
    }

    /**
     * @param callable(FakeApi): void $failure
     */
    #[DataProvider('failures')]
    public function testAFailureIsAShortMessageAndALogLine(callable $failure, string $message): void
    {
        $this->api->json('GET /webhook-endpoints', FakeApi::page([]));
        $failure($this->api);

        $this->refuse($message, fn () => $this->manager(self::none())->ensure());

        $this->assertNotSame([], $this->log->with('Webhook endpoint not set up.'));
        $this->assertStringNotContainsString('sk_test_leak', $this->logText());
        $this->assertSame(['', ''], $this->savedNow());
    }

    // Status.

    public function testStatusWithoutASavedEndpointIsNull(): void
    {
        $this->assertNull($this->manager(self::none())->status());
        $this->assertSame([], $this->api->requests);
    }

    public function testStatusIsTheEndpointAsTheApiHasIt(): void
    {
        $this->api->json('GET /webhook-endpoints/we_1', FakeApi::webhookEndpoint(['status' => 'disabled']));

        $this->assertSame('disabled', $this->manager(self::saved())->status()?->status->value);
    }

    public function testStatusOfADeletedEndpointIsNull(): void
    {
        $this->api->error('GET /webhook-endpoints/we_1', 404, 'invalid_request_error', 'resource_missing');

        $this->assertNull($this->manager(self::saved())->status());
    }

    public function testStatusWhenNotConnectedIsNull(): void
    {
        $this->assertNull($this->manager(self::saved() + ['ROUTABLE_SECRET_KEY' => ''])->status());
    }

    public function testStatusWithoutAnAnswerIsAMessage(): void
    {
        $this->api->unreachable('GET /webhook-endpoints/we_1');

        $this->refuse('Could not reach Routable. Please try again.', fn () => $this->manager(self::saved())->status());
    }

    // Recreate, remove, delete.

    public function testRecreateDeletesTheSavedEndpointAndMakesANewOne(): void
    {
        $this->api->json('DELETE /webhook-endpoints/we_1', ['id' => 'we_1', 'object' => 'webhook_endpoint', 'deleted' => true]);
        $this->api->json('GET /webhook-endpoints', FakeApi::page([]));
        $this->api->json('POST /webhook-endpoints', FakeApi::webhookEndpoint(['id' => 'we_2', 'secret' => 'whsec_new']), 201);

        $this->manager(self::saved())->recreate();

        $this->assertCount(1, $this->api->to('DELETE /webhook-endpoints/we_1'));
        $this->assertSame(['we_2', 'whsec_new'], $this->savedNow());
    }

    public function testRemoveDeletesTheEndpointAndClearsItsSettings(): void
    {
        $this->api->json('DELETE /webhook-endpoints/we_1', ['id' => 'we_1', 'object' => 'webhook_endpoint', 'deleted' => true]);

        $this->manager(self::saved())->remove();

        $this->assertSame(['', ''], $this->savedNow());
    }

    public function testRemovingAnEndpointAlreadyGoneClearsItsSettings(): void
    {
        $this->api->error('DELETE /webhook-endpoints/we_1', 404, 'invalid_request_error', 'resource_missing');

        $this->manager(self::saved())->remove();

        $this->assertSame(['', ''], $this->savedNow());
    }

    public function testARefusedRemoveKeepsTheSettingsAndSaysSo(): void
    {
        $this->api->error('DELETE /webhook-endpoints/we_1', 403, 'permission_error', 'forbidden');

        $this->refuse("The secret key can't manage webhooks. Use a key with full access.", fn () => $this->manager(self::saved())->remove());

        $this->assertSame(['we_1', 'whsec_saved'], $this->savedNow());
    }

    /**
     * @return iterable<string, array{callable(FakeApi): void, int}>
     */
    public static function disconnects(): iterable
    {
        yield 'deleted' => [static fn (FakeApi $api) => $api->json('DELETE /webhook-endpoints/we_1', ['id' => 'we_1', 'object' => 'webhook_endpoint', 'deleted' => true]), 0];
        yield 'gone already' => [static fn (FakeApi $api) => $api->error('DELETE /webhook-endpoints/we_1', 404, 'invalid_request_error', 'resource_missing'), 0];
        yield 'refused: logged' => [static fn (FakeApi $api) => $api->error('DELETE /webhook-endpoints/we_1', 403, 'permission_error', 'forbidden'), 1];
    }

    /**
     * @param callable(FakeApi): void $answer
     */
    #[DataProvider('disconnects')]
    public function testDisconnectingAlwaysClears(callable $answer, int $warnings): void
    {
        $answer($this->api);

        $this->manager(self::saved())->delete();

        $this->assertSame(['', ''], $this->savedNow());
        $this->assertCount($warnings, $this->log->with('Webhook endpoint not deleted at Routable; settings cleared.'));
    }

    public function testDisconnectingWithNothingSavedSendsNothing(): void
    {
        $this->manager(self::none())->delete();

        $this->assertSame([], $this->api->requests);
    }

    public function testDisconnectingWhenNotConnectedOnlyClears(): void
    {
        $this->manager(self::saved() + ['ROUTABLE_SECRET_KEY' => ''])->delete();

        $this->assertSame([], $this->api->requests);
        $this->assertSame(['', ''], $this->savedNow());
    }

    /**
     * @return iterable<string, array{string, string, int, bool}>
     */
    public static function oldConnections(): iterable
    {
        yield 'same account: the new key deletes it' => ['we_1', 'Bearer sk_test_abc123', 204, true];
        yield 'another account: the old key deletes it' => ['we_9', 'Bearer sk_test_old', 204, true];
        yield 'the old key refused' => ['we_9', 'Bearer sk_test_old', 401, false];
    }

    #[DataProvider('oldConnections')]
    public function testTheOldConnectionsEndpointIsDeletedWithTheRightKey(string $id, string $authorization, int $status, bool $deleted): void
    {
        if (204 === $status) {
            $this->api->json('DELETE /webhook-endpoints/' . $id, ['id' => $id, 'object' => 'webhook_endpoint', 'deleted' => true]);
        } else {
            $this->api->error('DELETE /webhook-endpoints/' . $id, $status, 'authentication_error', 'invalid_api_key');
        }

        $this->assertSame($deleted, $this->manager(self::saved())->deleteOld($id, 'https://api.example.com', 'sk_test_old'));

        $this->assertSame($authorization, $this->api->last()->header('Authorization'));
        $this->assertSame(['', ''], $this->savedNow());
        $this->assertStringNotContainsString('sk_test_old', $this->logText());
    }
}
