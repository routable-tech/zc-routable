<?php

declare(strict_types=1);

namespace Routable\ZenCart\Tests\Unit\Admin;

use Routable\ZenCart\Admin\ConnectionPage;
use Routable\ZenCart\Services;
use Routable\ZenCart\Settings\Settings;
use Routable\ZenCart\Tests\Fakes\FakeApi;
use Routable\ZenCart\Tests\TestCase;

/**
 * The admin's Connection and webhook page: what each button does, and what the page shows.
 */
final class ConnectionPageTest extends TestCase
{
    private const HOOK = 'https://shop.example/routable_webhook.php';
    private const NOW = 1765188000;
    private const NEW_KEY = 'sk_test_newkey456';

    private function page(): ConnectionPage
    {
        return new ConnectionPage(new Services($this->db, $this->store, $this->log, $this->urls, self::HOOK, 'en', $this->api), self::NOW);
    }

    private function disconnected(): void
    {
        foreach (Settings::pluginKeys() as $key) {
            unset($this->store->values[$key]);
        }
    }

    private function saved(string $name): string
    {
        return Settings::load($this->store)->get($name);
    }

    private function newWebhook(string $id = 'we_1'): void
    {
        $this->api->json('GET /webhook-endpoints', FakeApi::page([]));
        $this->api->json('POST /webhook-endpoints', FakeApi::webhookEndpoint(['id' => $id, 'secret' => 'whsec_new']), 201);
    }

    // Connecting.

    public function testConnectingSavesTheAccountAndSetsUpTheWebhook(): void
    {
        $this->disconnected();
        $this->api->json('GET /account', FakeApi::account());
        $this->newWebhook();

        $messages = $this->page()->handle('connect', ['endpoint' => 'api.example.com', 'secret_key' => 'sk_test_abc123', 'public_key' => '']);

        $this->assertSame([['success', 'Connected to Example Shop.']], $messages);
        $this->assertSame('acct_1', $this->saved(Settings::ACCOUNT_ID));
        $this->assertSame('we_1', $this->saved(Settings::WEBHOOK_ENDPOINT_ID));
        $this->assertSame('whsec_new', $this->saved(Settings::WEBHOOK_SECRET));
        $this->assertSame(self::HOOK, FakeApi::body($this->api->to('POST /webhook-endpoints')[0])['url']);
    }

    public function testARefusedConnectionSavesNothingAndSaysWhy(): void
    {
        $this->disconnected();
        $this->api->error('GET /account', 401, 'authentication_error', 'invalid_api_key');

        $page = $this->page();
        $messages = $page->handle('connect', ['endpoint' => 'api.example.com', 'secret_key' => 'sk_test_wrong', 'public_key' => '']);

        $this->assertSame([['error', 'This secret key was not accepted.']], $messages);
        $this->assertSame('', $this->saved(Settings::SECRET_KEY));
        $this->assertSame('api.example.com', $page->state()['form']['endpoint'], 'what was typed stays in the form');
        $this->assertCount(0, $this->api->to('POST /webhook-endpoints'));
    }

    public function testAnEmptySecretKeyKeepsTheSavedOneForTheSameEndpoint(): void
    {
        $this->api->json('GET /account', FakeApi::account());
        $this->api->json('GET /webhook-endpoints/we_1', FakeApi::webhookEndpoint());
        $this->store->values['ROUTABLE_WEBHOOK_ENDPOINT_ID'] = 'we_1';

        $this->page()->handle('connect', ['endpoint' => 'https://api.example.com', 'secret_key' => '', 'public_key' => 'pk_test_' . str_repeat('b', 32)]);

        $this->assertSame('sk_test_abc123', $this->saved(Settings::SECRET_KEY));
        $this->assertSame('pk_test_' . str_repeat('b', 32), $this->saved(Settings::PUBLIC_KEY));
        $this->assertSame('Bearer sk_test_abc123', $this->api->to('GET /account')[0]->header('Authorization'));
        $this->assertCount(0, $this->api->to('DELETE /webhook-endpoints/we_1'), 'same key: the webhook stays');
    }

    public function testAnEmptySecretKeyIsNeverSentToAnotherEndpoint(): void
    {
        $messages = $this->page()->handle('connect', ['endpoint' => 'api.other.example', 'secret_key' => '', 'public_key' => '']);

        $this->assertSame('error', $messages[0][0]);
        $this->assertSame([], $this->api->requests);
    }

    public function testANewKeyReplacesTheOldKeysWebhook(): void
    {
        $this->store->values['ROUTABLE_WEBHOOK_ENDPOINT_ID'] = 'we_old';
        $this->api->json('GET /account', FakeApi::account());
        $this->api->json('DELETE /webhook-endpoints/we_old', ['id' => 'we_old', 'object' => 'webhook_endpoint', 'deleted' => true]);
        $this->newWebhook('we_2');

        $this->page()->handle('connect', ['endpoint' => 'api.example.com', 'secret_key' => self::NEW_KEY, 'public_key' => '']);

        $this->assertCount(1, $this->api->to('DELETE /webhook-endpoints/we_old'));
        $this->assertSame('we_2', $this->saved(Settings::WEBHOOK_ENDPOINT_ID));
        $this->assertSame(self::NEW_KEY, $this->saved(Settings::SECRET_KEY));
    }

    // Routing profile and checkout brand.

