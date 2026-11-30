<?php

namespace Tests\Feature;

use App\Models\AccountingAccount;
use App\Models\AccountingSetting;
use App\Models\Category;
use App\Models\InventoryValuationBalance;
use App\Models\InventoryValuationMovement;
use App\Models\JournalEntry;
use App\Models\Outlet;
use App\Models\Product;
use App\Models\StockHistory;
use App\Models\Unit;
use App\Models\User;
use App\Services\AccountingPeriodService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AccountingPeriodHistoricalValidationTest extends TestCase
{
    use RefreshDatabase;

    public function test_closing_uses_inventory_replay_at_cutoff_not_current_balance(): void
    {
        $outlet = Outlet::create(['name' => 'Outlet Historis']);
        $owner = User::factory()->create(['role' => 'owner', 'outlet_id' => $outlet->id]);
        $category = Category::create(['name' => 'Buah Historis', 'is_active' => true]);
        $unit = Unit::create(['name' => 'Kilogram', 'symbol' => 'kg', 'type' => 'weight', 'is_active' => true]);
        $product = Product::create([
            'category_id' => $category->id,
            'unit_id' => $unit->id,
            'code' => 'HIST-0001',
            'name' => 'Produk Historis',
            'purchase_price' => '10.00',
            'selling_price' => '20.00',
            'is_active' => true,
        ]);
        AccountingSetting::create(['outlet_id' => $outlet->id, 'cutover_date' => '2026-08-01']);
        $inventory = AccountingAccount::create(['code' => '1100', 'name' => 'Persediaan', 'type' => 'asset', 'subtype' => 'inventory', 'is_active' => true]);
        $capital = AccountingAccount::create(['code' => '3000', 'name' => 'Modal', 'type' => 'equity', 'subtype' => 'capital', 'is_active' => true]);
        $opening = JournalEntry::create([
            'outlet_id' => $outlet->id,
            'journal_date' => '2026-08-01',
            'journal_type' => 'opening_balance',
            'description' => 'Opening historis',
            'created_by' => $owner->id,
        ]);
        $opening->lines()->create(['accounting_account_id' => $inventory->id, 'debit' => '100.00', 'credit' => '0.00']);
        $opening->lines()->create(['accounting_account_id' => $capital->id, 'debit' => '0.00', 'credit' => '100.00']);
        StockHistory::create([
            'outlet_id' => $outlet->id,
            'product_id' => $product->id,
            'user_id' => $owner->id,
            'type' => 'initial_stock',
            'quantity_before' => '0.000',
            'quantity_change' => '10.000',
            'quantity_after' => '10.000',
        ]);
        InventoryValuationMovement::create([
            'outlet_id' => $outlet->id,
            'product_id' => $product->id,
            'source_type' => JournalEntry::class,
            'source_id' => $opening->id,
            'movement_type' => 'opening_balance',
            'quantity_change' => '10.000',
            'value_change' => '100.00',
            'quantity_before' => '0.000',
            'quantity_after' => '10.000',
            'value_before' => '0.00',
            'value_after' => '100.00',
            'unit_cost' => '10.00',
            'idempotency_key' => 'historical-opening-'.$product->id,
        ]);
        $later = JournalEntry::create([
            'outlet_id' => $outlet->id,
            'journal_date' => '2026-09-01',
            'journal_type' => 'later_event',
            'description' => 'Event setelah cut-off',
            'created_by' => $owner->id,
        ]);
        InventoryValuationMovement::create([
            'outlet_id' => $outlet->id,
            'product_id' => $product->id,
            'source_type' => JournalEntry::class,
            'source_id' => $later->id,
            'movement_type' => 'stock_purchase',
            'quantity_change' => '5.000',
            'value_change' => '50.00',
            'quantity_before' => '10.000',
            'quantity_after' => '15.000',
            'value_before' => '100.00',
            'value_after' => '150.00',
            'unit_cost' => '10.00',
            'idempotency_key' => 'historical-later-'.$product->id,
        ]);
        InventoryValuationBalance::create([
            'outlet_id' => $outlet->id,
            'product_id' => $product->id,
            'quantity' => '15.000',
            'inventory_value' => '150.00',
            'average_cost' => '10.00',
        ]);

        $closure = app(AccountingPeriodService::class)->closePeriod($owner, $outlet, '2026-08-31');

        $this->assertSame('100.00', $closure->metadata['historical_inventory_value']);
        $this->assertSame('2026-08-31', AccountingSetting::where('outlet_id', $outlet->id)->firstOrFail()->closed_through_date->toDateString());
        $this->assertDatabaseCount('accounting_period_closures', 1);
    }
}
