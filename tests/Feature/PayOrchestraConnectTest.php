<?php

declare(strict_types=1);

namespace Moffhub\Billing\Tests\Feature;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Moffhub\Billing\Contracts\PayOrchestraCredentialStore;
use Moffhub\Billing\Exceptions\PayOrchestraConnectException;
use Moffhub\Billing\Services\EnvFilePayOrchestraCredentialStore;
use Moffhub\Billing\Services\PayOrchestraConnector;
use Moffhub\Billing\Support\PayOrchestra\PayOrchestraCredentials;
use Moffhub\Billing\Tests\BaseTestCase;
use Moffhub\Billing\Tests\Fixtures\PayOrchestra\MemoryCredentialStore;
use PHPUnit\Framework\Attributes\DataProvider;

class PayOrchestraConnectTest extends BaseTestCase
{
    private const string CODE = 'pcn_SECRETCODE123';

    private const string KEY = 'po_live_SECRETKEY456';

    private const string SECRET = 'whsec_SECRETWEBHOOK789';

    private MemoryCredentialStore $store;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();

        $this->store = new MemoryCredentialStore;
        $this->app()->instance(PayOrchestraCredentialStore::class, $this->store);
        $this->app()->forgetInstance(PayOrchestraConnector::class);

        config([
            'app.url' => 'https://app.example.test',
            'billing.payorchestra.connect_hosts' => ['pay.moffhubsolutions.com'],
            'billing.payorchestra.block_private_addresses' => false,
        ]);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function grant(array $data = []): array
    {
        return ['data' => array_merge([
            'api_key' => self::KEY,
            'webhook_secret' => self::SECRET,
            'org_id' => 'org_1',
            'base_url' => 'https://pay.moffhubsolutions.com',
            'service' => ['slug' => 'voter-register', 'name' => 'Voter Register', 'reference_prefix' => 'VR'],
            'enabled' => true,
        ], $data)];
    }

    private function connector(): PayOrchestraConnector
    {
        return $this->app()->make(PayOrchestraConnector::class);
    }

    private function connectOk(): void
    {
        Http::fake([
            '*/api/v1/connect/exchange' => Http::response($this->grant()),
            '*/api/v1/client/connect/confirm' => Http::response(['data' => ['delivered' => true, 'http_status' => 200, 'message' => 'Delivered.']]),
        ]);
    }

