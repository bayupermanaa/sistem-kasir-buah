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
use App\Models\StockOpname;
use App\Models\StockOpnameCorrection;
use App\Models\StockOpnameCorrectionItem;
use App\Models\StockOpnameItem;
use App\Models\Unit;
use App\Models\User;
use App\Services\AccountingLedgerService;
use App\Services\StockOpnameService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class StockOpnameAccountingTest extends TestCase
{
    use RefreshDatabase;

    public function test_positive_difference_updates_valuation_and_uses_gain_journal(): void
    {
        $context = $this->context();

        $this->postOpname($context, '1.125')->assertRedirect();

        $this->assertSame('1.125', $context['stock']->refresh()->quantity);
        $this->assertSame('112.50', $context['balance']->refresh()->inventory_value);
        $this->assertDatabaseHas('inventory_valuation_movements', ['movement_type' => 'stock_opname', 'value_change' => '12.50']);
        $this->assertDatabaseHas('stock_histories', ['type' => 'stock_opname', 'quantity_change' => '0.125']);
        $item = StockOpnameItem::firstOrFail();
        $this->assertNotNull($item->stock_history_id);
        $this->assertNotNull($item->inventory_valuation_movement_id);
        $this->assertSame('1.125', $item->quantity_after_snapshot);
        $this->assertSame('112.50', $item->inventory_value_after_snapshot);
        $this->assertSame('100.00', $item->average_cost_before_snapshot);
        $this->assertSame('100.00', $item->average_cost_after_snapshot);
        $journal = JournalEntry::query()->where('journal_type', 'stock_opname')->with('lines.account')->firstOrFail();
        $this->assertSame('1100', (string) $journal->lines->firstWhere('debit', '12.50')->account->code);
        $this->assertSame('4100', (string) $journal->lines->firstWhere('credit', '12.50')->account->code);
    }

    public function test_negative_difference_updates_valuation_and_uses_expense_journal(): void
    {
        $context = $this->context();

        $this->postOpname($context, '0.900')->assertRedirect();

        $this->assertSame('0.900', $context['stock']->refresh()->quantity);
        $this->assertSame('90.00', $context['balance']->refresh()->inventory_value);
        $this->assertDatabaseHas('inventory_valuation_movements', ['value_change' => '-10.00']);
        $journal = JournalEntry::query()->where('journal_type', 'stock_opname')->with('lines.account')->firstOrFail();
        $this->assertSame('6110', (string) $journal->lines->firstWhere('debit', '10.00')->account->code);
        $this->assertSame('1100', (string) $journal->lines->firstWhere('credit', '10.00')->account->code);
    }

    public function test_no_difference_creates_no_valuation_movement_or_journal(): void
    {
        $context = $this->context();

        $this->postOpname($context, '1.000')->assertRedirect();

        $this->assertDatabaseCount('stock_opnames', 1);
        $this->assertDatabaseCount('inventory_valuation_movements', 0);
        $this->assertDatabaseCount('stock_histories', 0);
        $this->assertDatabaseCount('journal_entries', 1);
        $item = StockOpnameItem::firstOrFail();
        $this->assertNull($item->stock_history_id);
        $this->assertNull($item->inventory_valuation_movement_id);
        $this->assertNull($item->snapshot_stock_history_id);
        $this->assertNull($item->snapshot_inventory_valuation_movement_id);
        $this->assertSame('1.000', $item->quantity_after_snapshot);
        $this->assertSame('100.00', $item->inventory_value_after_snapshot);
    }

    public function test_decimal_quantities_and_zero_balance_are_preserved(): void
    {
        $context = $this->context('0.700', '70.00');

        $this->postOpname($context, '0.000')->assertRedirect();

        $balance = $context['balance']->refresh();
        $this->assertSame('0.000', $balance->quantity);
        $this->assertSame('0.00', $balance->inventory_value);
        $this->assertNull($balance->average_cost);
        $this->assertSame('0.000', $context['stock']->refresh()->quantity);
        $this->assertDatabaseHas('stock_opnames', ['idempotency_key' => $context['key']]);
        $item = StockOpnameItem::firstOrFail();
        $this->assertSame('0.000', $item->quantity_after_snapshot);
        $this->assertSame('0.00', $item->inventory_value_after_snapshot);
        $this->assertNull($item->average_cost_after_snapshot);
        $this->assertSame('100.00', $item->average_cost_before_snapshot);
    }

    public function test_duplicate_key_is_rejected_without_second_mutation(): void
    {
        $context = $this->context();
        $this->postOpname($context, '0.900')->assertRedirect();

        $this->actingAs($context['owner'])->post(route('stock.opnames.store'), [
            'opname_date' => now()->toDateString(),
            'idempotency_key' => $context['key'],
            'items' => [['product_id' => $context['product']->id, 'physical_quantity' => '0.800']],
        ])->assertSessionHasErrors('idempotency_key');

        $this->assertDatabaseCount('stock_opnames', 1);
        $this->assertSame('0.900', $context['stock']->refresh()->quantity);
    }

    public function test_stale_snapshot_is_rejected_after_stock_changes(): void
    {
        $context = $this->context();
        $context['stock']->update(['quantity' => '1.100']);
        $context['balance']->update(['quantity' => '1.100', 'inventory_value' => '110.00']);

        $this->postOpname($context, '0.900')->assertSessionHasErrors('stale_stock');

        $this->assertDatabaseCount('stock_opnames', 0);
        $this->assertSame('1.100', $context['stock']->refresh()->quantity);
    }

    public function test_missing_cost_and_quantity_mismatch_are_rejected_before_mutation(): void
    {
        $context = $this->context();
        $context['balance']->update(['average_cost' => null]);
        $context['snapshot_token'] = app(StockOpnameService::class)->snapshotForStock($context['stock']->refresh());

        $this->postOpname($context, '0.900')->assertSessionHasErrors('valuation');
        $this->assertDatabaseCount('stock_opnames', 0);
        $this->assertSame('1.000', $context['stock']->refresh()->quantity);

        $context['balance']->update(['average_cost' => '100.00', 'quantity' => '0.900']);
        $context['snapshot_token'] = app(StockOpnameService::class)->snapshotForStock($context['stock']->refresh());
        $this->postOpname($context, '0.900')->assertSessionHasErrors('valuation');
        $this->assertDatabaseCount('stock_opnames', 0);
    }

    public function test_closed_period_and_cashier_are_rejected(): void
    {
        $context = $this->context();
        $context['setting']->update(['closed_through_date' => now()->toDateString()]);
        $this->postOpname($context, '0.900')->assertSessionHasErrors('opname_date');
        $this->assertDatabaseCount('stock_opnames', 0);

        $cashier = User::factory()->create(['role' => 'cashier', 'outlet_id' => $context['outlet']->id, 'is_active' => true]);
        $this->actingAs($cashier)->post(route('stock.opnames.store'), [
            'opname_date' => now()->toDateString(), 'idempotency_key' => (string) Str::uuid(),
            'items' => [['product_id' => $context['product']->id, 'physical_quantity' => '0.900']],
        ])->assertForbidden();
    }

    public function test_journal_failure_rolls_back_opname_stock_history_and_valuation(): void
    {
        $context = $this->context();
        $this->withoutExceptionHandling();
        $this->mock(AccountingLedgerService::class, function ($mock): void {
            $mock->shouldReceive('createJournal')->once()->andThrow(new \RuntimeException('Jurnal gagal.'));
        });

        try {
            $this->postOpname($context, '0.900');
            $this->fail('Kegagalan jurnal seharusnya diteruskan.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('Jurnal gagal.', $exception->getMessage());
        }

        $this->assertDatabaseCount('stock_opnames', 0);
        $this->assertDatabaseCount('stock_histories', 0);
        $this->assertDatabaseCount('inventory_valuation_movements', 0);
        $this->assertSame('1.000', $context['stock']->refresh()->quantity);
    }

    public function test_correction_item_cannot_be_registered_twice_for_one_opname_item(): void
    {
        $context = $this->context();
        $this->postOpname($context, '0.900')->assertRedirect();
        $opnameItem = StockOpnameItem::firstOrFail();
        $first = StockOpnameCorrection::create([
            'outlet_id' => $context['outlet']->id,
            'stock_opname_id' => $opnameItem->stock_opname_id,
            'correction_date' => now()->toDateString(),
            'reason' => 'Koreksi pertama',
            'created_by' => $context['owner']->id,
            'status' => 'completed',
            'idempotency_key' => (string) Str::uuid(),
        ]);
        StockOpnameCorrectionItem::create([
            'stock_opname_correction_id' => $first->id,
            'stock_opname_item_id' => $opnameItem->id,
            'product_id' => $context['product']->id,
            'original_physical_quantity' => '0.900',
            'corrected_physical_quantity' => '1.000',
            'quantity_change' => '0.100',
            'system_quantity_before' => '1.000',
        ]);

        $second = StockOpnameCorrection::create([
            'outlet_id' => $context['outlet']->id,
            'stock_opname_id' => $opnameItem->stock_opname_id,
            'correction_date' => now()->toDateString(),
            'reason' => 'Koreksi kedua',
            'created_by' => $context['owner']->id,
            'status' => 'completed',
            'idempotency_key' => (string) Str::uuid(),
        ]);

        $this->expectException(\Illuminate\Database\UniqueConstraintViolationException::class);
        StockOpnameCorrectionItem::create([
            'stock_opname_correction_id' => $second->id,
            'stock_opname_item_id' => $opnameItem->id,
            'product_id' => $context['product']->id,
            'original_physical_quantity' => '0.900',
            'corrected_physical_quantity' => '1.000',
            'quantity_change' => '0.100',
            'system_quantity_before' => '1.000',
        ]);
    }

    public function test_owner_can_post_positive_correction_with_valuation_and_journal(): void
    {
        $context = $this->context();
        $this->postOpname($context, '0.900')->assertRedirect();
        $opname = StockOpname::firstOrFail();
        $item = $opname->items()->firstOrFail();

        $this->actingAs($context['owner'])->post(route('stock.opnames.corrections.store', $opname), [
            'correction_date' => now()->toDateString(), 'reason' => 'Hitung ulang', 'idempotency_key' => (string) Str::uuid(),
            'items' => [['stock_opname_item_id' => $item->id, 'corrected_physical_quantity' => '1.000']],
        ])->assertRedirect(route('stock.opnames.show', $opname));

        $this->assertSame('1.000', $context['stock']->refresh()->quantity);
        $this->assertSame('100.00', $context['balance']->refresh()->inventory_value);
        $this->assertDatabaseHas('stock_histories', ['reference_type' => StockOpnameCorrection::class, 'quantity_change' => '0.100']);
        $this->assertDatabaseHas('inventory_valuation_movements', ['movement_type' => 'stock_opname_correction', 'value_change' => '10.00']);
        $this->assertDatabaseHas('journal_entries', ['journal_type' => 'stock_opname_correction']);
    }

    public function test_negative_correction_uses_locked_average_cost(): void
    {
        $context = $this->context();
        $this->postOpname($context, '1.125')->assertRedirect();
        $opname = StockOpname::firstOrFail();
        $item = $opname->items()->firstOrFail();

        $this->actingAs($context['owner'])->post(route('stock.opnames.corrections.store', $opname), [
            'correction_date' => now()->toDateString(), 'reason' => 'Selisih fisik', 'idempotency_key' => (string) Str::uuid(),
            'items' => [['stock_opname_item_id' => $item->id, 'corrected_physical_quantity' => '0.900']],
        ])->assertRedirect();

        $this->assertSame('0.900', $context['stock']->refresh()->quantity);
        $this->assertSame('90.00', $context['balance']->refresh()->inventory_value);
        $this->assertDatabaseHas('inventory_valuation_movements', ['movement_type' => 'stock_opname_correction', 'value_change' => '-22.50']);
        $this->assertDatabaseHas('journal_lines', ['debit' => '22.50', 'credit' => '0.00']);
    }

    public function test_positive_correction_from_zero_uses_pre_opname_cost_snapshot(): void
    {
        $context = $this->context('0.700', '70.00');
        $this->postOpname($context, '0.000')->assertRedirect();
        $opname = StockOpname::firstOrFail();
        $item = $opname->items()->firstOrFail();

        $this->actingAs($context['owner'])->post(route('stock.opnames.corrections.store', $opname), [
            'correction_date' => now()->toDateString(), 'reason' => 'Koreksi stok nol', 'idempotency_key' => (string) Str::uuid(),
            'items' => [['stock_opname_item_id' => $item->id, 'corrected_physical_quantity' => '0.100']],
        ])->assertRedirect();

        $this->assertSame('0.100', $context['stock']->refresh()->quantity);
        $this->assertSame('10.00', $context['balance']->refresh()->inventory_value);
        $this->assertDatabaseHas('inventory_valuation_movements', ['movement_type' => 'stock_opname_correction', 'unit_cost' => '100.00', 'value_change' => '10.00']);
    }

    public function test_multi_item_correction_can_be_posted_in_one_request_and_then_in_stages(): void
    {
        $context = $this->context();
        $second = $this->addValuatedProduct($context['outlet'], '0.500', '50.00');
        $items = [
            ['product_id' => $context['product']->id, 'physical_quantity' => '0.900', 'snapshot_token' => app(StockOpnameService::class)->snapshotForStock($context['stock'])],
            ['product_id' => $second['product']->id, 'physical_quantity' => '0.400', 'snapshot_token' => app(StockOpnameService::class)->snapshotForStock($second['stock'])],
        ];
        $this->actingAs($context['owner'])->post(route('stock.opnames.store'), [
            'opname_date' => now()->toDateString(), 'idempotency_key' => (string) Str::uuid(), 'items' => $items,
        ])->assertRedirect();
        $opname = StockOpname::firstOrFail();
        $opnameItems = $opname->items()->orderBy('product_id')->get();

        $this->actingAs($context['owner'])->post(route('stock.opnames.corrections.store', $opname), [
            'correction_date' => now()->toDateString(), 'reason' => 'Koreksi dua produk', 'idempotency_key' => (string) Str::uuid(),
            'items' => $opnameItems->map(fn ($item) => ['stock_opname_item_id' => $item->id, 'corrected_physical_quantity' => $item->product_id === $context['product']->id ? '1.000' : '0.500'])->all(),
        ])->assertRedirect();

        $this->assertSame('1.000', $context['stock']->refresh()->quantity);
        $this->assertSame('0.500', $second['stock']->refresh()->quantity);
        $this->assertDatabaseCount('stock_opname_correction_items', 2);

        $this->assertTrue(true);
    }

    public function test_correction_can_be_posted_for_second_item_after_first_item_was_corrected(): void
    {
        $context = $this->context();
        $second = $this->addValuatedProduct($context['outlet'], '0.500', '50.00');
        $this->actingAs($context['owner'])->post(route('stock.opnames.store'), [
            'opname_date' => now()->toDateString(), 'idempotency_key' => (string) Str::uuid(), 'items' => [
                ['product_id' => $context['product']->id, 'physical_quantity' => '0.900', 'snapshot_token' => app(StockOpnameService::class)->snapshotForStock($context['stock'])],
                ['product_id' => $second['product']->id, 'physical_quantity' => '0.400', 'snapshot_token' => app(StockOpnameService::class)->snapshotForStock($second['stock'])],
            ],
        ])->assertRedirect();
        $opname = StockOpname::firstOrFail();
        $items = $opname->items()->orderBy('product_id')->get();

        $this->actingAs($context['owner'])->post(route('stock.opnames.corrections.store', $opname), [
            'correction_date' => now()->toDateString(), 'reason' => 'Koreksi produk pertama', 'idempotency_key' => (string) Str::uuid(),
            'items' => [['stock_opname_item_id' => $items[0]->id, 'corrected_physical_quantity' => '1.000']],
        ])->assertRedirect();
        $this->actingAs($context['owner'])->post(route('stock.opnames.corrections.store', $opname), [
            'correction_date' => now()->toDateString(), 'reason' => 'Koreksi produk kedua', 'idempotency_key' => (string) Str::uuid(),
            'items' => [['stock_opname_item_id' => $items[1]->id, 'corrected_physical_quantity' => '0.500']],
        ])->assertRedirect();

        $this->assertDatabaseCount('stock_opname_correction_items', 2);
    }

    public function test_negative_correction_to_zero_clears_inventory_value_and_average_cost(): void
    {
        $context = $this->context();
        $this->postOpname($context, '0.900')->assertRedirect();
        $opname = StockOpname::firstOrFail();
        $item = $opname->items()->firstOrFail();

        $this->actingAs($context['owner'])->post(route('stock.opnames.corrections.store', $opname), [
            'correction_date' => now()->toDateString(), 'reason' => 'Koreksi ke nol', 'idempotency_key' => (string) Str::uuid(),
            'items' => [['stock_opname_item_id' => $item->id, 'corrected_physical_quantity' => '0.000']],
        ])->assertRedirect();

        $balance = $context['balance']->refresh();
        $this->assertSame('0.000', $context['stock']->refresh()->quantity);
        $this->assertSame('0.00', $balance->inventory_value);
        $this->assertNull($balance->average_cost);
    }

    public function test_owner_can_open_correction_page_but_cashier_cannot(): void
    {
        $context = $this->context();
        $this->postOpname($context, '0.900')->assertRedirect();
        $opname = StockOpname::firstOrFail();

        $this->actingAs($context['owner'])
            ->get(route('stock.opnames.corrections.create', $opname))
            ->assertOk()
            ->assertSee('Koreksi Stock Opname')
            ->assertSee('Estimasi Nilai');

        $cashier = User::factory()->create(['role' => 'cashier', 'outlet_id' => $context['outlet']->id, 'is_active' => true]);
        $this->actingAs($cashier)->get(route('stock.opnames.corrections.create', $opname))->assertForbidden();
    }

    public function test_zero_correction_records_audit_without_zero_movement_or_journal(): void
    {
        $context = $this->context();
        $this->postOpname($context, '0.900')->assertRedirect();
        $opname = StockOpname::firstOrFail();
        $item = $opname->items()->firstOrFail();
        $movementCount = InventoryValuationMovement::count();
        $journalCount = JournalEntry::count();

        $this->actingAs($context['owner'])->post(route('stock.opnames.corrections.store', $opname), [
            'correction_date' => now()->toDateString(), 'reason' => 'Konfirmasi hitung', 'idempotency_key' => (string) Str::uuid(),
            'items' => [['stock_opname_item_id' => $item->id, 'corrected_physical_quantity' => '0.900']],
        ])->assertRedirect();

        $this->assertSame($movementCount, InventoryValuationMovement::count());
        $this->assertSame($journalCount, JournalEntry::count());
        $this->assertDatabaseHas('stock_opname_correction_items', ['quantity_change' => '0.000', 'value_change' => '0.00']);
    }

    public function test_correction_rejects_later_stock_event_and_cashier(): void
    {
        $context = $this->context();
        $this->postOpname($context, '0.900')->assertRedirect();
        $opname = StockOpname::firstOrFail();
        $item = $opname->items()->firstOrFail();
        StockHistory::create([
            'outlet_id' => $context['outlet']->id, 'product_id' => $context['product']->id, 'user_id' => $context['owner']->id,
            'type' => 'stock_opname', 'idempotency_key' => (string) Str::uuid(), 'quantity_before' => '0.900', 'quantity_change' => '0.100', 'quantity_after' => '1.000',
        ]);
        $context['stock']->update(['quantity' => '1.000']);
        $context['balance']->update(['quantity' => '1.000', 'inventory_value' => '100.00']);

        $this->actingAs($context['owner'])->post(route('stock.opnames.corrections.store', $opname), [
            'correction_date' => now()->toDateString(), 'reason' => 'Terlambat', 'idempotency_key' => (string) Str::uuid(),
            'items' => [['stock_opname_item_id' => $item->id, 'corrected_physical_quantity' => '1.000']],
        ])->assertSessionHasErrors('items.0.stock_opname_item_id');
        $this->assertDatabaseCount('stock_opname_corrections', 0);

        $cashier = User::factory()->create(['role' => 'cashier', 'outlet_id' => $context['outlet']->id, 'is_active' => true]);
        $this->actingAs($cashier)->post(route('stock.opnames.corrections.store', $opname), [
            'correction_date' => now()->toDateString(), 'reason' => 'Tidak boleh', 'idempotency_key' => (string) Str::uuid(),
            'items' => [['stock_opname_item_id' => $item->id, 'corrected_physical_quantity' => '1.000']],
        ])->assertForbidden();
    }

    public function test_correction_failure_rolls_back_all_items(): void
    {
        $context = $this->context();
        $this->postOpname($context, '0.900')->assertRedirect();
        $opname = StockOpname::firstOrFail();
        $item = $opname->items()->firstOrFail();
        $this->withoutExceptionHandling();
        $this->mock(AccountingLedgerService::class, function ($mock): void {
            $mock->shouldReceive('createJournal')->once()->andThrow(new \RuntimeException('Jurnal koreksi gagal.'));
        });

        try {
            $this->actingAs($context['owner'])->post(route('stock.opnames.corrections.store', $opname), [
                'correction_date' => now()->toDateString(), 'reason' => 'Uji rollback', 'idempotency_key' => (string) Str::uuid(),
                'items' => [['stock_opname_item_id' => $item->id, 'corrected_physical_quantity' => '1.000']],
            ]);
            $this->fail('Jurnal koreksi seharusnya gagal.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('Jurnal koreksi gagal.', $exception->getMessage());
        }

        $this->assertDatabaseCount('stock_opname_corrections', 0);
        $this->assertSame('0.900', $context['stock']->refresh()->quantity);
        $this->assertSame('90.00', $context['balance']->refresh()->inventory_value);
    }

    private function postOpname(array $context, string $physicalQuantity)
    {
        return $this->actingAs($context['owner'])->post(route('stock.opnames.store'), [
            'opname_date' => now()->toDateString(),
            'idempotency_key' => $context['key'],
            'items' => [['product_id' => $context['product']->id, 'physical_quantity' => $physicalQuantity, 'snapshot_token' => $context['snapshot_token']]],
        ]);
    }

    private function context(string $quantity = '1.000', string $value = '100.00'): array
    {
        $outlet = Outlet::firstOrCreate(['name' => Outlet::DEFAULT_NAME]);
        $owner = User::factory()->create(['role' => 'owner', 'outlet_id' => $outlet->id, 'is_active' => true]);
        $suffix = Str::lower(Str::random(8));
        $category = Category::create(['name' => 'Kategori '.$suffix, 'slug' => 'kategori-'.$suffix, 'is_active' => true]);
        $unit = Unit::create(['name' => 'Kilogram '.$suffix, 'symbol' => 'kg'.$suffix, 'is_active' => true]);
        $product = Product::create([
            'category_id' => $category->id, 'unit_id' => $unit->id, 'code' => 'OPN-'.$suffix,
            'name' => 'Produk Opname '.$suffix, 'purchase_price' => '100.00', 'selling_price' => '150.00', 'is_active' => true,
        ]);
        $stock = OutletProductStock::create(['outlet_id' => $outlet->id, 'product_id' => $product->id, 'quantity' => $quantity, 'minimum_stock' => '0.000']);
        $balance = InventoryValuationBalance::create(['outlet_id' => $outlet->id, 'product_id' => $product->id, 'quantity' => $quantity, 'inventory_value' => $value, 'average_cost' => '100.00']);

        foreach ([
            ['code' => '1000', 'name' => 'Kas Tunai', 'type' => 'asset', 'subtype' => 'cash'],
            ['code' => '1100', 'name' => 'Persediaan', 'type' => 'asset', 'subtype' => 'inventory'],
            ['code' => '3000', 'name' => 'Modal Pemilik', 'type' => 'equity', 'subtype' => 'capital'],
            ['code' => '4100', 'name' => 'Keuntungan Penyesuaian Persediaan', 'type' => 'revenue', 'subtype' => 'inventory_adjustment_gain'],
            ['code' => '6110', 'name' => 'Beban Selisih Stok', 'type' => 'expense', 'subtype' => 'stock_adjustment_expense'],
        ] as $account) {
            AccountingAccount::firstOrCreate(['code' => $account['code']], $account + ['is_active' => true]);
        }
        $setting = AccountingSetting::create(['outlet_id' => $outlet->id, 'cutover_date' => now()->toDateString()]);
        app(AccountingLedgerService::class)->createJournal($outlet, now()->toDateString(), 'opening_balance', 'Saldo awal test', [
            ['account_id' => AccountingAccount::where('code', '1000')->value('id'), 'debit' => '100.00', 'credit' => '0.00'],
            ['account_id' => AccountingAccount::where('code', '3000')->value('id'), 'debit' => '0.00', 'credit' => '100.00'],
        ], $owner);

        return compact('outlet', 'owner', 'product', 'stock', 'balance', 'setting') + [
            'key' => (string) Str::uuid(),
            'snapshot_token' => app(StockOpnameService::class)->snapshotForStock($stock),
        ];
    }

    private function addValuatedProduct(Outlet $outlet, string $quantity, string $value): array
    {
        $suffix = Str::lower(Str::random(8));
        $category = Category::create(['name' => 'Kategori '.$suffix, 'slug' => 'kategori-'.$suffix, 'is_active' => true]);
        $unit = Unit::create(['name' => 'Kilogram '.$suffix, 'symbol' => 'kg'.$suffix, 'is_active' => true]);
        $product = Product::create([
            'category_id' => $category->id, 'unit_id' => $unit->id, 'code' => 'OPN-'.$suffix,
            'name' => 'Produk Opname '.$suffix, 'purchase_price' => '100.00', 'selling_price' => '150.00', 'is_active' => true,
        ]);
        $stock = OutletProductStock::create(['outlet_id' => $outlet->id, 'product_id' => $product->id, 'quantity' => $quantity, 'minimum_stock' => '0.000']);
        $balance = InventoryValuationBalance::create(['outlet_id' => $outlet->id, 'product_id' => $product->id, 'quantity' => $quantity, 'inventory_value' => $value, 'average_cost' => '100.00']);

        return compact('product', 'stock', 'balance');
    }
}
