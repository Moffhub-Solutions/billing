<?php

declare(strict_types=1);

namespace Moffhub\Billing\Tests\Feature;

use Illuminate\Http\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Moffhub\Billing\Enums\PaymentStatus;
use Moffhub\Billing\Models\Payment;
use Moffhub\Billing\Services\WalletService;
use Moffhub\Billing\Services\WalletTopUpService;
use Moffhub\Billing\Tests\BaseTestCase;
use Moffhub\Billing\Tests\Fixtures\Models\Company;
use RuntimeException;

/**
 * A payment link: the payment row holds the hosted SESSION id, the completion callback names the payment
 * INTENT, and the two are tied together by the product's own reference (the payment ulid).
 */
class PaymentLinkTest extends BaseTestCase
{
    private Company $company;

    private WalletService $wallets;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'billing.providers.payorchestra' => [
                'api_key' => 'po_test_xxx',
                'org_id' => 'org_test',
                'webhook_secret' => 'whsec_test',
                'base_url' => 'https://backbone.test',
            ],
            'billing.wallet.packs' => ['small' => ['name' => 'Small', 'credits' => 100, 'price' => 50000, 'currency' => 'KES']],
        ]);

        $this->company = Company::create(['name' => 'Link Co']);
        $this->wallets = $this->app()->make(WalletService::class);
    }

    public function test_start_hosted_creates_a_pending_payment_with_the_link_and_sends_its_ulid_as_the_reference(): void
    {
        Http::fake(['backbone.test/*' => Http::response(['data' => [
            'id' => 'sess_1',
            'payment_url' => 'https://pay.test/pay/link-abc',
            'expires_at' => '2026-12-25T10:00:00Z',
        ]], 201)]);

        $payment = $this->app()->make(WalletTopUpService::class)->startHosted($this->company, 'small', options: [
            'success_url' => 'https://app.test/pay/thanks',
        ]);

        $this->assertSame(PaymentStatus::PENDING, $payment->status);
        $this->assertSame('sess_1', $payment->provider_payment_id);
        $this->assertSame('https://pay.test/pay/link-abc', $payment->metadata['payment_link_url'] ?? null);
        $this->assertSame('2026-12-25T10:00:00Z', $payment->metadata['payment_link_expires_at'] ?? null);
        $this->assertSame('wallet_topup', $payment->metadata['type'] ?? null);

        Http::assertSent(fn ($request): bool => $request['reference'] === $payment->ulid
            && $request['amount'] === 50000
            && $request['success_url'] === 'https://app.test/pay/thanks');
    }

    public function test_a_refused_session_leaves_the_payment_failed_and_throws(): void
    {
        Http::fake(['backbone.test/*' => Http::response(['error' => ['message' => 'Not on the allow-list']], 422)]);

        try {
            $this->app()->make(WalletTopUpService::class)->startHosted($this->company, 'small');
            $this->fail('Expected a RuntimeException.');
        } catch (RuntimeException $e) {
            $this->assertSame('Not on the allow-list', $e->getMessage());
        }

        $this->assertSame(PaymentStatus::FAILED, Payment::query()->firstOrFail()->status);
    }

    public function test_the_completion_callback_is_matched_by_reference_not_by_the_session_id(): void
    {
        $payment = $this->link();

        $this->deliver($this->completed($payment))->assertOk();
        $this->deliver($this->completed($payment))->assertOk();

        $payment->refresh();
        $this->assertSame(PaymentStatus::COMPLETED, $payment->status);
        $this->assertSame('pi_real', $payment->provider_payment_id);
        $this->assertSame('sess_1', $payment->metadata['hosted_session_id'] ?? null);
        $this->assertSame(100, $this->wallets->balance($this->company));
    }

    public function test_a_wrong_amount_or_currency_credits_nothing(): void
    {
        $payment = $this->link();

        $this->deliver($this->completed($payment, amount: 100))->assertOk();
        $this->deliver($this->completed($payment, currency: 'USD'))->assertOk();

        $payment->refresh();
        $this->assertSame(PaymentStatus::PENDING, $payment->status);
        $this->assertSame('sess_1', $payment->provider_payment_id);
        $this->assertSame(0, $this->wallets->balance($this->company));
    }

    public function test_a_reference_match_with_no_amount_credits_nothing(): void
    {
        $payment = $this->link();
        $body = $this->completed($payment, amount: 0);

        $this->deliver($body)->assertOk();

        $this->assertSame(PaymentStatus::PENDING, $payment->refresh()->status);
        $this->assertSame(0, $this->wallets->balance($this->company));
    }

    public function test_a_wrong_signature_credits_nothing(): void
    {
        config(['billing.webhooks.confirm_unverified' => false]);
        $payment = $this->link();

        $this->deliver($this->completed($payment), 'whsec_wrong')->assertStatus(403);

        $this->assertSame(PaymentStatus::PENDING, $payment->refresh()->status);
        $this->assertSame(0, $this->wallets->balance($this->company));
    }

    public function test_an_unverified_callback_is_never_matched_by_reference(): void
    {
        $payment = $this->link();
        $payload = json_encode($this->completed($payment), JSON_THROW_ON_ERROR);

        $this->call('POST', '/billing/webhooks/payorchestra', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
        ], $payload)->assertStatus(202);

        $this->assertSame(PaymentStatus::PENDING, $payment->refresh()->status);
        $this->assertSame(0, $this->wallets->balance($this->company));
    }

    public function test_a_reference_of_another_provider_or_an_unknown_one_matches_nothing(): void
    {
        $payment = $this->link();
        $body = $this->completed($payment, reference: 'does-not-exist');

        $this->deliver($body)->assertOk();

        $this->assertSame(PaymentStatus::PENDING, $payment->refresh()->status);
    }

    public function test_the_callback_metadata_cannot_change_what_was_bought(): void
    {
        $payment = $this->link();

        $this->deliver($this->completed($payment))->assertOk();

        $this->assertSame(100, $this->wallets->balance($this->company));
        $this->assertSame('wallet_topup', $payment->refresh()->metadata['type'] ?? null);
    }

    public function test_a_shared_url_secret_never_matches_by_reference(): void
    {
        config(['billing.webhooks.providers.payorchestra.secret' => 'url-secret']);
        $payment = $this->link();

        $this->postJson('/billing/webhooks/payorchestra?secret=url-secret', $this->completed($payment))->assertOk();

        $this->assertSame(PaymentStatus::PENDING, $payment->refresh()->status);
        $this->assertSame(0, $this->wallets->balance($this->company));
    }

    public function test_test_money_never_settles_in_production(): void
    {
        $payment = $this->link();
        $body = $this->completed($payment, isTest: true);

        $this->app()->detectEnvironment(fn (): string => 'production');
        $this->deliver($body)->assertOk();

        $this->assertSame(PaymentStatus::PENDING, $payment->refresh()->status);
        $this->assertSame(0, $this->wallets->balance($this->company));

        $this->app()->detectEnvironment(fn (): string => 'testing');
        $this->deliver($body)->assertOk();

        $this->assertSame(PaymentStatus::COMPLETED, $payment->refresh()->status);
        $this->assertSame(100, $this->wallets->balance($this->company));
    }

    public function test_an_amount_mismatch_is_refused_for_an_id_match_too(): void
    {
        $payment = $this->link();
        $payment->provider_payment_id = 'pi_real';
        $payment->save();

        $this->deliver($this->completed($payment, amount: 49999))->assertOk();

        $this->assertSame(PaymentStatus::PENDING, $payment->refresh()->status);
    }

    private function link(): Payment
    {
        Http::fake(['backbone.test/*' => Http::response(['data' => [
            'id' => 'sess_1',
            'payment_url' => 'https://pay.test/pay/link-abc',
            'expires_at' => '2026-12-25T10:00:00Z',
        ]], 201)]);

        return $this->app()->make(WalletTopUpService::class)->startHosted($this->company, 'small');
    }

    /** @return array<string, mixed> The shape the backbone sends: the intent id is not the session id. */
    private function completed(Payment $payment, ?int $amount = null, string $currency = 'KES', bool $isTest = false, ?string $reference = null): array
    {
        return [
            'event' => 'payment_intent.completed',
            'data' => [
                'id' => 'pi_real',
                'reference_code' => 'PO-REF-9',
                // What the backbone really sends for a hosted payment: its own reference comes from the session slug.
                'reference' => 'session-voter-register-abc12345',
                'status' => 'completed',
                'amount' => $amount === 0 ? null : ($amount ?? 50000),
                'currency' => $currency,
                'channel' => 'mpesa',
                'is_test' => $isTest,
                'metadata' => ['reference' => $reference ?? $payment->ulid, 'credits' => 999999, 'type' => 'other'],
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $body
     * @return TestResponse<Response>
     */
    private function deliver(array $body, string $secret = 'whsec_test'): TestResponse
    {
        $payload = json_encode($body, JSON_THROW_ON_ERROR);
        $timestamp = (string) time();

        return $this->call('POST', '/billing/webhooks/payorchestra', [], [], [], [
            'HTTP_X_PAYORCHESTRA_TIMESTAMP' => $timestamp,
            'HTTP_X_PAYORCHESTRA_SIGNATURE' => hash_hmac('sha256', $timestamp.'.'.$payload, $secret),
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
        ], $payload);
    }
}