    public function testThePicksAreSavedWhenTheAccountHasThem(): void
    {
        $this->api->json('GET /routing-profiles', FakeApi::page([FakeApi::routingProfile('rp_1', 'EU')]));
        $this->api->json('GET /checkout-brands', FakeApi::page([FakeApi::checkoutBrand('cb_1', 'Shop')]));

        $messages = $this->page()->handle('save', ['routing_profile' => 'rp_1', 'checkout_brand' => 'cb_1']);

        $this->assertSame([['success', 'Saved.']], $messages);
        $this->assertSame('rp_1', $this->saved(Settings::ROUTING_PROFILE));
        $this->assertSame('cb_1', $this->saved(Settings::CHECKOUT_BRAND));
    }

    public function testAPickTheAccountDoesNotHaveIsRefused(): void
    {
        $this->api->json('GET /routing-profiles', FakeApi::page([FakeApi::routingProfile('rp_1', 'EU')]));
        $this->api->json('GET /checkout-brands', FakeApi::page([]));

        $messages = $this->page()->handle('save', ['routing_profile' => 'rp_other', 'checkout_brand' => '']);

        $this->assertSame('error', $messages[0][0]);
        $this->assertSame('', $this->saved(Settings::ROUTING_PROFILE));
    }

    // The webhook.

    public function testTheWebhookCanBeMadeAgainOrDeleted(): void
    {
        $this->store->values['ROUTABLE_WEBHOOK_ENDPOINT_ID'] = 'we_1';
        $this->api->json('DELETE /webhook-endpoints/we_1', ['id' => 'we_1', 'object' => 'webhook_endpoint', 'deleted' => true]);
        $this->newWebhook('we_2');

        $this->assertSame([['success', 'The webhook was set up again.']], $this->page()->handle('webhook_recreate', []));
        $this->assertSame('we_2', $this->saved(Settings::WEBHOOK_ENDPOINT_ID));

        $this->api->json('DELETE /webhook-endpoints/we_2', ['id' => 'we_2', 'object' => 'webhook_endpoint', 'deleted' => true]);
        $this->assertSame([['success', 'The webhook was deleted.']], $this->page()->handle('webhook_delete', []));
        $this->assertSame('', $this->saved(Settings::WEBHOOK_ENDPOINT_ID));
    }

    // Disconnecting.

    public function testDisconnectingDeletesTheWebhookFirstThenTheKeysAndTurnsTheModuleOff(): void
    {
        $this->store->values['ROUTABLE_WEBHOOK_ENDPOINT_ID'] = 'we_1';
        $this->api->json('DELETE /webhook-endpoints/we_1', ['id' => 'we_1', 'object' => 'webhook_endpoint', 'deleted' => true]);

        $messages = $this->page()->handle('disconnect', []);

        $this->assertSame([['success', 'Disconnected.']], $messages);
        $this->assertSame('Bearer sk_test_abc123', $this->api->to('DELETE /webhook-endpoints/we_1')[0]->header('Authorization'));
        $this->assertSame('', $this->saved(Settings::SECRET_KEY));
        $this->assertSame('False', $this->saved(Settings::STATUS));
        $this->assertSame('https://api.example.com', $this->saved(Settings::ENDPOINT), 'kept to connect again');
    }

    public function testAnUnknownActionDoesNothing(): void
    {
        $this->assertSame([], $this->page()->handle('drop_tables', []));
        $this->assertSame([], $this->api->requests);
    }

    // Opening the page.

    public function testOpeningThePageChecksTheAccountOnceADayAndSetsUpAMissingWebhook(): void
    {
        $this->store->values['ROUTABLE_ACCOUNT_CHECKED_AT'] = (string) (self::NOW - 86400);
        $this->api->json('GET /account', FakeApi::account(['name' => 'Renamed', 'mode' => 'lite']));
        $this->newWebhook();

        $state = $this->page()->open();

        $this->assertSame([], $state['messages']);
        $this->assertTrue($state['connected']);
        $this->assertSame('Renamed', $state['account']);
        $this->assertSame('lite', $state['mode']);
        $this->assertFalse($state['live']);
        $this->assertSame('enabled', $state['webhook']['status']);
        $this->assertSame(self::HOOK, $state['webhook']['url']);
        $this->assertSame('redirect', $this->saved(Settings::INTEGRATION), 'Lite always redirects');
    }

    public function testThePageNeverShowsTheSecretKeyOrWebhookSecret(): void
    {
        $this->store->values['ROUTABLE_ACCOUNT_CHECKED_AT'] = (string) self::NOW;
        $this->store->values['ROUTABLE_WEBHOOK_ENDPOINT_ID'] = 'we_1';
        $this->api->json('GET /webhook-endpoints/we_1', FakeApi::webhookEndpoint());

        $state = $this->page()->open();
        $shown = (string) json_encode($state);

        $this->assertStringNotContainsString('sk_test_abc123', $shown);
        $this->assertStringNotContainsString('whsec_', $shown);
        $this->assertSame('sk_test_…c123', $state['secret_key']);
    }

    public function testAWebhookThatCannotBeSetUpSaysWhy(): void
    {
        $this->store->values['ROUTABLE_ACCOUNT_CHECKED_AT'] = (string) self::NOW;
        $this->api->json('GET /webhook-endpoints', FakeApi::page([]));
        $this->api->error('POST /webhook-endpoints', 403, 'permission_error', 'forbidden');

        $state = $this->page()->open();

        $this->assertSame([['error', "The secret key can't manage webhooks. Use a key with full access."]], $state['messages']);
        $this->assertNull($state['webhook']);
    }

    public function testADisconnectedStoreShowsTheFormOnly(): void
    {
        $this->disconnected();

        $state = $this->page()->open();

        $this->assertFalse($state['connected']);
        $this->assertNull($state['webhook']);
        $this->assertSame([], $this->api->requests);
    }
}
