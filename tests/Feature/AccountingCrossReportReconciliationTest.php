<?php

namespace Tests\Feature;

use App\Models\AccountingAccount;
use App\Models\Category;
use App\Models\InventoryValuationBalance;
use App\Models\Outlet;
use App\Models\Product;
use App\Models\Unit;
use App\Models\User;
use App\Services\AccountingLedgerService;
use App\Services\BalanceSheetService;
use App\Services\CashFlowService;
use App\Services\OpeningBalanceService;
use App\Services\ProfitLossService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

class AccountingCrossReportReconciliationTest extends TestCase
{
    use RefreshDatabase;

    private function owner(): User
    {
        $outlet = Outlet::firstOrCreate(['name' => Outlet::DEFAULT_NAME]);

        return User::factory()->create([
            'name' => 'Owner Rekonsiliasi',
            'username' => 'owner-cross-'.Str::random(8),
            'email' => Str::random(8).'@example.test',
            'role' => 'owner',
            'outlet_id' => $outlet->id,
            'is_active' => true,
            'password' => Hash::make('password'),
        ]);
    }

    private function activate(User $owner): void
    {
        foreach ([
            ['code' => '1000', 'name' => 'Kas Tunai', 'type' => 'asset', 'subtype' => 'cash'],
            ['code' => '1010', 'name' => 'Bank/QRIS', 'type' => 'asset', 'subtype' => 'bank'],
            ['code' => '1100', 'name' => 'Persediaan', 'type' => 'asset', 'subtype' => 'inventory'],
            ['code' => '1200', 'name' => 'Aset Tetap', 'type' => 'asset', 'subtype' => 'fixed_asset'],
            ['code' => '2000', 'name' => 'Utang Supplier', 'type' => 'liability', 'subtype' => 'payable'],
            ['code' => '3000', 'name' => 'Modal Pemilik', 'type' => 'equity', 'subtype' => 'capital'],
            ['code' => '4000', 'name' => 'Penjualan', 'type' => 'revenue', 'subtype' => 'sales'],
            ['code' => '5000', 'name' => 'HPP', 'type' => 'expense', 'subtype' => 'cost_of_goods_sold'],
            ['code' => '6000', 'name' => 'Beban Operasional', 'type' => 'expense', 'subtype' => 'operating_expense'],
        ] as $account) {
            AccountingAccount::create($account + ['is_active' => true]);
        }

        app(OpeningBalanceService::class)->post($owner, $owner->outlet, '2026-01-01', [
            'cash_balance' => '100000.00', 'bank_balance' => '50000.00', 'inventory_balance' => '80.00',
            'fixed_asset_balance' => '0.00', 'liabilities_balance' => '0.00', 'capital_balance' => '150080.00',
        ]);
    }

    private function account(string $subtype): int
    {
        return (int) AccountingAccount::where('subtype', $subtype)->value('id');
    }

    private function optionalAccounts(): void
    {
        foreach ([
            ['code' => '4100', 'name' => 'Keuntungan Penyesuaian Persediaan', 'type' => 'revenue', 'subtype' => 'inventory_adjustment_gain'],
            ['code' => '6100', 'name' => 'Beban Barang Rusak', 'type' => 'expense', 'subtype' => 'damaged_goods_expense'],
            ['code' => '6110', 'name' => 'Beban Selisih Stok', 'type' => 'expense', 'subtype' => 'stock_adjustment_expense'],
        ] as $account) {
            AccountingAccount::create($account + ['is_active' => true]);
        }
    }

