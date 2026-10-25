<?php

namespace Tests\Feature;

use App\Models\AccountingPeriodClosure;
use App\Models\AccountingAccount;
use App\Models\AccountingSetting;
use App\Models\JournalEntry;
use App\Models\Outlet;
use App\Models\User;
use App\Services\AccountingPeriodService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use LogicException;
use Tests\TestCase;

class AccountingPeriodClosureTest extends TestCase
{
    use RefreshDatabase;

    public function test_closed_period_guard_rejects_on_and_before_date_and_allows_after(): void
    {
        $outlet = Outlet::create(['name' => 'Outlet Periode']);
        AccountingSetting::create([
            'outlet_id' => $outlet->id,
            'cutover_date' => '2026-01-01',
            'closed_through_date' => '2026-03-31',
        ]);
        $service = app(AccountingPeriodService::class);

        try {
            $service->assertPostingAllowed($outlet, '2026-03-31', 'expense_date');
            $this->fail('Closed period should be rejected.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('expense_date', $exception->errors());
        }

        $this->assertNotNull($service->assertPostingAllowed($outlet, '2026-04-01', 'expense_date'));
    }

    public function test_period_closure_records_are_append_only(): void
    {
        $outlet = Outlet::create(['name' => 'Outlet Append Only']);
        $user = User::factory()->create(['role' => 'owner', 'outlet_id' => $outlet->id]);
        $closure = AccountingPeriodClosure::create([
            'outlet_id' => $outlet->id,
            'previous_closed_through_date' => null,
            'closed_through_date' => '2026-03-31',
            'closed_by' => $user->id,
            'closed_at' => Carbon::parse('2026-04-01 09:00:00'),
            'metadata' => ['status' => 'validated'],
        ]);

        $this->expectException(LogicException::class);
        $closure->update(['metadata' => ['status' => 'changed']]);
    }

    public function test_valid_closing_updates_setting_and_creates_one_audit_record(): void
    {
        [$outlet, $owner] = $this->closingContext();
        $date = Carbon::today()->toDateString();

        $closure = app(AccountingPeriodService::class)->closePeriod($owner, $outlet, $date);

        $this->assertSame($date, $closure->closed_through_date->toDateString());
        $this->assertSame($date, AccountingSetting::where('outlet_id', $outlet->id)->first()->closed_through_date->toDateString());
        $this->assertDatabaseCount('accounting_period_closures', 1);

        $this->expectException(ValidationException::class);
        app(AccountingPeriodService::class)->closePeriod($owner, $outlet, $date);
    }

    public function test_invalid_closing_does_not_change_setting_or_audit_trail(): void
    {
        [$outlet, $owner] = $this->closingContext();
        $setting = AccountingSetting::where('outlet_id', $outlet->id)->firstOrFail();
        $unbalanced = JournalEntry::create([
            'outlet_id' => $outlet->id,
            'journal_date' => Carbon::today()->toDateString(),
            'journal_type' => 'test_unbalanced',
            'description' => 'Test',
            'created_by' => $owner->id,
        ]);
        $accounts = AccountingAccount::whereIn('code', ['1000', '3000'])->get();
        $unbalanced->lines()->create(['accounting_account_id' => $accounts->first()->id, 'debit' => '10.00', 'credit' => '0.00']);
        $unbalanced->lines()->create(['accounting_account_id' => $accounts->last()->id, 'debit' => '0.00', 'credit' => '5.00']);

        try {
            app(AccountingPeriodService::class)->closePeriod($owner, $outlet, Carbon::today()->toDateString());
            $this->fail('Unbalanced journal should block closing.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('period', $exception->errors());
        }

        $this->assertNull($setting->fresh()->closed_through_date);
        $this->assertDatabaseCount('accounting_period_closures', 0);
    }

    public function test_future_and_backward_closing_are_rejected(): void
    {
        [$outlet, $owner] = $this->closingContext();
        $service = app(AccountingPeriodService::class);
        $today = Carbon::today();

        try {
            $service->closePeriod($owner, $outlet, $today->copy()->addDay()->toDateString());
            $this->fail('Future closing should be rejected.');
        } catch (ValidationException) {
            $this->addToAssertionCount(1);
        }

        $service->closePeriod($owner, $outlet, $today->toDateString());

        try {
            $service->closePeriod($owner, $outlet, $today->copy()->subDay()->toDateString());
            $this->fail('Backward closing should be rejected.');
        } catch (ValidationException) {
            $this->addToAssertionCount(1);
        }
    }

    private function closingContext(): array
    {
        $outlet = Outlet::create(['name' => 'Outlet Closing '.str()->random(5)]);
        $owner = User::factory()->create(['role' => 'owner', 'outlet_id' => $outlet->id]);
        AccountingSetting::create([
            'outlet_id' => $outlet->id,
            'cutover_date' => Carbon::today()->subDays(10)->toDateString(),
            'closed_through_date' => null,
        ]);
        $cash = AccountingAccount::create(['code' => '1000', 'name' => 'Kas Tunai', 'type' => 'asset', 'subtype' => 'cash', 'is_active' => true]);
        $capital = AccountingAccount::create(['code' => '3000', 'name' => 'Modal Pemilik', 'type' => 'equity', 'subtype' => 'capital', 'is_active' => true]);
        $opening = JournalEntry::create([
            'outlet_id' => $outlet->id,
            'journal_date' => Carbon::today()->subDays(10)->toDateString(),
            'journal_type' => 'opening_balance',
            'description' => 'Saldo awal test',
            'created_by' => $owner->id,
        ]);
        $opening->lines()->create(['accounting_account_id' => $cash->id, 'debit' => '100.00', 'credit' => '0.00']);
        $opening->lines()->create(['accounting_account_id' => $capital->id, 'debit' => '0.00', 'credit' => '100.00']);

        return [$outlet, $owner];
    }
}
