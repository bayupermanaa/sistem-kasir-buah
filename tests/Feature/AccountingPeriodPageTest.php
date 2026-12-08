<?php

namespace Tests\Feature;

use App\Models\AccountingPeriodClosure;
use App\Models\AccountingSetting;
use App\Models\Outlet;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class AccountingPeriodPageTest extends TestCase
{
    use RefreshDatabase;

    public function test_owner_can_view_period_closing_page_without_supplier_information(): void
    {
        $owner = $this->owner();

        $this->actingAs($owner)
            ->get(route('accounting.period-closing.index'))
            ->assertOk()
            ->assertSee('Tutup Periode Akuntansi')
            ->assertSee($owner->outlet->name)
            ->assertSee('Belum ada')
            ->assertDontSee('Supplier')
            ->assertDontSee('Utang Supplier');
    }

    public function test_cashier_cannot_view_period_closing_page(): void
    {
        $cashier = $this->user('cashier');

        $this->actingAs($cashier)
            ->get(route('accounting.period-closing.index'))
            ->assertForbidden();
    }

    public function test_user_from_another_outlet_cannot_view_period_closing_page(): void
    {
        $default = Outlet::create(['name' => Outlet::DEFAULT_NAME]);
        $owner = $this->user('owner', $default);
        $other = Outlet::create(['name' => 'Outlet Lain']);
        $owner->update(['outlet_id' => $other->id]);

        $this->actingAs($owner)
            ->get(route('accounting.period-closing.index'))
            ->assertNotFound();
    }

    public function test_closing_button_and_post_are_disabled_when_feature_flag_is_off(): void
    {
        config()->set('accounting.period_closing_enabled', false);
        $owner = $this->owner();
        AccountingSetting::create(['outlet_id' => $owner->outlet_id, 'cutover_date' => now()->subDay()->toDateString()]);

        $this->actingAs($owner)
            ->get(route('accounting.period-closing.index'))
            ->assertOk()
            ->assertSee('Tutup Periode (Belum Aktif)')
            ->assertSee('disabled');

        $this->actingAs($owner)
            ->post(route('accounting.period-closing.close'), ['closed_through_date' => now()->toDateString()])
            ->assertNotFound();

        $this->assertDatabaseCount('accounting_period_closures', 0);
        $this->assertNull(AccountingSetting::where('outlet_id', $owner->outlet_id)->first()->closed_through_date);
    }

    public function test_closing_request_validates_date_when_explicitly_enabled_in_test(): void
    {
        $owner = $this->owner();
        config()->set('accounting.period_closing_enabled', true);

        $this->actingAs($owner)
            ->post(route('accounting.period-closing.close'), ['closed_through_date' => now()->addDay()->toDateString()])
            ->assertSessionHasErrors('closed_through_date');

        $this->assertDatabaseCount('accounting_period_closures', 0);
    }

    public function test_closing_history_is_scoped_to_the_active_outlet(): void
    {
        $owner = $this->owner();
        $other = Outlet::create(['name' => 'Outlet Historis Lain']);
        $otherUser = $this->user('owner', $other);
        AccountingPeriodClosure::create([
            'outlet_id' => $owner->outlet_id,
            'closed_through_date' => '2026-01-31',
            'closed_by' => $owner->id,
            'closed_at' => now(),
            'metadata' => ['journal_count' => 1, 'stock_balance_count' => 1],
        ]);
        AccountingPeriodClosure::create([
            'outlet_id' => $other->id,
            'closed_through_date' => '2026-02-28',
            'closed_by' => $otherUser->id,
            'closed_at' => now(),
            'metadata' => ['journal_count' => 9, 'stock_balance_count' => 9],
        ]);

        $this->actingAs($owner)
            ->get(route('accounting.period-closing.index'))
            ->assertOk()
            ->assertSee('31-01-2026')
            ->assertDontSee('28-02-2026');
    }

    private function owner(): User
    {
        $outlet = Outlet::create(['name' => Outlet::DEFAULT_NAME]);

        return $this->user('owner', $outlet);
    }

    private function user(string $role, Outlet $outlet = null): User
    {
        $outlet ??= Outlet::firstOrCreate(['name' => Outlet::DEFAULT_NAME]);

        return User::factory()->create([
            'name' => ucfirst($role),
            'username' => $role.'-period-'.str()->random(6),
            'email' => $role.'-period-'.str()->random(6).'@example.test',
            'role' => $role,
            'outlet_id' => $outlet->id,
            'is_active' => true,
            'password' => Hash::make('password'),
        ]);
    }
}
