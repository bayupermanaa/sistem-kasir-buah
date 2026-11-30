<?php

namespace App\Services;

use App\Models\InventoryValuationBalance;
use App\Models\InventoryValuationMovement;
use App\Models\Outlet;
use App\Models\Product;
use App\Support\DecimalMath;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class InventoryValuationService
{
    public function receive(
        Outlet|int $outlet,
        Product|int $product,
        mixed $quantity,
        mixed $unitCost,
        string $movementType,
        ?string $sourceType = null,
        ?int $sourceId = null,
        ?string $idempotencyKey = null,
        ?string $notes = null,
    ): InventoryValuationMovement {
        $quantityScaled = $this->positiveQuantity($quantity);
        $unitCostCents = $this->positiveMoney($unitCost);
        $valueCents = DecimalMath::multiply($quantityScaled, $unitCostCents, 1000);

        return $this->applyMovement(
            $outlet,
            $product,
            $movementType,
            $quantityScaled,
            $valueCents,
            $unitCostCents,
            $sourceType,
            $sourceId,
            $idempotencyKey,
            $notes,
        );
    }

    /**
     * Receive inventory when the caller already has the authoritative total value.
     * The unit cost remains a snapshot, but is never used to recompute value.
     */
    public function receiveAtTotalValue(
        Outlet|int $outlet,
        Product|int $product,
        mixed $quantity,
        mixed $totalValue,
        mixed $unitCost,
        string $movementType,
        ?string $sourceType = null,
        ?int $sourceId = null,
        ?string $idempotencyKey = null,
        ?string $notes = null,
    ): InventoryValuationMovement {
        $quantityScaled = $this->positiveQuantity($quantity);
        $valueCents = $this->positiveMoney($totalValue);
        $unitCostCents = $this->positiveMoney($unitCost);

        return $this->applyMovement(
            $outlet,
            $product,
            $movementType,
            $quantityScaled,
            $valueCents,
            $unitCostCents,
            $sourceType,
            $sourceId,
            $idempotencyKey,
            $notes,
        );
    }

    public function issue(
        Outlet|int $outlet,
        Product|int $product,
        mixed $quantity,
        string $movementType,
        ?string $sourceType = null,
        ?int $sourceId = null,
        ?string $idempotencyKey = null,
        ?string $notes = null,
    ): InventoryValuationMovement {
        $quantityScaled = $this->positiveQuantity($quantity);
        return $this->applyMovement(
            $outlet,
            $product,
            $movementType,
            -$quantityScaled,
            null,
            null,
            $sourceType,
            $sourceId,
            $idempotencyKey,
            $notes,
        );
    }

    public function reverse(
        InventoryValuationMovement $original,
        string $movementType,
        string $sourceType,
        int $sourceId,
        ?string $notes = null,
    ): InventoryValuationMovement {
        $quantity = abs($this->parseQuantity($original->quantity_change));
        $value = abs($this->parseMoney($original->value_change));
        $unitCost = $original->unit_cost === null ? null : $this->parseMoney($original->unit_cost);

        if ($quantity <= 0 || $value <= 0 || $unitCost === null || $unitCost <= 0) {
            throw ValidationException::withMessages([
                'valuation' => 'Snapshot biaya valuasi asal tidak lengkap untuk reversal.',
            ]);
        }

        return $this->applyMovement(
            $original->outlet_id,
            $original->product_id,
            $movementType,
            $quantity,
            $value,
            $unitCost,
            $sourceType,
            $sourceId,
            null,
            $notes,
        );
    }

    public function recordOpeningBalance(
        Outlet|int $outlet,
        Product|int $product,
        mixed $quantity,
        mixed $totalValue,
        string $sourceType,
        int $sourceId,
        ?string $notes = null,
    ): InventoryValuationMovement {
        $quantityScaled = $this->positiveQuantity($quantity);
        $valueCents = $this->positiveMoney($totalValue);

        return $this->applyMovement(
            $outlet,
            $product,
            'opening_balance',
            $quantityScaled,
            $valueCents,
            DecimalMath::multiply($valueCents, 1000, $quantityScaled),
            $sourceType,
            $sourceId,
            null,
            $notes,
            true,
        );
    }

    public function balance(Outlet|int $outlet, Product|int $product): ?InventoryValuationBalance
    {
        return InventoryValuationBalance::query()
            ->where('outlet_id', $this->outletId($outlet))
            ->where('product_id', $this->productId($product))
            ->first();
    }

    public function lockBalance(Outlet|int $outlet, Product|int $product): ?InventoryValuationBalance
    {
        return InventoryValuationBalance::query()
            ->where('outlet_id', $this->outletId($outlet))
            ->where('product_id', $this->productId($product))
            ->lockForUpdate()
            ->first();
    }

    public function averageCost(Outlet|int $outlet, Product|int $product): ?string
    {
        return $this->balance($outlet, $product)?->average_cost;
    }

    private function applyMovement(
        Outlet|int $outlet,
        Product|int $product,
        string $movementType,
        int $quantityChange,
        ?int $valueChange,
        ?int $unitCost,
        ?string $sourceType,
        ?int $sourceId,
        ?string $idempotencyKey,
        ?string $notes,
        bool $openingBalance = false,
    ): InventoryValuationMovement {
        $outletId = $this->outletId($outlet);
        $productId = $this->productId($product);
        $this->validateSource($sourceType, $sourceId, $idempotencyKey);

        try {
            return DB::transaction(function () use ($outletId, $productId, $movementType, $quantityChange, $valueChange, $unitCost, $sourceType, $sourceId, $idempotencyKey, $notes, $openingBalance): InventoryValuationMovement {
                $duplicate = $idempotencyKey
                    ? InventoryValuationMovement::query()
                        ->where('idempotency_key', $idempotencyKey)
                        ->lockForUpdate()
                        ->first()
                    : null;

                if (! $duplicate && $sourceType !== null && $sourceId !== null) {
                    $duplicate = InventoryValuationMovement::query()
                        ->where('outlet_id', $outletId)
                        ->where('product_id', $productId)
                        ->where('source_type', $sourceType)
                        ->where('source_id', $sourceId)
                        ->where('movement_type', $movementType)
                        ->lockForUpdate()
                        ->first();
                }

                if ($duplicate) {
                    throw ValidationException::withMessages([
                        'idempotency_key' => 'Pergerakan valuasi yang sama sudah diproses.',
                    ]);
                }

                if ($openingBalance && InventoryValuationMovement::query()
                    ->where('outlet_id', $outletId)
                    ->where('product_id', $productId)
                    ->where('movement_type', 'opening_balance')
                    ->lockForUpdate()
                    ->exists()) {
                    throw ValidationException::withMessages([
                        'opening_balance' => 'Saldo awal persediaan produk ini sudah dicatat.',
                    ]);
                }

                $balance = InventoryValuationBalance::query()
                    ->where('outlet_id', $outletId)
                    ->where('product_id', $productId)
                    ->lockForUpdate()
                    ->first();

                if (! $balance) {
                    $balance = InventoryValuationBalance::create([
                        'outlet_id' => $outletId,
                        'product_id' => $productId,
                        'quantity' => '0.000',
                        'inventory_value' => '0.00',
                        'average_cost' => null,
                    ]);
                    $balance = InventoryValuationBalance::query()->whereKey($balance->id)->lockForUpdate()->firstOrFail();
                }

                $quantityBefore = $this->parseQuantity($balance->quantity);
                $valueBefore = $this->parseMoney($balance->inventory_value);
                $tentativeQuantityAfter = $quantityBefore + $quantityChange;

                if ($tentativeQuantityAfter < 0) {
                    throw ValidationException::withMessages([
                        'quantity' => 'Saldo valuasi persediaan tidak boleh negatif.',
                    ]);
                }

                if ($valueChange === null) {
                    $averageCost = $balance->average_cost === null
                        ? null
                        : $this->parseMoney($balance->average_cost);

                    if ($averageCost === null || $averageCost <= 0) {
                        throw ValidationException::withMessages([
                            'valuation' => 'Biaya persediaan belum tersedia; HPP tidak boleh dianggap Rp0.',
                        ]);
                    }

                    // When the issue consumes the complete balance, use the
                    // locked total value. Recomputing from the rounded
                    // average cost can create a one-cent residual/negative
                    // value (e.g. 3 × 8,818.19 > 26,454.56).
                    $valueChange = $tentativeQuantityAfter === 0
                        ? -$valueBefore
                        : -DecimalMath::multiply(abs($quantityChange), $averageCost, 1000);
                    $unitCost = $averageCost;
                }

                $quantityAfter = $tentativeQuantityAfter;
                $valueAfter = $valueBefore + $valueChange;

                if ($quantityAfter < 0) {
                    throw ValidationException::withMessages([
                        'quantity' => 'Saldo valuasi persediaan tidak boleh negatif.',
                    ]);
                }

                if ($valueAfter < 0) {
                    throw ValidationException::withMessages([
                        'valuation' => 'Nilai persediaan tidak boleh negatif.',
                    ]);
                }

                $averageCost = $quantityAfter === 0
                    ? null
                    : DecimalMath::multiply($valueAfter, 1000, $quantityAfter);

                $movement = InventoryValuationMovement::create([
                    'outlet_id' => $outletId,
                    'product_id' => $productId,
                    'source_type' => $sourceType,
                    'source_id' => $sourceId,
                    'movement_type' => $movementType,
                    'quantity_change' => DecimalMath::format($quantityChange, 3),
                    'value_change' => $this->formatMoney($valueChange),
                    'quantity_before' => DecimalMath::format($quantityBefore, 3),
                    'quantity_after' => DecimalMath::format($quantityAfter, 3),
                    'value_before' => $this->formatMoney($valueBefore),
                    'value_after' => $this->formatMoney($valueAfter),
                    'unit_cost' => $unitCost === null ? null : $this->formatMoney($unitCost),
                    'idempotency_key' => $idempotencyKey,
                    'notes' => $notes,
                ]);

                $balance->update([
                    'quantity' => DecimalMath::format($quantityAfter, 3),
                    'inventory_value' => $this->formatMoney($valueAfter),
                    'average_cost' => $averageCost === null ? null : $this->formatMoney($averageCost),
                ]);

                return $movement;
            });
        } catch (QueryException $exception) {
            if ($exception->getCode() === '23000') {
                throw ValidationException::withMessages([
                    'idempotency_key' => 'Pergerakan valuasi yang sama sudah diproses.',
                ]);
            }

            throw $exception;
        }
    }

    private function validateSource(?string $sourceType, ?int $sourceId, ?string $idempotencyKey): void
    {
        if (($sourceType === null) !== ($sourceId === null)) {
            throw ValidationException::withMessages([
                'source' => 'Referensi sumber harus memiliki tipe dan ID yang lengkap.',
            ]);
        }

        if ($sourceType === null && blank($idempotencyKey)) {
            throw ValidationException::withMessages([
                'idempotency_key' => 'Idempotency key wajib jika sumber tidak tersedia.',
            ]);
        }
    }

    private function positiveQuantity(mixed $value): int
    {
        $parsed = $this->parseQuantity($value);
        if ($parsed <= 0) {
            throw ValidationException::withMessages(['quantity' => 'Quantity harus lebih besar dari nol.']);
        }

        return $parsed;
    }

    private function parseQuantity(mixed $value): int
    {
        try {
            return DecimalMath::parse($value, 3);
        } catch (\InvalidArgumentException) {
            throw ValidationException::withMessages(['quantity' => 'Quantity harus berupa angka dengan maksimal 3 desimal.']);
        }
    }

    private function positiveMoney(mixed $value): int
    {
        $parsed = $this->parseMoney($value);
        if ($parsed <= 0) {
            throw ValidationException::withMessages(['unit_cost' => 'Nilai harus lebih besar dari nol.']);
        }

        return $parsed;
    }

    private function parseMoney(mixed $value): int
    {
        try {
            return DecimalMath::parse($value, 2);
        } catch (\InvalidArgumentException) {
            throw ValidationException::withMessages(['value' => 'Nilai harus berupa nominal dengan maksimal 2 desimal.']);
        }
    }

    private function formatMoney(int $value): string
    {
        return DecimalMath::format($value, 2);
    }

    private function outletId(Outlet|int $outlet): int
    {
        return $outlet instanceof Outlet ? (int) $outlet->id : (int) $outlet;
    }

    private function productId(Product|int $product): int
    {
        return $product instanceof Product ? (int) $product->id : (int) $product;
    }
}
