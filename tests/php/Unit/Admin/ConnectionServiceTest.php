<?php

declare(strict_types=1);

namespace Routable\ZenCart\Tests\Unit\Admin;

use PHPUnit\Framework\Attributes\DataProvider;
use Routable\ZenCart\Admin\ConnectionException;
use Routable\ZenCart\Admin\ConnectionService;
use Routable\ZenCart\Tests\Fakes\FakeApi;
use Routable\ZenCart\Tests\TestCase;

final class ConnectionServiceTest extends TestCase
{
    private const SECRET = 'sk_test_abc123';
    private const PUBLIC = 'pk_test_aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    private const NOW = 1_796_745_600;

    /**
     * @param array<string, string> $settings
     */
    private function service(array $settings = []): ConnectionService
    {
        return new ConnectionService($this->settings($settings), $this->clients(), $this->logger());
    }

    /**
     * Nothing connected yet.
     *
     * @return array<string, string>
     */
    private static function notConnected(): array
    {
        return [
            'ROUTABLE_ENDPOINT' => '',
            'ROUTABLE_SECRET_KEY' => '',
            'ROUTABLE_PUBLIC_KEY' => '',
            'ROUTABLE_ACCOUNT_ID' => '',
            'ROUTABLE_ACCOUNT_NAME' => '',
            'ROUTABLE_ACCOUNT_MODE' => '',
            'ROUTABLE_WEBHOOK_SECRET' => '',
        ];
    }

    private function saved(string $key): string
    {
        return $this->store->values[$key] ?? '';
    }

    private function refuse(string $message, string $field, callable $work): void
    {
        try {
            $work();
            $this->fail('No refusal.');
        } catch (ConnectionException $e) {
            $this->assertSame([$message, $field], [$e->getMessage(), $e->field]);
        }
    }

    // Connecting.

    public function testConnectingChecksTheKeyAndSavesTheAccount(): void
    {
        $this->api->json('GET /account', FakeApi::account());

        $info = $this->service(self::notConnected())->connect(' api.example.com ', ' ' . self::SECRET . ' ', self::PUBLIC, self::NOW);

        $this->assertSame('acct_1', $info->id);
        $this->assertSame('https://api.example.com/v1/account', $this->api->last()->url);
        $this->assertSame('Bearer ' . self::SECRET, $this->api->last()->header('Authorization'));
        foreach (
            [
                'ROUTABLE_ENDPOINT' => 'https://api.example.com',
                'ROUTABLE_SECRET_KEY' => self::SECRET,
                'ROUTABLE_PUBLIC_KEY' => self::PUBLIC,
                'ROUTABLE_ACCOUNT_ID' => 'acct_1',
                'ROUTABLE_ACCOUNT_NAME' => 'Example Shop',
                'ROUTABLE_ACCOUNT_MODE' => 'pro',
                'ROUTABLE_ACCOUNT_LIVEMODE' => 'False',
                'ROUTABLE_ACCOUNT_CHECKED_AT' => (string) self::NOW,
            ] as $key => $value
        ) {
            $this->assertSame($value, $this->saved($key), $key);
        }
    }

    public function testThePublicKeyMayBeLeftOut(): void
    {
        $this->api->json('GET /account', FakeApi::account());

        $this->service(self::notConnected())->connect('api.example.com', self::SECRET, '', self::NOW);

        $this->assertSame('', $this->saved('ROUTABLE_PUBLIC_KEY'));
    }

    /**
     * @return iterable<string, array{string, string, string, string, string}>
     */
    public static function badInput(): iterable
    {
        yield 'no endpoint' => ['', self::SECRET, '', 'Enter the API endpoint, e.g. api.example.com.', 'endpoint'];
        yield 'not a secret key' => ['api.example.com', 'pk_test_abc', '', 'Enter a secret key that starts with sk_test_ or sk_live_.', 'secret_key'];
        yield 'a secret key with spaces inside' => ['api.example.com', 'sk_test_ab c', '', 'Enter a secret key that starts with sk_test_ or sk_live_.', 'secret_key'];
        yield 'a short public key' => ['api.example.com', self::SECRET, 'pk_test_abc', 'Enter the whole public key from Developers in your Routable dashboard: pk_test_ or pk_live_ followed by 32 letters and digits.', 'public_key'];
        yield 'keys of two environments' => ['api.example.com', self::SECRET, 'pk_live_' . str_repeat('a', 32), 'The secret key and the public key are from different environments.', 'public_key'];
    }