    public function test_connect_exchanges_stores_then_pings_with_the_new_key(): void
    {
        $this->connectOk();

        $result = $this->connector()->connect(self::CODE, 'https://pay.moffhubsolutions.com/');

        $this->assertTrue($result->connected);
        $this->assertTrue($result->delivered);
        $this->assertSame(200, $result->httpStatus);
        $this->assertSame('VR', $result->referencePrefix);
        $this->assertSame('Voter Register', $result->serviceName);
        $this->assertSame(1, $this->store->saves);
        $this->assertSame(self::KEY, $this->store->stored?->apiKey);

        Http::assertSent(function (Request $request): bool {
            if (! str_ends_with($request->url(), '/api/v1/connect/exchange')) {
                return false;
            }

            return $request['code'] === self::CODE
                && $request['app_url'] === 'https://app.example.test'
                && str_ends_with(is_string($request['callback_url']) ? $request['callback_url'] : '', '/billing/webhooks/payorchestra');
        });
        Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/api/v1/client/connect/confirm')
            && $request->hasHeader('Authorization', 'Bearer '.self::KEY));
    }

    public function test_code_refused_gives_one_generic_message_and_stores_nothing(): void
    {
        Http::fake(['*' => Http::response(['message' => 'bad', 'errors' => ['code' => ['x']]], 422)]);

        try {
            $this->connector()->connect(self::CODE, 'https://pay.moffhubsolutions.com');
            $this->fail('Expected a refusal.');
        } catch (PayOrchestraConnectException $exception) {
            $this->assertSame(PayOrchestraConnectException::REFUSED, $exception->reason);
            $this->assertStringContainsString('invalid, expired or already used', $exception->getMessage());
            $this->assertStringNotContainsString(self::CODE, $exception->getMessage());
        }

        $this->assertSame(0, $this->store->saves);
    }

    public function test_throttled_is_reported_as_unreachable(): void
    {
        Http::fake(['*' => Http::response([], 429)]);

        $this->expectException(PayOrchestraConnectException::class);
        $this->expectExceptionMessage('could not be reached');

        $this->connector()->connect(self::CODE, 'https://pay.moffhubsolutions.com');
    }

    public function test_network_failure_is_reported_as_unreachable(): void
    {
        Http::fake(fn () => throw new ConnectionException('cURL error with '.self::CODE));

        try {
            $this->connector()->connect(self::CODE, 'https://pay.moffhubsolutions.com');
            $this->fail('Expected unreachable.');
        } catch (PayOrchestraConnectException $exception) {
            $this->assertSame(PayOrchestraConnectException::UNREACHABLE, $exception->reason);
            $this->assertStringNotContainsString(self::CODE, $exception->getMessage());
        }
    }

    public function test_host_not_on_the_list_is_refused_before_any_request(): void
    {
        Http::fake();

        try {
            $this->connector()->connect(self::CODE, 'https://evil.example.com');
            $this->fail('Expected refusal.');
        } catch (PayOrchestraConnectException $exception) {
            $this->assertSame(PayOrchestraConnectException::URL_NOT_ALLOWED, $exception->reason);
        }

        Http::assertNothingSent();
    }

    public function test_plain_http_is_refused_for_a_public_host(): void
    {
        Http::fake();

        $this->expectException(PayOrchestraConnectException::class);
        $this->expectExceptionMessage('https is required');

        $this->connector()->connect(self::CODE, 'http://pay.moffhubsolutions.com');
    }

    public function test_http_loopback_is_allowed_only_when_listed_in_testing(): void
    {
        config(['billing.payorchestra.connect_hosts' => ['localhost']]);
        Http::fake([
            '*/api/v1/connect/exchange' => Http::response($this->grant(['base_url' => 'http://localhost'])),
            '*/api/v1/client/connect/confirm' => Http::response(['data' => ['delivered' => true, 'http_status' => 200, 'message' => 'ok']]),
        ]);

        $this->assertTrue($this->connector()->connect(self::CODE, 'http://localhost')->connected);
    }

    public function test_private_ip_literal_is_refused_even_when_listed(): void
    {
        config([
            'billing.payorchestra.connect_hosts' => ['10.0.0.5'],
            'billing.payorchestra.block_private_addresses' => true,
        ]);
        Http::fake();

        $this->expectException(PayOrchestraConnectException::class);
        $this->expectExceptionMessage('private address');

        $this->connector()->connect(self::CODE, 'https://10.0.0.5');
    }

    public function test_urls_with_credentials_or_query_are_refused(): void
    {
        Http::fake();

        $this->expectException(PayOrchestraConnectException::class);

        $this->connector()->connect(self::CODE, 'https://user:pw@pay.moffhubsolutions.com');
    }

    public function test_returned_base_url_off_the_list_is_refused_and_key_never_stored_or_sent(): void
    {
        Http::fake([
            '*/api/v1/connect/exchange' => Http::response($this->grant(['base_url' => 'https://attacker.example.com'])),
        ]);

        try {
            $this->connector()->connect(self::CODE, 'https://pay.moffhubsolutions.com');
            $this->fail('Expected refusal.');
        } catch (PayOrchestraConnectException $exception) {
            $this->assertSame(PayOrchestraConnectException::URL_NOT_ALLOWED, $exception->reason);
            $this->assertStringNotContainsString(self::KEY, $exception->getMessage());
        }

        $this->assertSame(0, $this->store->saves);
        Http::assertSentCount(1);
    }

    public function test_incomplete_answer_is_unreachable(): void
    {
        Http::fake(['*' => Http::response(['data' => ['api_key' => self::KEY]])]);

        $this->expectException(PayOrchestraConnectException::class);
        $this->expectExceptionMessage('could not be reached');

        $this->connector()->connect(self::CODE, 'https://pay.moffhubsolutions.com');
    }

    public function test_redirects_are_not_followed(): void
    {
        Http::fake(['*' => Http::response('', 302, ['Location' => 'https://evil.example.com'])]);

        $this->expectException(PayOrchestraConnectException::class);

        $this->connector()->connect(self::CODE, 'https://pay.moffhubsolutions.com');
    }

    /**
     * @return array<string, array{0: int, 1: array<string, mixed>}>
     */
    public static function undeliveredProvider(): array
    {
        return [
            'accepted but not verified (202)' => [200, ['data' => ['delivered' => false, 'http_status' => 202, 'message' => 'Callback answered 202.']]],
            'callback failed (500)' => [200, ['data' => ['delivered' => false, 'http_status' => 500, 'message' => 'Callback answered 500.']]],
            'confirm refused' => [401, []],
        ];
    }

    /**
     * @param  array<string, mixed>  $body
     */
    #[DataProvider('undeliveredProvider')]
    public function test_confirm_not_delivered_is_not_connected_but_credentials_are_kept(int $status, array $body): void
    {
        Http::fake([
            '*/api/v1/connect/exchange' => Http::response($this->grant()),
            '*/api/v1/client/connect/confirm' => Http::response($body, $status),
        ]);

        $result = $this->connector()->connect(self::CODE, 'https://pay.moffhubsolutions.com');

        $this->assertFalse($result->connected);
        $this->assertFalse($result->delivered);
        $this->assertSame(1, $this->store->saves);
    }

    public function test_ping_needs_stored_credentials_then_confirms(): void
    {
        try {
            $this->connector()->ping();
            $this->fail('Expected not configured.');
        } catch (PayOrchestraConnectException $exception) {
            $this->assertSame(PayOrchestraConnectException::NOT_CONFIGURED, $exception->reason);
        }

        $this->store->stored = new PayOrchestraCredentials(self::KEY, self::SECRET, 'org_1', 'https://pay.moffhubsolutions.com');
        Http::fake(['*' => Http::response(['data' => ['delivered' => true, 'http_status' => 200, 'message' => 'ok']])]);

        $this->assertTrue($this->connector()->ping()->connected);
    }

    public function test_disconnect_clears_the_store(): void
    {
        $this->store->stored = new PayOrchestraCredentials(self::KEY, self::SECRET, 'org_1', 'https://pay.moffhubsolutions.com');

        $this->connector()->disconnect();

        $this->assertNull($this->store->stored);
    }

    public function test_a_failing_store_is_reported_without_secrets(): void
    {
        Http::fake(['*/api/v1/connect/exchange' => Http::response($this->grant())]);
        $this->app()->instance(PayOrchestraCredentialStore::class, new class implements PayOrchestraCredentialStore
        {
            public function save(PayOrchestraCredentials $credentials): void
            {
                throw new \RuntimeException('disk said '.$credentials->apiKey);
            }

            public function forget(): void {}

            public function current(): ?PayOrchestraCredentials
            {
                return null;
            }
        });
        $this->app()->forgetInstance(PayOrchestraConnector::class);

        try {
            $this->connector()->connect(self::CODE, 'https://pay.moffhubsolutions.com');
            $this->fail('Expected store failure.');
        } catch (PayOrchestraConnectException $exception) {
            $this->assertSame(PayOrchestraConnectException::STORE_FAILED, $exception->reason);
            $this->assertStringNotContainsString(self::KEY, $exception->getMessage());
        }
    }

    public function test_secrets_never_reach_the_log_or_debug_output(): void
    {
        $log = Log::spy();
        $this->connectOk();

        $this->connector()->connect(self::CODE, 'https://pay.moffhubsolutions.com');

        $log->shouldNotHaveReceived('error');
        $log->shouldNotHaveReceived('warning');

        $credentials = new PayOrchestraCredentials(self::KEY, self::SECRET, 'org_1', 'https://pay.moffhubsolutions.com');
        $dump = print_r($credentials, true).var_export($credentials->__debugInfo(), true).(string) $credentials;
        $this->assertStringNotContainsString(self::KEY, $dump);
        $this->assertStringNotContainsString(self::SECRET, $dump);
    }

    public function test_the_default_store_is_bound_and_a_custom_one_is_honored(): void
    {
        $this->app()->forgetInstance(PayOrchestraCredentialStore::class);
        $this->assertInstanceOf(EnvFilePayOrchestraCredentialStore::class, $this->app()->make(PayOrchestraCredentialStore::class));

        $this->app()->forgetInstance(PayOrchestraCredentialStore::class);
        config(['billing.payorchestra.credential_store' => MemoryCredentialStore::class]);
        $this->assertInstanceOf(MemoryCredentialStore::class, $this->app()->make(PayOrchestraCredentialStore::class));
    }
}