    public function test_same_post_cutover_activity_reconciles_across_reports(): void
    {
        $owner = $this->owner();
        $this->activate($owner);
        $category = Category::create(['name' => 'Kategori Saldo', 'slug' => 'kategori-saldo', 'is_active' => true]);
        $unit = Unit::create(['name' => 'Kilogram', 'symbol' => 'kg', 'is_active' => true]);
        $product = Product::create([
            'category_id' => $category->id,
            'unit_id' => $unit->id,
            'code' => 'REC-SALE-001',
            'name' => 'Produk Saldo',
            'selling_price' => '20.00',
            'purchase_price' => '10.00',
            'is_active' => true,
        ]);
        InventoryValuationBalance::create([
            'outlet_id' => $owner->outlet_id,
            'product_id' => $product->id,
            'quantity' => '0.000',
            'inventory_value' => '0.00',
            'average_cost' => null,
        ]);
        app(AccountingLedgerService::class)->createJournal($owner->outlet, '2026-01-05', 'sale', 'Penjualan tunai', [
            ['account_id' => $this->account('cash'), 'debit' => '200.00'],
            ['account_id' => $this->account('sales'), 'credit' => '200.00'],
            ['account_id' => $this->account('cost_of_goods_sold'), 'debit' => '80.00'],
            ['account_id' => $this->account('inventory'), 'credit' => '80.00'],
        ], $owner);
        app(AccountingLedgerService::class)->createJournal($owner->outlet, '2026-01-05', 'operating_expense', 'Beban operasional', [
            ['account_id' => $this->account('operating_expense'), 'debit' => '50.00'],
            ['account_id' => $this->account('cash'), 'credit' => '50.00'],
        ], $owner);

        $balance = app(BalanceSheetService::class)->build($owner->outlet_id, '2026-01-31');
        $profitLoss = app(ProfitLossService::class)->build($owner->outlet_id, '2026-01-01', '2026-01-31');
        $cashFlow = app(CashFlowService::class)->build($owner->outlet_id, '2026-01-02', '2026-01-31');

        $this->assertTrue($balance['balanced']);
        $this->assertSame('150150.00', $balance['assets']['total_assets']);
        $this->assertSame('150150.00', $balance['total_liabilities_equity']);
        $this->assertSame('200.00', $profitLoss['net_sales']);
        $this->assertSame('80.00', $profitLoss['hpp']);
        $this->assertSame('50.00', $profitLoss['operating_expenses']);
        $this->assertSame('70.00', $profitLoss['net_profit']);
        $this->assertSame('150.00', $cashFlow['net_change']);
        $this->assertSame('150150.00', $cashFlow['ending_total']);
        $this->assertTrue($cashFlow['reconciled']);
    }

    public function test_inventory_adjustment_gain_is_included_without_creating_cash_flow(): void
    {
        $owner = $this->owner();
        $this->activate($owner);
        $this->optionalAccounts();

        $category = Category::create([
            'name' => 'Kategori Rekonsiliasi',
            'slug' => 'kategori-rekonsiliasi',
            'is_active' => true,
        ]);
        $unit = Unit::create([
            'name' => 'Kilogram',
            'symbol' => 'kg',
            'is_active' => true,
        ]);
        $product = Product::create([
            'category_id' => $category->id,
            'unit_id' => $unit->id,
            'code' => 'REC-001',
            'name' => 'Produk Rekonsiliasi',
            'selling_price' => '20.00',
            'purchase_price' => '10.00',
            'is_active' => true,
        ]);

        app(AccountingLedgerService::class)->createJournal($owner->outlet, '2026-01-05', 'stock_adjustment', 'Selisih persediaan positif', [
            ['account_id' => $this->account('inventory'), 'debit' => '10.00'],
            ['account_id' => $this->account('inventory_adjustment_gain'), 'credit' => '10.00'],
        ], $owner, 'StockHistory', 1);
        InventoryValuationBalance::create([
            'outlet_id' => $owner->outlet_id,
            'product_id' => $product->id,
            'quantity' => '9.000',
            'inventory_value' => '90.00',
            'average_cost' => '10.00',
        ]);

        $balance = app(BalanceSheetService::class)->build($owner->outlet_id, '2026-01-31');
        $profitLoss = app(ProfitLossService::class)->build($owner->outlet_id, '2026-01-01', '2026-01-31');
        $cashFlow = app(CashFlowService::class)->build($owner->outlet_id, '2026-01-01', '2026-01-31');

        $this->assertTrue($balance['balanced']);
        $this->assertSame('150090.00', $balance['assets']['total_assets']);
        $this->assertSame('150090.00', $balance['total_liabilities_equity']);
        $this->assertSame('10.00', $profitLoss['inventory_adjustment_gains']);
        $this->assertSame('10.00', $profitLoss['net_profit']);
        $this->assertSame('0.00', $cashFlow['net_change']);
        $this->assertTrue($cashFlow['reconciled']);
    }
}
