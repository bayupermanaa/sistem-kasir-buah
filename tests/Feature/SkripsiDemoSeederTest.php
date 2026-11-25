<?php

namespace Tests\Feature;

use App\Models\JournalEntry;
use App\Models\Outlet;
use App\Models\Product;
use App\Models\Recipe;
use App\Models\StockPurchase;
use App\Models\Transaction;
use App\Models\ProductionBatch;
use App\Models\TransactionItem;
use App\Models\Unit;
use App\Models\User;
use Database\Seeders\SkripsiAccountingAccountSeeder;
use Database\Seeders\SkripsiDemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class SkripsiDemoSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_skripsi_demo_seeder_is_repeatable_and_creates_three_month_sales(): void
    {
        config(['database.connections.sqlite.database' => 'sistem_kasir_buah_skripsi_test']);

        $outlet = Outlet::create(['name' => Outlet::DEFAULT_NAME, 'created_at' => now(), 'updated_at' => now()]);
        User::create([
            'name' => 'Owner', 'username' => 'owner', 'email' => 'owner@example.test',
            'password' => Hash::make('password'), 'role' => 'owner', 'outlet_id' => $outlet->id,
            'is_active' => true,
        ]);
        User::create([
            'name' => 'Cashier', 'username' => 'cashier', 'email' => 'cashier@example.test',
            'password' => Hash::make('password'), 'role' => 'cashier', 'outlet_id' => $outlet->id,
            'is_active' => true,
        ]);

        Artisan::call('db:seed', ['--class' => SkripsiAccountingAccountSeeder::class, '--no-interaction' => true]);
        Artisan::call('db:seed', ['--class' => SkripsiDemoSeeder::class, '--no-interaction' => true]);
        Artisan::call('db:seed', ['--class' => SkripsiDemoSeeder::class, '--no-interaction' => true]);

        $this->assertSame(12, Transaction::query()->where('idempotency_key', 'like', 'skripsi-sale-%')->count());
        $this->assertSame(9, Transaction::query()->where('idempotency_key', 'like', 'processed-sale-%')->count());
        $this->assertSame(6, StockPurchase::query()->where('idempotency_key', 'like', 'skripsi-purchase-%')->count());
        $this->assertSame(11, Product::query()->count());
        $this->assertSame(3, Unit::query()->count());
        $this->assertSame(7, Recipe::query()->count());
        $this->assertSame(9, ProductionBatch::query()->count());
        $this->assertSame(37, JournalEntry::query()->count());
        $this->assertSame('213000.00', number_format((float) Transaction::query()->whereBetween('created_at', ['2026-08-01 00:00:00', '2026-08-31 23:59:59'])->sum('total'), 2, '.', ''));
        $this->assertSame('267250.00', number_format((float) Transaction::query()->whereBetween('created_at', ['2026-09-01 00:00:00', '2026-09-30 23:59:59'])->sum('total'), 2, '.', ''));
        $this->assertSame('303500.00', number_format((float) Transaction::query()->whereBetween('created_at', ['2026-10-01 00:00:00', '2026-10-31 23:59:59'])->sum('total'), 2, '.', ''));
        $this->assertSame(0, TransactionItem::query()->whereNull('hpp_amount')->count());
        $this->assertSame(1, JournalEntry::query()->where('journal_type', 'opening_balance')->count());
        $this->assertSame(21, Transaction::query()->whereBetween('created_at', ['2026-08-01 00:00:00', '2026-10-31 23:59:59'])->count());
        $this->assertSame(7, Transaction::query()->whereBetween('created_at', ['2026-08-01 00:00:00', '2026-08-31 23:59:59'])->count());
        $this->assertSame(7, Transaction::query()->whereBetween('created_at', ['2026-09-01 00:00:00', '2026-09-30 23:59:59'])->count());
        $this->assertSame(7, Transaction::query()->whereBetween('created_at', ['2026-10-01 00:00:00', '2026-10-31 23:59:59'])->count());
        $this->assertSame(0, DB::table('outlet_product_stocks')->where('quantity', '<', 0)->count());
        $this->assertSame(0, DB::table('journal_lines')->select('journal_entry_id')->groupBy('journal_entry_id')->havingRaw('SUM(debit) <> SUM(credit)')->count());

        $openingValuation = DB::table('inventory_valuation_movements')
            ->where('movement_type', 'opening_balance')
            ->sum('value_change');
        $openingLedger = DB::table('journal_lines as lines')
            ->join('journal_entries as entries', 'entries.id', '=', 'lines.journal_entry_id')
            ->join('accounting_accounts as accounts', 'accounts.id', '=', 'lines.accounting_account_id')
            ->where('entries.journal_type', 'opening_balance')
            ->where('accounts.code', '1100')
            ->selectRaw('SUM(lines.debit - lines.credit) as total')
            ->value('total');
        $valuationBalance = DB::table('inventory_valuation_balances')->sum('inventory_value');
        $ledgerBalance = DB::table('journal_lines as lines')
            ->join('accounting_accounts as accounts', 'accounts.id', '=', 'lines.accounting_account_id')
            ->where('accounts.code', '1100')
            ->selectRaw('SUM(lines.debit - lines.credit) as total')
            ->value('total');

        $this->assertSame('638000.00', number_format((float) $openingValuation, 2, '.', ''));
        $this->assertSame('638000.00', number_format((float) $openingLedger, 2, '.', ''));
        $this->assertSame(
            number_format((float) $valuationBalance, 2, '.', ''),
            number_format((float) $ledgerBalance, 2, '.', '')
        );
    }
}
