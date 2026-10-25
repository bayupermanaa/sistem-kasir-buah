<?php

namespace Tests\Feature;

use App\Models\AccountingAccount;
use App\Models\AccountingSetting;
use App\Models\Category;
use App\Models\InventoryValuationBalance;
use App\Models\InventoryValuationMovement;
use App\Models\JournalEntry;
use App\Models\Outlet;
use App\Models\OutletProductStock;
use App\Models\Product;
use App\Models\StockHistory;
use App\Models\Unit;
use App\Models\User;
use App\Services\AccountingLedgerService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class StockAdjustmentAccountingTest extends TestCase
{
    use RefreshDatabase;

    public function test_adjustment_in_updates_stock_valuation_and_balanced_journal(): void
    {
        $context = $this->context();

        $this->actingAs($context['owner'])
            ->post(route('stocks.adjust.store', $context['product']), [
                'type' => 'adjustment_in',
                'quantity' => '0.125',
                'reason' => 'Selisih penerimaan',
                'idempotency_key' => (string) Str::uuid(),
            ])
            ->assertRedirect(route('products.index'));

        $this->assertSame('1.125', OutletProductStock::firstOrFail()->quantity);
        $this->assertDatabaseHas('inventory_valuation_balances', [
            'quantity' => '1.125',
            'inventory_value' => '112.50',
            'average_cost' => '100.00',
        ]);
        $this->assertDatabaseHas('stock_histories', [
            'type' => 'adjustment_in',
            'quantity_change' => '0.125',
            'quantity_after' => '1.125',
        ]);
        $this->assertDatabaseHas('journal_entries', [
            'journal_type' => 'stock_adjustment',
            'reference_type' => StockHistory::class,
        ]);

        $journal = JournalEntry::query()->where('journal_type', 'stock_adjustment')->with('lines.account')->firstOrFail();
        $this->assertSame(12.5, (float) $journal->lines->sum('debit'));
        $this->assertSame(12.5, (float) $journal->lines->sum('credit'));
        $this->assertSame('1100', (string) $journal->lines->firstWhere('debit', '12.50')->account->code);
        $this->assertSame('4100', (string) $journal->lines->firstWhere('credit', '12.50')->account->code);
    }

    public function test_adjustment_out_and_damaged_use_separate_expense_accounts_without_cash(): void
    {
        $context = $this->context();

        foreach ([
            ['type' => 'adjustment_out', 'code' => '6110', 'reason' => 'Selisih stok'],
            ['type' => 'damaged', 'code' => '6100', 'reason' => 'Buah rusak'],
        ] as $adjustment) {
            $this->actingAs($context['owner'])
                ->post(route('stocks.adjust.store', $context['product']), [
                    'type' => $adjustment['type'],
                    'quantity' => '0.100',
                    'reason' => $adjustment['reason'],
                    'idempotency_key' => (string) Str::uuid(),
                ])
                ->assertRedirect();

            $journal = JournalEntry::query()->where('journal_type', 'stock_adjustment')->latest('id')->with('lines.account')->firstOrFail();
            $this->assertSame(10.0, (float) $journal->lines->sum('debit'));
            $this->assertSame(10.0, (float) $journal->lines->sum('credit'));
            $this->assertSame($adjustment['code'], (string) $journal->lines->firstWhere('debit', '10.00')->account->code);
            $this->assertSame('1100', (string) $journal->lines->firstWhere('credit', '10.00')->account->code);
            $this->assertFalse($journal->lines->contains(fn ($line) => in_array($line->account->code, ['1000', '1010'], true)));
        }

        $this->assertSame('0.800', OutletProductStock::firstOrFail()->quantity);
        $this->assertSame('80.00', InventoryValuationBalance::firstOrFail()->inventory_value);
    }

    public function test_adjustment_requires_average_cost_before_mutation(): void
    {
        $context = $this->context();
        InventoryValuationBalance::query()->update(['average_cost' => null]);

        $this->actingAs($context['owner'])
            ->post(route('stocks.adjust.store', $context['product']), [
                'type' => 'adjustment_in',
                'quantity' => '0.100',
                'reason' => 'Tanpa biaya',
                'idempotency_key' => (string) Str::uuid(),
            ])
            ->assertSessionHasErrors('valuation');

        $this->assertSame('1.000', OutletProductStock::firstOrFail()->quantity);
        $this->assertDatabaseCount('stock_histories', 0);
        $this->assertDatabaseCount('inventory_valuation_movements', 0);
        $this->assertDatabaseCount('journal_entries', 1);

    }

    public function test_missing_account_rolls_back_before_stock_mutation(): void
    {
        $context = $this->context();
        AccountingAccount::query()->where('code', '6110')->delete();

        $this->actingAs($context['owner'])
            ->post(route('stocks.adjust.store', $context['product']), [
                'type' => 'adjustment_out',
                'quantity' => '0.100',
                'reason' => 'Akun hilang',
                'idempotency_key' => (string) Str::uuid(),
            ])
            ->assertSessionHasErrors('accounting');

        $this->assertSame('1.000', OutletProductStock::where('product_id', $context['product']->id)->firstOrFail()->quantity);
    }

    public function test_journal_failure_rolls_back_stock_history_and_valuation(): void
    {
        $context = $this->context();
        $this->mock(\App\Services\AccountingLedgerService::class, function ($mock): void {
            $mock->shouldReceive('createJournal')->once()->andThrow(new \RuntimeException('Simulasi kegagalan jurnal.'));
        });

        try {
            app(\App\Services\StockService::class)->adjustStock(
                $context['owner'],
                $context['outlet'],
                $context['product'],
                'adjustment_out',
                '0.100',
                'Uji rollback jurnal',
                idempotencyKey: (string) Str::uuid(),
            );
            $this->fail('Kegagalan jurnal seharusnya diteruskan.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('Simulasi kegagalan jurnal.', $exception->getMessage());
        }

        $this->assertSame('1.000', OutletProductStock::firstOrFail()->quantity);
        $this->assertDatabaseCount('stock_histories', 0);
        $this->assertDatabaseCount('inventory_valuation_movements', 0);
        $this->assertDatabaseCount('journal_entries', 1);
    }

    public function test_duplicate_key_is_rejected_without_second_mutation(): void
    {
        $context = $this->context();
        $key = (string) Str::uuid();
        $payload = [
            'type' => 'adjustment_out',
            'quantity' => '0.100',
            'reason' => 'Koreksi satu kali',
            'idempotency_key' => $key,
        ];

        $this->actingAs($context['owner'])->post(route('stocks.adjust.store', $context['product']), $payload)->assertRedirect();
        $this->actingAs($context['owner'])->post(route('stocks.adjust.store', $context['product']), $payload)->assertSessionHasErrors('idempotency_key');

        $this->assertSame('0.900', OutletProductStock::firstOrFail()->quantity);
        $this->assertDatabaseCount('stock_histories', 1);
        $this->assertDatabaseCount('inventory_valuation_movements', 1);
        $this->assertDatabaseCount('journal_entries', 2);
    }

    public function test_closed_period_is_rejected_before_mutation(): void
    {
        $context = $this->context();
        $context['owner']->outlet->accountingSetting()->update(['closed_through_date' => now()->toDateString()]);

        $this->actingAs($context['owner'])
            ->post(route('stocks.adjust.store', $context['product']), [
                'type' => 'adjustment_out',
                'quantity' => '0.100',
                'reason' => 'Periode tutup',
                'idempotency_key' => (string) Str::uuid(),
            ])
            ->assertSessionHasErrors('accounting');

    }

    public function test_insufficient_stock_is_rejected_before_mutation(): void
    {
        $context = $this->context(stockQuantity: '0.050', valuationQuantity: '0.050', valuationValue: '5.00');
        $this->actingAs($context['owner'])
            ->post(route('stocks.adjust.store', $context['product']), [
                'type' => 'adjustment_out',
                'quantity' => '0.100',
                'reason' => 'Stok kurang',
                'idempotency_key' => (string) Str::uuid(),
            ])
            ->assertSessionHasErrors('quantity');

        $this->assertSame('0.050', OutletProductStock::where('product_id', $context['product']->id)->firstOrFail()->quantity);
    }

    public function test_adjustment_uses_snapshot_average_after_product_purchase_price_changes(): void
    {
        $context = $this->context();
        $context['product']->update(['purchase_price' => '99999.00']);

        $this->actingAs($context['owner'])
            ->post(route('stocks.adjust.store', $context['product']), [
                'type' => 'adjustment_out',
                'quantity' => '0.100',
                'reason' => 'Uji snapshot biaya',
                'idempotency_key' => (string) Str::uuid(),
            ])
            ->assertRedirect();

        $movement = InventoryValuationMovement::query()->where('movement_type', 'adjustment_out')->firstOrFail();
        $this->assertSame('-10.00', $movement->value_change);
        $this->assertSame('100.00', $movement->unit_cost);
    }

    public function test_adjustment_out_to_zero_clears_inventory_value_and_average_cost(): void
    {
        $context = $this->context(stockQuantity: '0.500', valuationQuantity: '0.500', valuationValue: '50.00');

        $this->actingAs($context['owner'])
            ->post(route('stocks.adjust.store', $context['product']), [
                'type' => 'adjustment_out',
                'quantity' => '0.500',
                'reason' => 'Stok habis setelah koreksi',
                'idempotency_key' => (string) Str::uuid(),
            ])
            ->assertRedirect();

        $balance = InventoryValuationBalance::firstOrFail();
        $this->assertSame('0.000', $balance->quantity);
        $this->assertSame('0.00', $balance->inventory_value);
        $this->assertNull($balance->average_cost);
        $this->assertSame('0.000', OutletProductStock::firstOrFail()->quantity);
    }

    private function context(string $stockQuantity = '1.000', string $valuationQuantity = '1.000', string $valuationValue = '100.00'): array
    {
        $outlet = Outlet::firstOrCreate(['name' => Outlet::DEFAULT_NAME]);
        $owner = User::factory()->create(['role' => 'owner', 'outlet_id' => $outlet->id, 'is_active' => true]);
        $suffix = str()->random(8);
        $category = Category::create(['name' => 'Kategori '.$suffix, 'slug' => 'kategori-'.$suffix, 'is_active' => true]);
        $unit = Unit::create(['name' => 'Kilogram '.$suffix, 'symbol' => 'kg'.$suffix, 'is_active' => true]);
        $product = Product::create([
            'category_id' => $category->id,
            'unit_id' => $unit->id,
            'code' => 'ADJ-'.$suffix,
            'name' => 'Produk Adjustment '.$suffix,
            'purchase_price' => '100.00',
            'selling_price' => '150.00',
            'is_active' => true,
        ]);
        OutletProductStock::create([
            'outlet_id' => $outlet->id,
            'product_id' => $product->id,
            'quantity' => $stockQuantity,
            'minimum_stock' => '0.000',
        ]);
        InventoryValuationBalance::create([
            'outlet_id' => $outlet->id,
            'product_id' => $product->id,
            'quantity' => $valuationQuantity,
            'inventory_value' => $valuationValue,
            'average_cost' => '100.00',
        ]);

        foreach ([
            ['code' => '1000', 'name' => 'Kas Tunai', 'type' => 'asset', 'subtype' => 'cash'],
            ['code' => '1100', 'name' => 'Persediaan', 'type' => 'asset', 'subtype' => 'inventory'],
            ['code' => '3000', 'name' => 'Modal Pemilik', 'type' => 'equity', 'subtype' => 'capital'],
            ['code' => '4100', 'name' => 'Keuntungan Penyesuaian Persediaan', 'type' => 'revenue', 'subtype' => 'inventory_adjustment_gain'],
            ['code' => '6100', 'name' => 'Beban Barang Rusak', 'type' => 'expense', 'subtype' => 'damaged_goods_expense'],
            ['code' => '6110', 'name' => 'Beban Selisih Stok', 'type' => 'expense', 'subtype' => 'stock_adjustment_expense'],
        ] as $account) {
            AccountingAccount::firstOrCreate(['code' => $account['code']], $account + ['is_active' => true]);
        }

        AccountingSetting::create(['outlet_id' => $outlet->id, 'cutover_date' => now()->toDateString()]);
        app(AccountingLedgerService::class)->createJournal(
            $outlet,
            now()->toDateString(),
            'opening_balance',
            'Saldo awal test',
            [
                ['account_id' => AccountingAccount::where('code', '1000')->value('id'), 'debit' => '100.00', 'credit' => '0.00'],
                ['account_id' => AccountingAccount::where('code', '3000')->value('id'), 'debit' => '0.00', 'credit' => '100.00'],
            ],
            $owner,
        );

        return compact('outlet', 'owner', 'product');
    }
}
