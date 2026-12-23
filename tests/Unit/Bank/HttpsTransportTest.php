<?php

declare(strict_types=1);

namespace Moffhub\Billing\Tests\Unit\Bank;

use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Moffhub\Billing\Bank\Transport\BankTransportException;
use Moffhub\Billing\Bank\Transport\HttpsTransport;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;

final class HttpsTransportTest extends TestCase
{
    /** @var list<array{request: RequestInterface, options: array<string, mixed>, files: array<string, string>}> */
    private array $seen = [];

    private function handler(Response|\Throwable ...$answers): callable
    {
        $mock = new MockHandler(array_values($answers));

        return function (RequestInterface $request, array $options) use ($mock) {
            $files = [];

            foreach (['cert', 'ssl_key', 'verify'] as $key) {
                $value = $options[$key] ?? null;
                $path = is_array($value) ? ($value[0] ?? null) : $value;

                if (is_string($path) && is_file($path)) {
                    $files[$key] = (string) file_get_contents($path);
                    $this->assertSame('0600', substr(sprintf('%o', fileperms($path)), -4));
                }
            }

            $this->seen[] = ['request' => $request, 'options' => $options, 'files' => $files];

            return $mock($request, $options);
        };
    }

    public function test_it_presents_the_client_certificate_and_cleans_up(): void
    {
        $transport = new HttpsTransport(
            baseUrl: 'https://h2h.bank.example/api/',
            clientCertificate: 'CERT-PEM',
            clientKey: 'KEY-PEM',
            clientKeyPassphrase: 'pass',
            caBundle: 'CA-PEM',
            handler: $this->handler(new Response(200, ['Content-Type' => 'application/xml'], '<ok/>')),
        );

        $response = $transport->send('POST', '/payments', '<Document/>', ['Content-Type' => 'application/xml']);

        $this->assertSame(200, $response->status);
        $this->assertSame('<ok/>', $response->body);
        $this->assertSame('application/xml', $response->headers['content-type']);

        $call = $this->seen[0];
        $this->assertSame('https://h2h.bank.example/api/payments', (string) $call['request']->getUri());
        $this->assertSame('<Document/>', (string) $call['request']->getBody());
        $this->assertFalse($call['options']['allow_redirects']);
        $this->assertSame(['cert' => 'CERT-PEM', 'ssl_key' => 'KEY-PEM', 'verify' => 'CA-PEM'], $call['files']);
        $this->assertIsArray($call['options']['ssl_key']);
        $this->assertSame('pass', $call['options']['ssl_key'][1] ?? null);

        // The key material does not outlive the request.
        foreach (['cert', 'verify'] as $key) {
            $this->assertIsString($call['options'][$key]);
            $this->assertFileDoesNotExist($call['options'][$key]);
        }
    }

    public function test_a_path_cannot_leave_the_bank_host(): void
    {
        $transport = new HttpsTransport('https://h2h.bank.example', null, null, handler: $this->handler());

        foreach (['payments', '//evil.example/x', '/../admin', '/a?b=1', '/x@evil.example', '/a#b', "/a\nb"] as $path) {
            try {
                $transport->send('GET', $path, '');
                $this->fail('A path off the bank host must be refused: '.$path);
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }

        $this->assertSame([], $this->seen);
    }

    public function test_only_an_https_base_url_without_credentials_is_accepted(): void
    {
        foreach (['http://h2h.bank.example', 'https://user:pass@h2h.bank.example', 'https://h2h.bank.example?x=1', 'ftp://bank', 'not a url'] as $url) {
            try {
                new HttpsTransport($url, null, null);
                $this->fail('Expected a refusal of '.$url);
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_a_connection_failure_is_an_unknown_outcome_and_names_no_file(): void
    {
        $transport = new HttpsTransport('https://h2h.bank.example', 'CERT', 'KEY', handler: $this->handler(
            new ConnectException('cURL error 58: unable to set private key file: /tmp/po-bank-secret', new Request('POST', 'https://h2h.bank.example/payments')),
        ));

        try {
            $transport->send('POST', '/payments', '<x/>');
            $this->fail('Expected an unknown outcome.');
        } catch (BankTransportException $e) {
            $this->assertStringNotContainsString('/tmp', $e->getMessage());
            $this->assertStringContainsString('ConnectException', $e->getMessage());
        }
    }

    public function test_a_token_is_fetched_once_from_the_bank_host(): void
    {
        $transport = new HttpsTransport(
            baseUrl: 'https://h2h.bank.example',
            clientCertificate: null,
            clientKey: null,
            tokenPath: '/token',
            clientId: 'client',
            clientSecret: 'secret',
            handler: $this->handler(
                new Response(200, [], '{"access_token":"tok-1","expires_in":3600}'),
                new Response(202, [], ''),
                new Response(202, [], ''),
            ),
        );

        $transport->send('POST', '/payments', '<a/>');
        $transport->send('POST', '/payments', '<b/>');

        $this->assertCount(3, $this->seen);
        $this->assertSame('https://h2h.bank.example/token', (string) $this->seen[0]['request']->getUri());
        $this->assertSame('Basic '.base64_encode('client:secret'), $this->seen[0]['request']->getHeaderLine('Authorization'));
        $this->assertSame('Bearer tok-1', $this->seen[1]['request']->getHeaderLine('Authorization'));
        $this->assertSame('Bearer tok-1', $this->seen[2]['request']->getHeaderLine('Authorization'));
    }

    public function test_a_missing_token_is_an_error(): void
    {
        $transport = new HttpsTransport('https://h2h.bank.example', null, null, tokenPath: '/token', clientId: 'c', clientSecret: 's', handler: $this->handler(new Response(401, [], '{}')));

        $this->expectException(BankTransportException::class);
        $transport->send('POST', '/payments', '<a/>');
    }
}
