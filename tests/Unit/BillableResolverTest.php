<?php

declare(strict_types=1);

namespace Moffhub\Billing\Tests\Unit;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Moffhub\Billing\Contracts\BillableInterface;
use Moffhub\Billing\Contracts\BillableResolver;
use Moffhub\Billing\Exceptions\BillableModelNotConfiguredException;
use Moffhub\Billing\Services\DefaultBillableResolver;
use Moffhub\Billing\Services\WalletService;
use Moffhub\Billing\Tests\BaseTestCase;
use Moffhub\Billing\Tests\Fixtures\Models\Company;
use Moffhub\Billing\Tests\Fixtures\Models\User;

class BillableResolverTest extends BaseTestCase
{
    private function requestFor(?object $user): Request
    {
        $request = Request::create('/');
        $request->setUserResolver(fn (): ?object => $user);

        return $request;
    }

    public function test_the_default_resolver_follows_the_configured_relation(): void
    {
        $company = Company::create(['name' => 'Resolved Co']);
        $user = User::create(['name' => 'U', 'email' => 'u@example.com', 'company_id' => $company->id]);

        $resolved = (new DefaultBillableResolver)->resolve($this->requestFor($user));

        $this->assertNotNull($resolved);
        $this->assertTrue($resolved->is($company));
    }

    public function test_the_default_resolver_returns_a_billable_user_itself(): void
    {
        $company = Company::create(['name' => 'Self Co']);

        $resolved = (new DefaultBillableResolver)->resolve($this->requestFor($company));

        $this->assertNotNull($resolved);
        $this->assertTrue($resolved->is($company));
    }

    public function test_with_no_relation_configured_a_non_billable_user_resolves_to_nothing(): void
    {
        $this->setConfig('billing.billable_relation', null);
        $company = Company::create(['name' => 'Linked Co']);
        $user = User::create(['name' => 'U', 'email' => 'u@example.com', 'company_id' => $company->id]);

        $this->assertNull((new DefaultBillableResolver)->resolve($this->requestFor($user)));
    }

    public function test_a_guest_resolves_to_nothing(): void
    {
        $this->assertNull((new DefaultBillableResolver)->resolve($this->requestFor(null)));
    }

    public function test_the_package_default_config_has_no_relation_and_no_model(): void
    {
        $defaults = require __DIR__.'/../../src/Config/billing.php';

        $this->assertNull($defaults['billable_relation']);
        $this->assertNull($defaults['billable_model']);
        $this->assertNull($defaults['billable_resolver']);
    }

    public function test_a_custom_resolver_from_config_is_used_by_the_controllers(): void
    {
        $company = Company::create(['name' => 'Custom Co']);
        $this->setConfig('billing.billable_resolver', FixedBillableResolver::class);
        FixedBillableResolver::$billable = $company;
        $this->app()->make(WalletService::class)->credit($company, 12);

        // The signed-in user is not linked to any company: only the resolver can find it.
        $user = User::create(['name' => 'Staff', 'email' => 'staff@example.com']);

        $this->actingAs($user)->getJson('/api/billing/wallet')
            ->assertOk()
            ->assertJsonPath('data.balance', 12);
    }

    public function test_a_resolver_that_does_not_implement_the_contract_is_rejected(): void
    {
        $this->setConfig('billing.billable_resolver', \stdClass::class);

        $this->expectException(\RuntimeException::class);
        $this->app()->make(BillableResolver::class);
    }

    public function test_the_helper_names_the_missing_billable_model(): void
    {
        $this->setConfig('billing.billable_model', null);

        $this->expectException(BillableModelNotConfiguredException::class);
        $this->expectExceptionMessage('billing.billable_model');
        billing_billable_model();
    }

    public function test_the_helper_returns_the_configured_model(): void
    {
        $this->assertSame(Company::class, billing_billable_model());
    }
}

class FixedBillableResolver implements BillableResolver
{
    public static ?Model $billable = null;

    public function resolve(Request $request): (Model&BillableInterface)|null
    {
        return self::$billable instanceof BillableInterface ? self::$billable : null;
    }
}
