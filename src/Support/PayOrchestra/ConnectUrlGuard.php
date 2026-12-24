<?php

declare(strict_types=1);

namespace Moffhub\Billing\Support\PayOrchestra;

use Moffhub\Billing\Exceptions\PayOrchestraConnectException;

/**
 * The SSRF guard for every address the connect code or the API key travels to: https (http only for loopback
 * while local or testing), a host on `billing.payorchestra.connect_hosts`, no credentials, query or fragment,
 * and no private or reserved address behind the name.
 */
final class ConnectUrlGuard
{
    /**
     * @return string scheme://host[:port][/path] without a trailing slash
     *
     * @throws PayOrchestraConnectException
     */
    public function normalize(string $url): string
    {
        $parts = parse_url(trim($url));

        if ($parts === false || ! isset($parts['scheme'], $parts['host'])) {
            throw PayOrchestraConnectException::urlNotAllowed('not an absolute URL');
        }

        $scheme = strtolower($parts['scheme']);
        $host = strtolower(trim($parts['host'], '[]'));
        $loopback = in_array($host, ['localhost', '127.0.0.1', '::1'], true) && $this->relaxed();

        if ($scheme !== 'https' && ! ($scheme === 'http' && $loopback)) {
            throw PayOrchestraConnectException::urlNotAllowed('https is required');
        }

        if (isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])) {
            throw PayOrchestraConnectException::urlNotAllowed('credentials, query and fragment are not allowed');
        }

        $authority = $host.(isset($parts['port']) ? ':'.$parts['port'] : '');

        if (! in_array($host, $this->allowedHosts(), true) && ! in_array($authority, $this->allowedHosts(), true)) {
            throw PayOrchestraConnectException::urlNotAllowed('host is not on the allowed list');
        }

        if (! $loopback && $this->blockPrivate() && $this->resolvesToPrivateAddress($host)) {
            throw PayOrchestraConnectException::urlNotAllowed('host resolves to a private address');
        }

        return $scheme.'://'.(str_contains($host, ':') ? '['.$host.']' : $host).(isset($parts['port']) ? ':'.$parts['port'] : '').rtrim($parts['path'] ?? '', '/');
    }

    private function relaxed(): bool
    {
        return app()->isLocal() || app()->runningUnitTests();
    }

    private function blockPrivate(): bool
    {
        return config('billing.payorchestra.block_private_addresses', true) !== false;
    }

    /**
     * @return list<string>
     */
    private function allowedHosts(): array
    {
        $configured = config('billing.payorchestra.connect_hosts', []);
        $hosts = [];

        foreach (is_array($configured) ? $configured : [] as $host) {
            if (is_string($host) && trim($host) !== '') {
                $hosts[] = strtolower(trim($host));
            }
        }

        return $hosts;
    }

    private function resolvesToPrivateAddress(string $host): bool
    {
        $isIp = filter_var($host, FILTER_VALIDATE_IP) !== false;
        $addresses = $isIp ? [$host] : $this->resolve($host);

        foreach ($addresses as $address) {
            if (filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<string>
     */
    private function resolve(string $host): array
    {
        $addresses = [];
        $records = @dns_get_record($host, DNS_A | DNS_AAAA);

        foreach ($records === false ? [] : $records as $record) {
            $address = $record['ip'] ?? $record['ipv6'] ?? null;

            if (is_string($address)) {
                $addresses[] = $address;
            }
        }

        return $addresses;
    }
}