    #[DataProvider('badInput')]
    public function testBadInputIsRefusedWithoutACallOrASave(string $endpoint, string $secret, string $public, string $message, string $field): void
    {
        $before = $this->store->values;

        $this->refuse($message, $field, fn () => $this->service()->connect($endpoint, $secret, $public, self::NOW));

        $this->assertSame([], $this->api->requests);
        $this->assertSame($before, $this->store->values);
    }

    /**
     * @return iterable<string, array{callable(FakeApi): void, string, string}>
     */
    public static function refusedChecks(): iterable
    {
        yield 'unreachable' => [static fn (FakeApi $api) => $api->unreachable('GET /account'), 'The endpoint could not be reached. Check it and try again.', 'endpoint'];
        yield 'key refused' => [static fn (FakeApi $api) => $api->error('GET /account', 401, 'authentication_error', 'invalid_api_key'), 'This secret key was not accepted.', 'secret_key'];
        yield 'key may not' => [static fn (FakeApi $api) => $api->error('GET /account', 403, 'permission_error', 'forbidden'), 'This secret key cannot read the account. Use a key with full access.', 'secret_key'];
        yield 'not the API' => [static fn (FakeApi $api) => $api->error('GET /account', 404, 'invalid_request_error', 'not_found'), 'No Routable API answered at this endpoint.', 'endpoint'];
        yield 'not an account' => [static fn (FakeApi $api) => $api->json('GET /account', ['hello' => 'world']), 'No Routable API answered at this endpoint.', 'endpoint'];
        yield 'down' => [static fn (FakeApi $api) => $api->serverError('GET /account'), 'Routable could not check the connection. Please try again.', ''];
        yield 'a live key on a test account' => [static fn (FakeApi $api) => $api->json('GET /account', FakeApi::account(['livemode' => true])), 'This key does not match the environment of the endpoint.', 'secret_key'];
    }

    /**
     * @param callable(FakeApi): void $answer
     */
    #[DataProvider('refusedChecks')]
    public function testARefusedCheckSavesNothing(callable $answer, string $message, string $field): void
    {
        $answer($this->api);
        $before = $this->store->values;

        $this->refuse($message, $field, fn () => $this->service()->connect('api.example.com', self::SECRET, '', self::NOW));

        $this->assertSame($before, $this->store->values);
    }

    public function testALiteAccountUsesThePaymentPage(): void
    {
        $this->api->json('GET /account', FakeApi::account(['mode' => 'lite']));

        $this->service(['MODULE_PAYMENT_ROUTABLE_INTEGRATION' => 'inline'])->connect('api.example.com', self::SECRET, '', self::NOW);

        $this->assertSame('redirect', $this->saved('MODULE_PAYMENT_ROUTABLE_INTEGRATION'));
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string, bool}>
     */
    public static function accounts(): iterable
    {
        yield 'the same account: its settings stay' => [[], 'https://api.example.com', false];
        yield 'another account: they go' => [['id' => 'acct_2'], 'https://api.example.com', true];
        yield 'another API: they go' => [[], 'https://api.other.example', true];
    }

    /**
     * @param array<string, mixed> $account
     */
    #[DataProvider('accounts')]
    public function testAnotherAccountClearsWhatBelongsToTheOldOne(array $account, string $endpoint, bool $cleared): void
    {
        $this->api->json('GET /account', FakeApi::account($account));
        $bound = ['ROUTABLE_ROUTING_PROFILE' => 'rp_1', 'ROUTABLE_CHECKOUT_BRAND' => 'cb_1', 'ROUTABLE_WEBHOOK_ENDPOINT_ID' => 'we_1', 'ROUTABLE_WEBHOOK_SECRET' => 'whsec_1'];

        $this->service($bound)->connect($endpoint, self::SECRET, '', self::NOW);

        foreach ($bound as $key => $value) {
            $this->assertSame($cleared ? '' : $value, $this->saved($key), $key);
        }
    }

    public function testTheSecretKeyIsNeverLogged(): void
    {
        $this->api->error('GET /account', 401, 'authentication_error', 'invalid_api_key');

        try {
            $this->service(['MODULE_PAYMENT_ROUTABLE_LOG_REQUESTS' => 'True', 'MODULE_PAYMENT_ROUTABLE_LOG_RESPONSES' => 'True'])->connect('api.example.com', 'sk_test_newkey', '', self::NOW);
        } catch (ConnectionException) {
        }

        $this->assertStringNotContainsString('sk_test_newkey', implode("\n", array_column($this->log->lines, 1)));
    }

