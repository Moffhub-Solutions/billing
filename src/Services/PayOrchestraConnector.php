<?php

declare(strict_types=1);

namespace Moffhub\Billing\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Moffhub\Billing\Contracts\PayOrchestraCredentialStore;
use Moffhub\Billing\Exceptions\PayOrchestraConnectException;
use Moffhub\Billing\Support\PayOrchestra\ConnectResult;
use Moffhub\Billing\Support\PayOrchestra\ConnectUrlGuard;
use Moffhub\Billing\Support\PayOrchestra\PayOrchestraCredentials;
use SensitiveParameter;
use Throwable;

/**
 * One-click connect to the PayOrchestra backbone: trade a single-use `pcn_` code for this app's credentials,
 * store them, then ask the backbone to deliver a signed test callback.
 *
 *   exchange: POST {backbone}/api/v1/connect/exchange  {code, app_url, callback_url}
 *   confirm:  POST {base_url}/api/v1/client/connect/confirm  (Bearer api_key)
 *
 * The code, key and secret never reach a log, an exception message or a ConnectResult.
 */
final class PayOrchestraConnector
{
    private const string EXCHANGE_PATH = '/api/v1/connect/exchange';

    private const string CONFIRM_PATH = '/api/v1/client/connect/confirm';

    public function __construct(
        private readonly PayOrchestraCredentialStore $store,
        private readonly ConnectUrlGuard $guard,
    ) {}

    /**
     * @throws PayOrchestraConnectException when the code is refused, PayOrchestra is unreachable, an address is not allowed or the credentials cannot be stored
     */
    public function connect(#[SensitiveParameter] string $code, string $backboneUrl, ?string $appUrl = null, ?string $callbackUrl = null): ConnectResult
    {
        $backbone = $this->guard->normalize($backboneUrl);
        $appUrl ??= $this->defaultAppUrl();
        $callbackUrl ??= $this->defaultCallbackUrl();

        $credentials = $this->exchange($backbone, trim($code), $appUrl, $callbackUrl);

        try {
            $this->store->save($credentials);
        } catch (PayOrchestraConnectException $exception) {
            throw $exception;
        } catch (Throwable) {
            throw PayOrchestraConnectException::storeFailed('The credentials could not be saved. The code is now used: ask for a new one.');
        }

        return $this->confirm($credentials);
    }

    /**
     * Ask the backbone to deliver a signed test callback again.
     *
     * @throws PayOrchestraConnectException
     */
    public function ping(): ConnectResult
    {
        $credentials = $this->store->current();

        if (! $credentials instanceof PayOrchestraCredentials || $credentials->apiKey === '') {
            throw PayOrchestraConnectException::notConfigured('This app is not connected to PayOrchestra yet.');
        }

        return $this->confirm($credentials);
    }

    public function disconnect(): void
    {
        $this->store->forget();
    }

    private function defaultAppUrl(): string
    {
        $url = config('app.url');
        $parts = is_string($url) ? parse_url($url) : false;

        if ($parts === false || ! isset($parts['scheme'], $parts['host'])) {
            throw PayOrchestraConnectException::notConfigured('APP_URL is not set to an absolute URL.');
        }

        return strtolower($parts['scheme']).'://'.$parts['host'].(isset($parts['port']) ? ':'.$parts['port'] : '');
    }

    private function defaultCallbackUrl(): string
    {
        if (! Route::has('billing.webhooks.payorchestra')) {
            throw PayOrchestraConnectException::notConfigured('The PayOrchestra webhook route is not enabled (billing.webhooks), so there is nowhere for the backbone to call back.');
        }

        return route('billing.webhooks.payorchestra');
    }

    private function exchange(string $backbone, #[SensitiveParameter] string $code, string $appUrl, string $callbackUrl): PayOrchestraCredentials
    {
        try {
            $response = $this->request()->post($backbone.self::EXCHANGE_PATH, [
                'code' => $code,
                'app_url' => $appUrl,
                'callback_url' => $callbackUrl,
            ]);
        } catch (ConnectionException) {
            throw PayOrchestraConnectException::unreachable();
        }

        if ($response->status() === 429 || $response->serverError()) {
            throw PayOrchestraConnectException::unreachable();
        }

        if ($response->clientError()) {
            throw PayOrchestraConnectException::refused();
        }

        if (! $response->successful()) {
            throw PayOrchestraConnectException::unreachable();
        }

        return $this->credentialsFrom($response);
    }

    private function credentialsFrom(Response $response): PayOrchestraCredentials
    {
        $apiKey = $response->json('data.api_key');
        $secret = $response->json('data.webhook_secret');
        $orgId = $response->json('data.org_id');
        $orgId = is_int($orgId) ? (string) $orgId : $orgId;
        $baseUrl = $response->json('data.base_url');
        $service = $response->json('data.service');

        if (! is_string($apiKey) || $apiKey === '' || ! is_string($secret) || $secret === ''
            || ! is_string($orgId) || $orgId === '' || ! is_string($baseUrl) || $baseUrl === '') {
            throw PayOrchestraConnectException::unreachable();
        }

        // The key travels to this address from now on, so it gets the same check as the one we were given.
        $baseUrl = $this->guard->normalize($baseUrl);
        $service = is_array($service) ? $service : [];

        return new PayOrchestraCredentials(
            apiKey: $apiKey,
            webhookSecret: $secret,
            orgId: $orgId,
            baseUrl: $baseUrl,
            serviceSlug: $this->text($service['slug'] ?? null, 60),
            serviceName: $this->text($service['name'] ?? null, 120),
            referencePrefix: $this->text($service['reference_prefix'] ?? null, 40),
            enabled: $response->json('data.enabled') !== false,
        );
    }

    private function confirm(PayOrchestraCredentials $credentials): ConnectResult
    {
        $identity = [
            'serviceSlug' => $credentials->serviceSlug !== '' ? $credentials->serviceSlug : null,
            'serviceName' => $credentials->serviceName !== '' ? $credentials->serviceName : null,
            'referencePrefix' => $credentials->referencePrefix !== '' ? $credentials->referencePrefix : null,
            'enabled' => $credentials->enabled,
        ];

        try {
            $base = $this->guard->normalize($credentials->baseUrl);
            $response = $this->request()->withToken($credentials->apiKey)->post($base.self::CONFIRM_PATH);
        } catch (PayOrchestraConnectException|ConnectionException) {
            return new ConnectResult(false, false, null, 'The test callback could not be requested: PayOrchestra could not be reached. The credentials are saved; run the ping again.', ...$identity);
        }

        if (! $response->successful()) {
            return new ConnectResult(false, false, $response->status(), 'The test callback was refused (HTTP '.$response->status().'). The credentials are saved; run the ping again.', ...$identity);
        }

        $status = $response->json('data.http_status');
        $message = $response->json('data.message');
        $delivered = $response->json('data.delivered') === true;
        $text = is_string($message) && $message !== '' ? mb_substr($message, 0, 255) : ($delivered ? 'Test callback delivered.' : 'The test callback was not delivered.');

        return new ConnectResult($delivered, $delivered, is_int($status) ? $status : null, $text, ...$identity);
    }

    private function request(): PendingRequest
    {
        return Http::acceptJson()
            ->asJson()
            ->withoutRedirecting()
            ->connectTimeout(10)
            ->timeout(10);
    }

    private function text(mixed $value, int $limit): string
    {
        return is_string($value) ? mb_substr($value, 0, $limit) : '';
    }
}
