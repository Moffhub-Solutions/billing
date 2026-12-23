<?php

declare(strict_types=1);

namespace Moffhub\Billing\Tests\Unit\NonCustodial;

use Moffhub\Billing\Bank\Links\BankLink;
use Moffhub\Billing\Bank\Links\BankLinkRegistry;
use Moffhub\Billing\NonCustodial\AccountOwner;
use Moffhub\Billing\NonCustodial\DestinationGuard;
use Moffhub\Billing\NonCustodial\DestinationVerdict;
use Moffhub\Billing\NonCustodial\PlatformAccountException;
use PHPUnit\Framework\TestCase;

final class DestinationGuardTest extends TestCase
{
    public function test_county_owner_passes(): void
    {
        $v = (new DestinationGuard)->assess('county', '174379', 'County Government', 'production');

        $this->assertSame(DestinationVerdict::PASS, $v->status);
        $this->assertSame(AccountOwner::County, $v->owner);
    }

    public function test_platform_owner_fails_and_throws(): void
    {
        $guard = new DestinationGuard;

        $this->assertTrue($guard->assess('platform', '1')->failed());
        $this->expectException(PlatformAccountException::class);
        $guard->assertAllowed('platform', '1');
    }

    public function test_platform_identifier_matches_ignoring_case_space_and_dashes(): void
    {
        $guard = new DestinationGuard(['0123-456 789', 'Moffhub Solutions Ltd']);

        $this->assertTrue($guard->assess('county', '0123456789')->failed());
        $this->assertTrue($guard->assess('county', '9', 'MOFFHUB solutions ltd')->failed());
        $this->assertTrue($guard->assess('county', '9', 'Nakuru County')->passed());
    }

    public function test_demo_only_outside_production(): void
    {
        $guard = new DestinationGuard;

        $this->assertTrue($guard->assess('demo', '1', null, 'local')->passed());
        $this->assertTrue($guard->assess('demo', '1', null, 'production')->failed());
    }

    public function test_unknown_warns_outside_production_and_fails_in_it(): void
    {
        $guard = new DestinationGuard;

        $this->assertSame(DestinationVerdict::WARN, $guard->assess(null, '1', null, 'local')->status);
        $this->assertSame(DestinationVerdict::FAIL, $guard->assess('', '1', null, 'production')->status);
        $this->assertSame(AccountOwner::Unknown, $guard->assess('nonsense', '1')->owner);
    }

    public function test_enforce_off_reports_without_throwing(): void
    {
        $guard = new DestinationGuard(enforce: false);
        $v = $guard->assertAllowed('platform', '1');

        $this->assertTrue($v->failed());
    }

    public function test_assess_provider_reads_config_keys(): void
    {
        $guard = new DestinationGuard(['400200']);

        $this->assertTrue($guard->assessProvider('mpesa', ['owner' => 'county', 'shortcode' => '174379'])->passed());
        $this->assertTrue($guard->assessProvider('mpesa', ['owner' => 'county', 'shortcode' => '400200'])->failed());
        $this->assertTrue($guard->assessProvider('bank', ['owner' => 'platform', 'account_number' => '1'])->failed());
    }

    public function test_a_county_owned_paystack_account_passes_with_or_without_a_subaccount(): void
    {
        $guard = new DestinationGuard([], true, 'production');

        $this->assertTrue($guard->assessProvider('paystack', ['owner' => 'county', 'secret_key' => 'sk_live_x'])->passed());
        $this->assertTrue($guard->assessProvider('paystack', ['owner' => 'county', 'secret_key' => 'sk_live_x', 'subaccount' => 'ACCT_x'])->passed());
    }

    public function test_a_moffhub_owned_paystack_account_passes_only_as_a_test_key_outside_production(): void
    {
        $staging = new DestinationGuard([], true, 'staging');
        $production = new DestinationGuard([], true, 'production');
        $config = ['owner' => 'platform', 'secret_key' => 'sk_test_moffhub'];

        $this->assertTrue($staging->assessProvider('paystack', $config)->passed());
        $this->assertTrue($production->assessProvider('paystack', $config)->failed());
        $this->assertTrue($staging->assessProvider('paystack', ['owner' => 'platform', 'secret_key' => 'sk_live_moffhub'])->failed(), 'A live key is never Moffhub-owned.');
        $this->assertTrue($staging->assessProvider('mpesa', ['owner' => 'platform', 'secret_key' => 'sk_test_x', 'shortcode' => '1'])->failed(), 'Only Paystack has a sandbox exception.');
    }

    public function test_bank_link_marked_platform_is_refused_but_undeclared_is_allowed(): void
    {
        $registry = new BankLinkRegistry;
        $base = ['bank_name' => 'generic_iso20022', 'environment' => 'sandbox'];

        $registry->add(new BankLink('ok', 'Ok', $base + ['account_number' => '111']));
        $registry->add(new BankLink('county', 'County', $base + ['account_number' => '222', 'owner' => 'county']));

        $this->expectException(PlatformAccountException::class);
        $registry->add(new BankLink('bad', 'Bad', $base + ['account_number' => '333', 'owner' => 'platform']));
    }
}
