<?php

declare(strict_types=1);

namespace Moffhub\Billing\Bank\Links;

use InvalidArgumentException;
use Moffhub\Billing\Bank\Contracts\BankHostToHost;
use Moffhub\Billing\Bank\Health\ConnectionHealthCheck;
use Moffhub\Billing\Bank\Health\HealthReport;
use Moffhub\Billing\Bank\Iso20022Bank;
use Moffhub\Billing\NonCustodial\DestinationGuard;

/**
 * Many bank accounts per county (CBK and county tenders ask for up to 24),
 * each with its own bank profile and transport. One driver instance per
 * link, built on demand, so a failing bank never affects another.
 */
final class BankLinkRegistry
{
    public const int MAX_LINKS = 24;

    /** @var array<string, BankLink> */
    private array $links = [];

    /**
     * @param  iterable<BankLink>  $links
     */
    public function __construct(iterable $links = [])
    {
        foreach ($links as $link) {
            $this->add($link);
        }
    }

    public function add(BankLink $link): void
    {
        if (isset($this->links[$link->id])) {
            throw new InvalidArgumentException("Bank link [{$link->id}] already exists.");
        }

        foreach ($this->links as $existing) {
            if ($existing->accountKey() === $link->accountKey()) {
                throw new InvalidArgumentException('That bank account is already linked as ['.$existing->id.'].');
            }
        }

        if (count($this->links) >= self::MAX_LINKS) {
            throw new InvalidArgumentException('At most '.self::MAX_LINKS.' bank accounts can be linked.');
        }

        $this->assertCountyOwned($link);

        // Validate the settings now so a bad link is refused when added.
        $this->driverFor($link);

        $this->links[$link->id] = $link;
    }

    public function remove(string $id): void
    {
        unset($this->links[$id]);
    }

    public function count(): int
    {
        return count($this->links);
    }

    /**
     * @return array<string, BankLink>
     */
    public function all(): array
    {
        return $this->links;
    }

    public function get(string $id): BankLink
    {
        return $this->links[$id] ?? throw new InvalidArgumentException("Unknown bank link [{$id}].");
    }

    public function driver(string $id): BankHostToHost
    {
        return $this->driverFor($this->get($id));
    }

    /**
     * @return array<string, HealthReport> by link id
     */
    public function healthCheckAll(): array
    {
        $reports = [];

        foreach ($this->links as $link) {
            $reports[$link->id] = (new ConnectionHealthCheck($this->driverFor($link), $link->id, $link->label))->run();
        }

        return $reports;
    }

    private function driverFor(BankLink $link): BankHostToHost
    {
        return $link->driver ?? new Iso20022Bank($link->config, $link->transport);
    }

    /**
     * Refuse a link marked as platform-owned (or matching a platform-owned
     * account). An undeclared owner is allowed here so existing links keep
     * working; the host's status report shows it as unconfirmed.
     */
    private function assertCountyOwned(BankLink $link): void
    {
        $config = $link->config;
        $text = static fn (string $key): ?string => isset($config[$key]) && is_scalar($config[$key]) && trim((string) $config[$key]) !== '' ? trim((string) $config[$key]) : null;
        $sandbox = strtolower((string) $text('environment')) === 'sandbox';

        $verdict = DestinationGuard::fromConfig()->assess($text('owner'), (string) $text('account_number'), $text('account_holder') ?? $text('account_name'), $sandbox ? 'sandbox' : null);

        if ($verdict->failed() && ! $verdict->undeclared) {
            DestinationGuard::fromConfig()->assertAllowed($text('owner'), (string) $text('account_number'), $text('account_holder') ?? $text('account_name'), $sandbox ? 'sandbox' : null);
        }
    }
}
