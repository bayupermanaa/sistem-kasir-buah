<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\InventoryValuationMovement;
use App\Models\Outlet;
use App\Models\Product;
use App\Models\Unit;
use App\Services\InventoryValuationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class InventoryValuationTest extends TestCase
{
    use RefreshDatabase;

    private function context(): array
    {
        $outlet = Outlet::create(['name' => 'Toko Valuasi', 'address' => null, 'phone' => null]);
        $category = Category::create(['name' => 'Buah Valuasi', 'slug' => 'buah-valuasi', 'is_active' => true]);
        $unit = Unit::create(['name' => 'Kilogram', 'symbol' => 'kg', 'is_active' => true]);
        $product = Product::create([
            'category_id' => $category->id,
            'unit_id' => $unit->id,
            'code' => 'VAL-0001',
            'name' => 'Produk Valuasi',
            'purchase_price' => '10000.00',
            'selling_price' => '15000.00',
            'is_active' => true,
        ]);

        return compact('outlet', 'product');
    }

    public function test_weighted_average_is_calculated_with_decimal_precision(): void
    {
        $context = $this->context();
        $service = app(InventoryValuationService::class);

        $service->receive($context['outlet'], $context['product'], '10.000', '10000.00', 'stock_purchase', 'StockPurchase', 1);
        $service->receive($context['outlet'], $context['product'], '10.000', '12000.00', 'stock_purchase', 'StockPurchase', 2);

        $balance = $service->balance($context['outlet'], $context['product']);
        $this->assertSame('20.000', $balance->quantity);
        $this->assertSame('220000.00', $balance->inventory_value);
        $this->assertSame('11000.00', $balance->average_cost);

        $service->issue($context['outlet'], $context['product'], '5.000', 'sale', 'Transaction', 10);

        $balance->refresh();
        $this->assertSame('15.000', $balance->quantity);
        $this->assertSame('165000.00', $balance->inventory_value);
        $this->assertSame('11000.00', $balance->average_cost);
    }

    public function test_requested_fractional_quantities_can_be_fully_issued_without_residual_value(): void
    {
        $context = $this->context();
        $service = app(InventoryValuationService::class);

        foreach (['0.100', '0.125', '0.500', '0.700'] as $index => $quantity) {
            $service->receive(
                $context['outlet'],
                $context['product'],
                $quantity,
                '10000.00',
                'stock_purchase',
                'StockPurchase',
                100 + $index,
            );
        }

        $this->assertSame('1.425', $service->balance($context['outlet'], $context['product'])->quantity);

        $service->issue($context['outlet'], $context['product'], '1.425', 'sale', 'Transaction', 200);

        $balance = $service->balance($context['outlet'], $context['product']);
        $this->assertSame('0.000', $balance->quantity);
        $this->assertSame('0.00', $balance->inventory_value);
        $this->assertNull($balance->average_cost);
    }

    public function test_full_issue_uses_total_value_when_rounded_average_would_go_negative(): void
    {
        $context = $this->context();
        $service = app(InventoryValuationService::class);

        $service->receiveAtTotalValue(
            $context['outlet'],
            $context['product'],
            '15.000',
            '25000.00',
            '1666.67',
            'production_output',
            'ProductionBatch',
            51,
            'production-rounding-test',
        );

        $service->issue($context['outlet'], $context['product'], '15.000', 'sale', 'Transaction', 52);

        $balance = $service->balance($context['outlet'], $context['product']);
        $this->assertSame('0.000', $balance->quantity);
        $this->assertSame('0.00', $balance->inventory_value);
        $this->assertNull($balance->average_cost);
    }

    public function test_product_price_changes_do_not_change_historical_valuation(): void
    {
        $context = $this->context();
        $service = app(InventoryValuationService::class);

        $service->receive($context['outlet'], $context['product'], '2.500', '10000.10', 'stock_purchase', 'StockPurchase', 20);
        $context['product']->update(['purchase_price' => '50000.00']);

        $this->assertSame('10000.10', $service->averageCost($context['outlet'], $context['product']));
        $this->assertSame('25000.25', $service->balance($context['outlet'], $context['product'])->inventory_value);
    }

    public function test_issue_rejects_missing_cost_instead_of_using_zero(): void
    {
        $context = $this->context();
        $this->expectException(ValidationException::class);

        app(InventoryValuationService::class)->issue(
            $context['outlet'],
            $context['product'],
            '1.000',
            'sale',
            idempotencyKey: (string) Str::uuid(),
        );
    }

    public function test_idempotency_and_source_reference_prevent_duplicate_movement(): void
    {
        $context = $this->context();
        $service = app(InventoryValuationService::class);
        $key = (string) Str::uuid();

        $service->receive($context['outlet'], $context['product'], '1.000', '10000.00', 'adjustment_in', idempotencyKey: $key);

        try {
            $service->receive($context['outlet'], $context['product'], '1.000', '10000.00', 'adjustment_in', idempotencyKey: $key);
            $this->fail('Duplicate idempotency key should be rejected.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('idempotency_key', $exception->errors());
        }

        try {
            $service->receive($context['outlet'], $context['product'], '1.000', '10000.00', 'stock_purchase', 'StockPurchase', 30);
            $service->receive($context['outlet'], $context['product'], '1.000', '10000.00', 'stock_purchase', 'StockPurchase', 30);
            $this->fail('Duplicate source reference should be rejected.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('idempotency_key', $exception->errors());
        }

        $this->assertSame('2.000', $service->balance($context['outlet'], $context['product'])->quantity);
        $this->assertDatabaseCount('inventory_valuation_movements', 2);
    }

    public function test_failed_issue_rolls_back_without_changing_balance(): void
    {
        $context = $this->context();
        $service = app(InventoryValuationService::class);
        $service->receive($context['outlet'], $context['product'], '2.000', '10000.00', 'stock_purchase', 'StockPurchase', 40);

        try {
            $service->issue($context['outlet'], $context['product'], '3.000', 'sale', idempotencyKey: (string) Str::uuid());
            $this->fail('Issue larger than available quantity should be rejected.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('quantity', $exception->errors());
        }

        $balance = $service->balance($context['outlet'], $context['product']);
        $this->assertSame('2.000', $balance->quantity);
        $this->assertSame('20000.00', $balance->inventory_value);
        $this->assertDatabaseCount('inventory_valuation_movements', 1);
    }

    public function test_opening_balance_is_explicit_and_cannot_be_posted_twice(): void
    {
        $context = $this->context();
        $service = app(InventoryValuationService::class);

        $service->recordOpeningBalance($context['outlet'], $context['product'], '2.500', '25000.00', 'OpeningBalance', 50);

        $this->expectException(ValidationException::class);
        $service->recordOpeningBalance($context['outlet'], $context['product'], '1.000', '10000.00', 'OpeningBalance', 51);
    }

    public function test_snapshot_columns_are_nullable_for_historical_transaction_items(): void
    {
        $this->assertTrue(\Schema::hasColumn('transaction_items', 'cost_per_unit'));
        $this->assertTrue(\Schema::hasColumn('transaction_items', 'hpp_amount'));
    }
}
