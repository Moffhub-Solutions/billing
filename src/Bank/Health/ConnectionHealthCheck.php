<?php

declare(strict_types=1);

namespace Moffhub\Billing\Bank\Health;

use Moffhub\Billing\Bank\Contracts\BankHostToHost;
use Moffhub\Billing\Bank\Data\BankInstruction;
use Throwable;

/**
 * Proves a bank link works, pass or fail, for an evaluator.
 *
 * Checks, in order:
 * 1. channel: the transport reaches the bank (probe or, if the bank publishes
 *    no health endpoint, a skip that does not count as proof);
 * 2. statement: a camt.053 (or MT940) for today is fetched and parsed;
 * 3. round trip (sandbox only): a KES 1.00 pain.001 goes out and a pain.002
 *    ACSC comes back. Never run against a live bank, because it would move
 *    money; live proof is the authenticated probe plus the statement fetch.
 *
 * A live link passes only when the statement fetch succeeds.
 */
final class ConnectionHealthCheck
{
    public function __construct(
        private readonly BankHostToHost $driver,
        private readonly string $linkId = 'default',
        private readonly string $label = 'Bank link',
    ) {}

    public function run(): HealthReport
    {
        $description = $this->driver->describe();
        $sandbox = ($description['environment'] ?? null) === 'sandbox';
        $checks = [];

        $checks[] = $this->timed('Channel reachable', function (): array {
            $health = $this->driver->channelHealth();

            return match ($health->status) {
                'healthy' => [HealthCheckResult::PASS, $health->message ?? 'The bank channel answered.'],
                'unknown' => [HealthCheckResult::SKIP, $health->message ?? 'Not probed.'],
                default => [HealthCheckResult::FAIL, $health->message ?? 'The bank channel is down.'],
            };
        });

        $today = gmdate('Y-m-d');
        $checks[] = $this->timed('Statement fetched and parsed', function () use ($today): array {
            $statement = $this->driver->fetchStatement($today, $today);

            return [HealthCheckResult::PASS, 'Statement '.$statement->statementId.' read, '.count($statement->entries).' entries.'];
        });

        if ($sandbox) {
            $checks[] = $this->timed('Payment round trip (pain.001 to pain.002)', function (): array {
                $response = $this->driver->disburse(new BankInstruction(
                    reference: self::uuid(),
                    amountMinor: 100,
                    currency: 'KES',
                    recipientIdentifier: '1234567890',
                    recipientName: 'Health check',
                    reason: 'Connection health check',
                    metadata: ['destination_provider' => 'kcb'],
                ));

                return $response->settled()
                    ? [HealthCheckResult::PASS, 'Instruction accepted and settled (simulated bank), reference '.($response->bankReference ?? 'n/a').'.']
                    : [HealthCheckResult::FAIL, 'Instruction ended as '.$response->status.($response->failureReason !== null ? ': '.$response->failureReason : '').'.'];
            });
        } else {
            $checks[] = new HealthCheckResult('Payment round trip (pain.001 to pain.002)', HealthCheckResult::SKIP, 'Not run on a live bank: it would move money. The statement fetch is the live proof.');
        }

        return new HealthReport($this->linkId, $this->label, $description, $checks, gmdate('Y-m-d H:i:s'));
    }

    private static function uuid(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0F) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3F) | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }

    /**
     * @param  callable(): array{0: string, 1: string}  $check
     */
    private function timed(string $name, callable $check): HealthCheckResult
    {
        $started = microtime(true);

        try {
            [$status, $detail] = $check();
        } catch (Throwable $e) {
            [$status, $detail] = [HealthCheckResult::FAIL, (new \ReflectionClass($e))->getShortName().': '.$e->getMessage()];
        }

        return new HealthCheckResult($name, $status, $detail, (microtime(true) - $started) * 1000);
    }
}
