<?php

declare(strict_types=1);

namespace Moffhub\Billing\Console\Commands;

use Illuminate\Console\Command;
use Moffhub\Billing\Exceptions\PayOrchestraConnectException;
use Moffhub\Billing\Services\PayOrchestraConnector;
use Moffhub\Billing\Support\PayOrchestra\ConnectResult;

class PayOrchestraConnectCommand extends Command
{
    protected $signature = 'billing:payorchestra-connect
        {code? : The single-use connect code (pcn_...); omit it to be asked, hidden, so it stays out of shell history}
        {--backbone= : The PayOrchestra address that issued the code}
        {--link= : The whole connect link from the PayOrchestra console (carries the code and the backbone)}
        {--ping : Ask PayOrchestra to deliver a signed test callback again}
        {--disconnect : Remove the stored credentials}
        {--force : Do not ask before disconnecting}';

    protected $description = 'Connect this app to PayOrchestra with a one-time code';

    public function handle(PayOrchestraConnector $connector): int
    {
        try {
            if ($this->option('disconnect') === true) {
                return $this->disconnect($connector);
            }

            if ($this->option('ping') === true) {
                return $this->report($connector->ping());
            }

            return $this->connect($connector);
        } catch (PayOrchestraConnectException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }
    }

    private function disconnect(PayOrchestraConnector $connector): int
    {
        if ($this->option('force') !== true && ! $this->confirm('Remove the PayOrchestra credentials from this app?', false)) {
            $this->line('Nothing changed.');

            return self::SUCCESS;
        }

        $connector->disconnect();
        $this->info('PayOrchestra credentials removed.');
        $this->cacheNotice();

        return self::SUCCESS;
    }

    private function connect(PayOrchestraConnector $connector): int
    {
        $code = $this->argument('code');
        $backbone = $this->option('backbone');
        $code = is_string($code) && $code !== '' ? $code : null;
        $backbone = is_string($backbone) && $backbone !== '' ? $backbone : null;

        $link = $this->option('link');

        if (is_string($link) && $link !== '') {
            [$code, $backbone] = $this->fromLink($link, $code, $backbone);
        }

        $code ??= $this->askForCode();

        if ($code === '') {
            $this->error('A connect code is required.');

            return self::FAILURE;
        }

        $backbone ??= $this->defaultBackbone();

        $result = $connector->connect($code, $backbone);
        $this->cacheNotice();

        return $this->report($result);
    }

    /**
     * @return array{0: string|null, 1: string|null}
     */
    private function fromLink(string $link, ?string $code, ?string $backbone): array
    {
        $query = parse_url($link, PHP_URL_QUERY);
        $params = [];

        if (is_string($query)) {
            parse_str($query, $params);
        }

        $linkCode = $params['connect'] ?? null;
        $linkBackbone = $params['backbone'] ?? null;

        return [
            $code ?? (is_string($linkCode) && $linkCode !== '' ? $linkCode : null),
            $backbone ?? (is_string($linkBackbone) && $linkBackbone !== '' ? $linkBackbone : null),
        ];
    }

    private function askForCode(): string
    {
        if (! $this->input->isInteractive()) {
            $line = fgets(STDIN);

            return $line === false ? '' : trim($line);
        }

        $answer = $this->secret('Connect code');

        return is_string($answer) ? trim($answer) : '';
    }

    private function defaultBackbone(): string
    {
        $hosts = config('billing.payorchestra.connect_hosts', []);
        $first = is_array($hosts) ? ($hosts[0] ?? null) : null;

        if (! is_string($first) || $first === '') {
            throw PayOrchestraConnectException::notConfigured('Pass --backbone or set billing.payorchestra.connect_hosts.');
        }

        return 'https://'.$first;
    }

    private function report(ConnectResult $result): int
    {
        if ($result->serviceName !== null) {
            $this->line('Product:   '.$result->serviceName.($result->serviceSlug !== null ? ' ('.$result->serviceSlug.')' : ''));
        }

        if ($result->referencePrefix !== null) {
            $this->line('Reference prefix: '.$result->referencePrefix);
        }

        $this->line('Status:    '.($result->enabled ? 'enabled' : 'off'));

        if (! $result->enabled) {
            $this->warn('This product is switched off in the PayOrchestra console. Switch it on there before taking payments.');
        }

        $this->line('Test callback: '.($result->delivered ? 'delivered' : 'NOT delivered').($result->httpStatus !== null ? ' (HTTP '.$result->httpStatus.')' : ''));

        if ($result->connected) {
            $this->info('Connected to PayOrchestra. '.$result->message);

            return self::SUCCESS;
        }

        $this->error($result->message);

        return self::FAILURE;
    }

    private function cacheNotice(): void
    {
        if (app()->configurationIsCached()) {
            $this->warn('Your config is cached: run php artisan config:cache so web requests and workers pick up the change.');
        }
    }
}
