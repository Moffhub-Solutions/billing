<?php

declare(strict_types=1);

namespace Moffhub\Billing\Bank\Transport;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\HandlerStack;
use InvalidArgumentException;
use Moffhub\Billing\Bank\Contracts\BankTransport;
use Moffhub\Billing\Bank\Exceptions\BankException;

/**
 * The bank's host-to-host HTTPS channel, with mutual TLS.
 *
 * Why not the SDK HttpClient: it speaks JSON only and cannot present a client
 * certificate, and a bank's host-to-host channel takes XML over mutual TLS. So
 * this transport enforces the same rules the backbone's guarded client does,
 * itself:
 *
 * - https only, to the one host configured as the bank's base URL (a path can
 *   never take a request anywhere else);
 * - no redirects;
 * - a bounded timeout and response size;
 * - the client certificate and key are written to private temporary files for
 *   the duration of one request and removed afterwards; they are never logged.
 *
 * An optional OAuth2 client credentials token is fetched from the same host
 * for banks that put a token in front of the channel.
 */
final class HttpsTransport implements BankTransport
{
    private const int MAX_RESPONSE_BYTES = 20 * 1024 * 1024;

    private readonly string $origin;

    private ?string $token = null;

    /**
     * @param  callable|null  $handler  a Guzzle handler (tests); null for the network
     */
    public function __construct(
        string $baseUrl,
        private readonly ?string $clientCertificate,
        private readonly ?string $clientKey,
        private readonly ?string $clientKeyPassphrase = null,
        private readonly ?string $caBundle = null,
        private readonly int $timeoutSeconds = 30,
        private readonly ?string $tokenPath = null,
        private readonly ?string $clientId = null,
        private readonly ?string $clientSecret = null,
        private readonly ?string $apiKey = null,
        private $handler = null,
    ) {
        $parts = parse_url($baseUrl);

        if (! is_array($parts) || ($parts['scheme'] ?? '') !== 'https' || ! isset($parts['host']) || $parts['host'] === '') {
            throw new InvalidArgumentException('The bank base URL must be an https URL.');
        }

        if (isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])) {
            throw new InvalidArgumentException('The bank base URL must not carry credentials, a query or a fragment.');
        }

        $this->origin = 'https://'.$parts['host'].(isset($parts['port']) ? ':'.$parts['port'] : '').rtrim($parts['path'] ?? '', '/');
    }

    public function host(): string
    {
        return (string) parse_url($this->origin, PHP_URL_HOST);
    }

    public function send(string $method, string $path, string $body, array $headers = [], array $query = []): TransportResponse
    {
        $url = $this->url($path);

        if ($this->tokenPath !== null && $this->tokenPath !== '') {
            $headers['Authorization'] = 'Bearer '.$this->token();
        }

        if ($this->apiKey !== null && $this->apiKey !== '') {
            $headers['X-API-Key'] = $this->apiKey;
        }

        $options = ['headers' => $headers, 'query' => $query];

        if ($body !== '') {
            $options['body'] = $body;
        }

        return $this->request($method, $url, $options);
    }

    private function token(): string
    {
        if ($this->token !== null) {
            return $this->token;
        }

        if ($this->clientId === null || $this->clientId === '' || $this->clientSecret === null || $this->clientSecret === '') {
            throw new BankException('The bank requires a token but no API key and secret are configured.');
        }

        $response = $this->request('POST', $this->url((string) $this->tokenPath), [
            'auth' => [$this->clientId, $this->clientSecret],
            'form_params' => ['grant_type' => 'client_credentials'],
            'headers' => ['Accept' => 'application/json'],
        ]);

        $decoded = json_decode($response->body, true);
        $token = is_array($decoded) && is_string($decoded['access_token'] ?? null) ? $decoded['access_token'] : '';

        if (! $response->successful() || $token === '') {
            throw new BankTransportException('The bank did not issue an access token (HTTP '.$response->status.').');
        }

        return $this->token = $token;
    }

    private function url(string $path): string
    {
        if ($path === '' || $path[0] !== '/' || str_contains($path, '..') || str_contains($path, '//') || preg_match('/[\s#?@\\\\]/', $path) === 1) {
            throw new InvalidArgumentException('A bank endpoint path must be an absolute path on the bank host.');
        }

        return $this->origin.$path;
    }

    /**
     * @param  array<string, mixed>  $options
     */
    private function request(string $method, string $url, array $options): TransportResponse
    {
        $files = [];

        try {
            $options['allow_redirects'] = false;
            $options['http_errors'] = false;
            $options['timeout'] = $this->timeoutSeconds;
            $options['connect_timeout'] = min(10, $this->timeoutSeconds);
            $options['verify'] = true;

            if ($this->caBundle !== null && trim($this->caBundle) !== '') {
                $options['verify'] = $files[] = $this->privateFile($this->caBundle);
            }

            if ($this->clientCertificate !== null && trim($this->clientCertificate) !== '') {
                $options['cert'] = $files[] = $this->privateFile($this->clientCertificate);
            }

            if ($this->clientKey !== null && trim($this->clientKey) !== '') {
                $keyFile = $files[] = $this->privateFile($this->clientKey);
                $options['ssl_key'] = $this->clientKeyPassphrase !== null && $this->clientKeyPassphrase !== ''
                    ? [$keyFile, $this->clientKeyPassphrase]
                    : $keyFile;
            }

            $client = new Client($this->handler !== null ? ['handler' => HandlerStack::create($this->handler)] : []);

            try {
                $response = $client->request($method, $url, $options);
            } catch (GuzzleException $e) {
                // The message of a TLS or connection failure can name the
                // temporary key file; only the class of failure is kept.
                throw new BankTransportException('The bank could not be reached ('.(new \ReflectionClass($e))->getShortName().').', 0);
            }

            $stream = $response->getBody();
            $content = $stream->read(self::MAX_RESPONSE_BYTES + 1);

            if (strlen($content) > self::MAX_RESPONSE_BYTES) {
                throw new BankTransportException('The bank answer is larger than 20 MB.');
            }

            $headers = [];

            foreach ($response->getHeaders() as $name => $values) {
                $headers[strtolower((string) $name)] = implode(', ', $values);
            }

            return new TransportResponse($response->getStatusCode(), $content, $headers);
        } finally {
            foreach ($files as $file) {
                @unlink($file);
            }
        }
    }

    private function privateFile(string $contents): string
    {
        $file = tempnam(sys_get_temp_dir(), 'po-bank-');

        if ($file === false) {
            throw new BankException('A temporary file for the bank certificate could not be created.');
        }

        chmod($file, 0600);
        file_put_contents($file, $contents);

        return $file;
    }
}
