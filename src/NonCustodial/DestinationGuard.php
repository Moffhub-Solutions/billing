<?php

declare(strict_types=1);

namespace Moffhub\Billing\NonCustodial;

use Illuminate\Container\Container;

/**
 * Checks that a settlement destination (a paybill, till, bank account or a
 * gateway merchant account) belongs to the county and not to the platform.
 *
 * The platform is designed so that it does not hold funds: money settles
 * straight into county-owned accounts and the platform only records, routes,
 * reconciles and instructs. This guard turns that into a check. It reads the
 * declared owner, and compares the identifier and holder name against a list
 * of platform-owned identifiers (`billing.non_custodial.platform_identifiers`).
 * It cannot prove who owns an account at a bank; the declaration is the
 * county's and the bank statement is the evidence.
 */
final readonly class DestinationGuard
{
    /**
     * @param  list<string>  $platformIdentifiers  account numbers, shortcodes or names owned by the platform operator
     */
    public function __construct(
        private array $platformIdentifiers = [],
        private bool $enforce = true,
        private ?string $environment = null,
    ) {}

    public static function fromConfig(): self
    {
        if (! function_exists('app') || ! Container::getInstance()->bound('config')) {
            return new self;
        }

        $raw = config('billing.non_custodial.platform_identifiers', '');
        $list = is_array($raw) ? array_map(static fn (mixed $v): string => is_scalar($v) ? (string) $v : '', $raw) : explode(',', is_scalar($raw) ? (string) $raw : '');
        $environment = config('app.env');

        return new self(
            array_values(array_filter(array_map(trim(...), $list), static fn (string $v): bool => $v !== '')),
            (bool) config('billing.non_custodial.enforce', true),
            is_string($environment) ? $environment : null,
        );
    }

    public function assess(?string $owner, string $identifier = '', ?string $holder = null, ?string $environment = null): DestinationVerdict
    {
        $environment ??= $this->environment;
        $production = $environment === 'production';
        $kind = AccountOwner::fromString($owner);

        if ($kind === AccountOwner::Platform) {
            return new DestinationVerdict(DestinationVerdict::FAIL, 'The destination is marked as a platform-owned account. Settlement must go to a county-owned account.', $kind);
        }

        foreach ([$identifier, (string) $holder] as $candidate) {
            if ($candidate !== '' && $this->isPlatformIdentifier($candidate)) {
                return new DestinationVerdict(DestinationVerdict::FAIL, 'The destination matches a platform-owned account ('.$candidate.'). Settlement must go to a county-owned account.', $kind);
            }
        }

        return match ($kind) {
            AccountOwner::County => new DestinationVerdict(DestinationVerdict::PASS, 'Declared county-owned.', $kind),
            AccountOwner::Demo => $production
                ? new DestinationVerdict(DestinationVerdict::FAIL, 'A demo destination is not allowed in production.', $kind)
                : new DestinationVerdict(DestinationVerdict::PASS, 'Demo destination (not production).', $kind),
            default => $production
                ? new DestinationVerdict(DestinationVerdict::FAIL, 'The owner of this destination is not declared. Declare it as county-owned.', $kind, true)
                : new DestinationVerdict(DestinationVerdict::WARN, 'The owner of this destination is not declared.', $kind, true),
        };
    }

    /** @throws PlatformAccountException when the verdict is a fail and enforcement is on */
    public function assertAllowed(?string $owner, string $identifier = '', ?string $holder = null, ?string $environment = null): DestinationVerdict
    {
        $verdict = $this->assess($owner, $identifier, $holder, $environment);

        if ($verdict->failed() && $this->enforce) {
            throw new PlatformAccountException($verdict);
        }

        return $verdict;
    }

    /**
     * Assess a provider's config block: reads owner, account_holder and the
     * first of shortcode, till_number, account_number, merchant_code. Paystack
     * with a `platform` owner passes only with a test key (`sk_test_`) outside
     * production.
     *
     * @param  array<string, mixed>  $config
     */
    public function assessProvider(string $provider, array $config): DestinationVerdict
    {
        $text = static fn (string $key): string => isset($config[$key]) && is_scalar($config[$key]) ? trim((string) $config[$key]) : '';
        $identifier = '';

        foreach (['shortcode', 'till_number', 'account_number', 'merchant_code'] as $key) {
            if ($text($key) !== '') {
                $identifier = $text($key);
                break;
            }
        }

        $environment = $text('app_environment') !== '' ? $text('app_environment') : null;
        $owner = $text('owner') !== '' ? $text('owner') : null;

        // Moffhub's own Paystack account exists for tests and sandbox only: a
        // platform-owned config passes with a test key outside production and
        // is a violation otherwise. A county's own account declares `county`.
        if ($provider === 'paystack' && AccountOwner::fromString($owner) === AccountOwner::Platform && str_starts_with($text('secret_key'), 'sk_test_') && ($environment ?? $this->environment) !== 'production') {
            return new DestinationVerdict(DestinationVerdict::PASS, 'Moffhub sandbox Paystack account (test keys, not production).', AccountOwner::Platform);
        }

        return $this->assess($owner, $identifier, $text('account_holder') !== '' ? $text('account_holder') : null, $environment);
    }

    private function isPlatformIdentifier(string $value): bool
    {
        $needle = self::normalise($value);

        foreach ($this->platformIdentifiers as $identifier) {
            if ($needle !== '' && $needle === self::normalise($identifier)) {
                return true;
            }
        }

        return false;
    }

    private static function normalise(string $value): string
    {
        return (string) preg_replace('/[^a-z0-9]/', '', strtolower($value));
    }
}