    // The daily check.

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function checks(): iterable
    {
        yield 'never checked' => ['', true];
        yield 'a day ago' => [(string) (self::NOW - 86400), true];
        yield 'an hour ago' => [(string) (self::NOW - 3600), false];
        yield 'in the future (clock moved back)' => [(string) (self::NOW + 3600), true];
    }

    #[DataProvider('checks')]
    public function testTheAccountIsCheckedOnceADay(string $checkedAt, bool $checked): void
    {
        $this->api->json('GET /account', FakeApi::account(['mode' => 'lite', 'name' => 'Renamed']));

        $this->service(['ROUTABLE_ACCOUNT_CHECKED_AT' => $checkedAt, 'MODULE_PAYMENT_ROUTABLE_INTEGRATION' => 'inline'])->checkDaily(self::NOW);

        $this->assertCount($checked ? 1 : 0, $this->api->requests);
        $this->assertSame($checked ? 'lite' : 'pro', $this->saved('ROUTABLE_ACCOUNT_MODE'));
        $this->assertSame($checked ? 'Renamed' : 'Example Shop', $this->saved('ROUTABLE_ACCOUNT_NAME'));
        $this->assertSame($checked ? 'redirect' : 'inline', $this->saved('MODULE_PAYMENT_ROUTABLE_INTEGRATION'));
    }

    public function testAFailedDailyCheckKeepsWhatIsSavedAndWaitsADay(): void
    {
        $this->api->unreachable('GET /account');

        $this->service(['ROUTABLE_ACCOUNT_CHECKED_AT' => ''])->checkDaily(self::NOW);

        $this->assertSame('pro', $this->saved('ROUTABLE_ACCOUNT_MODE'));
        $this->assertSame((string) self::NOW, $this->saved('ROUTABLE_ACCOUNT_CHECKED_AT'));
        $this->assertCount(1, $this->log->with('Daily account check failed; the saved mode is kept.'));
    }

    public function testNotConnectedIsNeverChecked(): void
    {
        $this->service(self::notConnected())->checkDaily(self::NOW);

        $this->assertSame([], $this->api->requests);
    }

    // Disconnecting.

    public function testDisconnectingClearsTheKeysAndTheAccountAndTurnsTheModuleOff(): void
    {
        $this->service(['ROUTABLE_WEBHOOK_ENDPOINT_ID' => 'we_1'])->disconnect();

        foreach (['ROUTABLE_SECRET_KEY', 'ROUTABLE_PUBLIC_KEY', 'ROUTABLE_ACCOUNT_ID', 'ROUTABLE_ACCOUNT_NAME', 'ROUTABLE_ACCOUNT_MODE', 'ROUTABLE_WEBHOOK_ENDPOINT_ID', 'ROUTABLE_WEBHOOK_SECRET', 'ROUTABLE_ACCOUNT_CHECKED_AT'] as $key) {
            $this->assertSame('', $this->saved($key), $key);
        }
        $this->assertSame('False', $this->saved('ROUTABLE_ACCOUNT_LIVEMODE'));
        $this->assertSame('False', $this->saved('MODULE_PAYMENT_ROUTABLE_STATUS'));
        $this->assertSame('https://api.example.com', $this->saved('ROUTABLE_ENDPOINT'), 'kept, to connect again');
    }

    // Pickers.

    public function testTheRoutingProfilePickerListsEveryPageAfterTheDefault(): void
    {
        $this->api->json('GET /routing-profiles', FakeApi::page([FakeApi::routingProfile('rp_1', 'Main')], true));
        $this->api->json('GET /routing-profiles', FakeApi::page([FakeApi::routingProfile('rp_2', 'Backup')]));

        $this->assertSame(['' => 'Account default', 'rp_1' => 'Main', 'rp_2' => 'Backup'], $this->service()->routingProfiles());
    }

    public function testTheCheckoutBrandPickerListsAfterTheDefault(): void
    {
        $this->api->json('GET /checkout-brands', FakeApi::page([FakeApi::checkoutBrand('cb_1', 'Blue')]));

        $this->assertSame(['' => 'Account default', 'cb_1' => 'Blue'], $this->service()->checkoutBrands());
    }

    public function testAPickerThatCannotLoadIsAMessage(): void
    {
        $this->api->serverError('GET /checkout-brands');

        $this->refuse('Routable could not load the list. Please try again.', '', fn () => $this->service()->checkoutBrands());
    }

    public function testAPickerWhenNotConnectedIsAMessage(): void
    {
        $this->refuse('Connect your Routable account first.', '', fn () => $this->service(self::notConnected())->routingProfiles());
    }
}
