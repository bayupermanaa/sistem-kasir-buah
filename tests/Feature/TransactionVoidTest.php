<?php

namespace Tests\Feature;

use App\Models\AccountingAccount;
use App\Models\Category;
use App\Models\JournalEntry;
use App\Models\Outlet;
use App\Models\OutletProductStock;
use App\Models\Product;
use App\Models\StockHistory;
use App\Models\Transaction;
use App\Models\TransactionRefund;
use App\Models\TransactionVoid;
use App\Models\Unit;
use App\Models\User;
use App\Services\OpeningBalanceService;
use App\Services\InventoryValuationService;
use App\Services\TransactionRefundService;
use App\Services\TransactionService;
use App\Services\TransactionVoidService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class TransactionVoidTest extends TestCase
{
    use RefreshDatabase;

    private function owner(): User
    {
        $outlet = Outlet::firstOrCreate(['name' => Outlet::DEFAULT_NAME]);

        return User::factory()->create([
            'name' => 'Owner Void',
            'username' => 'owner-void-'.Str::random(8),
            'email' => Str::random(8).'@example.test',
            'role' => 'owner',
            'outlet_id' => $outlet->id,
            'is_active' => true,
            'password' => Hash::make('password'),
        ]);
    }

    private function cashier(Outlet $outlet): User
    {
        return User::factory()->create([
            'name' => 'Cashier Void',
            'username' => 'cashier-void-'.Str::random(8),
            'email' => Str::random(8).'@example.test',
            'role' => 'cashier',
            'outlet_id' => $outlet->id,
            'is_active' => true,
            'password' => Hash::make('password'),
        ]);
    }

    private function product(): Product
    {
        $suffix = Str::random(8);
        $category = Category::create(['name' => 'Buah Void '.$suffix, 'slug' => 'buah-void-'.$suffix, 'is_active' => true]);
        $unit = Unit::create(['name' => 'Kilogram Void '.$suffix, 'symbol' => 'kg', 'is_active' => true]);

        return Product::create([
            'category_id' => $category->id,
            'unit_id' => $unit->id,
            'code' => 'VOID-'.$suffix,
            'name' => 'Produk Void '.$suffix,
            'purchase_price' => 10000,
            'selling_price' => 20000,
            'is_active' => true,
        ]);
    }

    private function accounts(bool $refund = true): void
    {
        $accounts = [
            ['code' => '1000', 'name' => 'Kas Tunai', 'type' => 'asset', 'subtype' => 'cash'],
            ['code' => '1010', 'name' => 'Bank/QRIS', 'type' => 'asset', 'subtype' => 'bank'],
            ['code' => '1100', 'name' => 'Persediaan', 'type' => 'asset', 'subtype' => 'inventory'],
            ['code' => '3000', 'name' => 'Modal Pemilik', 'type' => 'equity', 'subtype' => 'capital'],
            ['code' => '4000', 'name' => 'Penjualan', 'type' => 'revenue', 'subtype' => 'sales'],
            ['code' => '5000', 'name' => 'HPP', 'type' => 'expense', 'subtype' => 'cost_of_goods_sold'],
        ];
        if ($refund) {
            $accounts[] = ['code' => '2010', 'name' => 'Kewajiban Refund', 'type' => 'liability', 'subtype' => 'refund_payable'];
        }
        foreach ($accounts as $account) {
            AccountingAccount::updateOrCreate(['code' => $account['code']], $account + ['is_active' => true]);
        }
    }

    private function sale(User $owner): Transaction
    {
        $product = $this->product();
        OutletProductStock::create(['outlet_id' => $owner->outlet_id, 'product_id' => $product->id, 'quantity' => 5, 'minimum_stock' => 0]);
        app(InventoryValuationService::class)->receive($owner->outlet_id, $product->id, '5.000', '10000.00', 'test_opening', self::class, ($product->id * 1000) + $owner->outlet_id);

        return app(TransactionService::class)->store($owner, [
            'payment_method' => 'cash',
            'cash_received' => 25000,
            'items' => [['product_id' => $product->id, 'weight_grams' => 1000]],
        ]);
    }

    private function activate(User $owner): void
    {
        $this->accounts();
        app(OpeningBalanceService::class)->post($owner, $owner->outlet, '2026-01-01', [
            'cash_balance' => '100000.00',
            'bank_balance' => '0.00',
            'inventory_balance' => '0.00',
            'fixed_asset_balance' => '0.00',
            'liabilities_balance' => '0.00',
            'capital_balance' => '100000.00',
        ]);
    }

    public function test_owner_voids_sale_once_and_reverses_stock_and_balanced_ledger(): void
    {
        $owner = $this->owner();
        $this->activate($owner);
        $transaction = $this->sale($owner);

        app(TransactionVoidService::class)->void($owner, $transaction, 'Pelanggan membatalkan pesanan', (string) Str::uuid());

        $this->assertDatabaseHas('transactions', ['id' => $transaction->id, 'status' => 'cancelled']);
        $this->assertDatabaseHas('transaction_voids', ['transaction_id' => $transaction->id, 'user_id' => $owner->id]);
        $this->assertDatabaseHas('transaction_refunds', ['transaction_id' => $transaction->id, 'status' => 'pending']);
        $this->assertDatabaseHas('stock_histories', ['reference_type' => Transaction::class, 'reference_id' => $transaction->id, 'type' => 'sale_void', 'quantity_change' => '1.000']);
        $this->assertSame('5.000', OutletProductStock::where('product_id', $transaction->items->first()->product_id)->value('quantity'));

        $reversal = JournalEntry::where('reference_type', TransactionVoid::class)->where('reference_id', TransactionVoid::firstOrFail()->id)->firstOrFail();
        $this->assertSame('sale_reversal', $reversal->journal_type);
        $this->assertSame((string) $reversal->lines()->sum('debit'), (string) $reversal->lines()->sum('credit'));
        $this->assertSame(1, $transaction->fresh()->items()->count());
    }

    public function test_cashier_cannot_void_and_duplicate_void_is_rejected(): void
    {
        $owner = $this->owner();
        $cashier = $this->cashier($owner->outlet);
        $transaction = $this->sale($owner);

        $response = $this->actingAs($cashier)->post('/riwayat-transaksi/'.$transaction->id.'/void', [
            'reason' => 'Tidak berwenang',
            'idempotency_key' => (string) Str::uuid(),
        ]);
        $response->assertForbidden();

        app(TransactionVoidService::class)->void($owner, $transaction, 'Alasan valid', (string) Str::uuid());
        $this->expectException(ValidationException::class);
        app(TransactionVoidService::class)->void($owner, $transaction->refresh(), 'Alasan kedua', (string) Str::uuid());
    }

    public function test_void_rolls_back_when_refund_account_is_missing(): void
    {
        $owner = $this->owner();
        $this->accounts(false);
        AccountingAccount::query()->where('subtype', 'refund_payable')->delete();
        app(OpeningBalanceService::class)->post($owner, $owner->outlet, '2026-01-01', [
            'cash_balance' => '100000.00', 'bank_balance' => '0.00', 'inventory_balance' => '0.00',
            'fixed_asset_balance' => '0.00', 'liabilities_balance' => '0.00', 'capital_balance' => '100000.00',
        ]);
        $transaction = $this->sale($owner);

        $this->expectException(ValidationException::class);
        app(TransactionVoidService::class)->void($owner, $transaction, 'Akun refund belum siap', (string) Str::uuid());

        $this->assertDatabaseHas('transactions', ['id' => $transaction->id, 'status' => 'completed']);
        $this->assertDatabaseCount('transaction_voids', 0);
        $this->assertDatabaseCount('transaction_refunds', 0);
        $this->assertSame('4.000', OutletProductStock::where('product_id', $transaction->items->first()->product_id)->value('quantity'));
    }

    public function test_cash_refund_completion_posts_settlement_and_qris_requires_reference(): void
    {
        $owner = $this->owner();
        $this->activate($owner);
        $transaction = $this->sale($owner);
        app(TransactionVoidService::class)->void($owner, $transaction, 'Refund diuji', (string) Str::uuid());

        $this->actingAs($owner)->post('/riwayat-transaksi/'.$transaction->id.'/refund', [
            'method' => 'cash',
        ])->assertRedirect();

        $this->assertDatabaseHas('transaction_refunds', ['transaction_id' => $transaction->id, 'status' => 'completed']);
        $this->assertDatabaseHas('journal_entries', ['journal_type' => 'refund_settlement', 'reference_type' => TransactionRefund::class]);
    }

    public function test_qris_refund_requires_provider_reference_before_completion(): void
    {
        $owner = $this->owner();
        $this->activate($owner);
        $product = $this->product();
        OutletProductStock::create(['outlet_id' => $owner->outlet_id, 'product_id' => $product->id, 'quantity' => 2, 'minimum_stock' => 0]);
        app(InventoryValuationService::class)->receive($owner->outlet_id, $product->id, '2.000', '10000.00', 'test_opening', self::class, ($product->id * 1000) + $owner->outlet_id);
        $transaction = app(TransactionService::class)->store($owner, [
            'payment_method' => 'qris',
            'items' => [['product_id' => $product->id, 'weight_grams' => 500]],
        ]);
        app(TransactionVoidService::class)->void($owner, $transaction, 'QRIS dibatalkan', (string) Str::uuid());

        $this->actingAs($owner)->post('/riwayat-transaksi/'.$transaction->id.'/refund', [
            'method' => 'qris',
        ])->assertSessionHasErrors('external_reference');

        $this->assertDatabaseHas('transaction_refunds', ['transaction_id' => $transaction->id, 'status' => 'pending']);
    }

    public function test_void_in_closed_period_is_rejected(): void
    {
        $owner = $this->owner();
        $this->activate($owner);
        $transaction = $this->sale($owner);
        $owner->outlet->accountingSetting()->update(['closed_through_date' => now()->toDateString()]);

        $this->expectException(ValidationException::class);
        app(TransactionVoidService::class)->void($owner, $transaction, 'Periode tertutup', (string) Str::uuid());
        $this->assertDatabaseCount('transaction_voids', 0);
    }

    public function test_detail_view_scopes_void_action_and_refund_status_by_role_and_state(): void
    {
        $owner = $this->owner();
        $cashier = $this->cashier($owner->outlet);
        $transaction = $this->sale($owner);

        $this->actingAs($owner)
            ->get(route('kasir.show', $transaction))
            ->assertOk()
            ->assertSee('Batalkan Transaksi')
            ->assertSee('Alasan pembatalan');

        $this->actingAs($cashier)
            ->get(route('kasir.show', $transaction))
            ->assertOk()
            ->assertDontSee('Batalkan Transaksi');

        app(TransactionVoidService::class)->void($owner, $transaction, 'Status refund diuji', (string) Str::uuid());

        $this->actingAs($owner)
            ->get(route('kasir.show', $transaction->refresh()))
            ->assertOk()
            ->assertSee('Refund menunggu konfirmasi')
            ->assertDontSee('Batalkan Transaksi');

        app(TransactionRefundService::class)->complete($owner, $transaction->refresh(), 'cash', null);

        $this->actingAs($owner)
            ->get(route('kasir.show', $transaction->refresh()))
            ->assertOk()
            ->assertSee('Refund selesai')
            ->assertSee($owner->name);
    }
}
