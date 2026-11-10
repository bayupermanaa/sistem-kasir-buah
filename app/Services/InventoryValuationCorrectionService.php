<?php

namespace App\Services;

use App\Models\InventoryValuationBalance;
use App\Models\InventoryValuationCorrection;
use App\Models\InventoryValuationMovement;
use App\Models\ProductionBatch;
use App\Models\User;
use App\Support\DecimalMath;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class InventoryValuationCorrectionService
{
    public function __construct(private readonly SingleOutletService $singleOutletService)
    {
    }

    public function correctProductionRounding(User $user, ProductionBatch $batch, string $reason, string $idempotencyKey): InventoryValuationCorrection
    {
        abort_unless($user->role === 'owner', 403);
        if (trim($reason) === '') {
            throw ValidationException::withMessages(['reason' => 'Alasan koreksi wajib diisi.']);
        }
        if ($idempotencyKey === '') {
            throw ValidationException::withMessages(['idempotency_key' => 'Idempotency key koreksi wajib diisi.']);
        }

        try {
            return DB::transaction(function () use ($user, $batch, $reason, $idempotencyKey): InventoryValuationCorrection {
                $outlet = $this->singleOutletService->getDefaultOutlet();
                $lockedBatch = ProductionBatch::query()->with('recipe')->whereKey($batch->id)->lockForUpdate()->firstOrFail();
                if ((int) $lockedBatch->outlet_id !== (int) $outlet->id) {
                    throw ValidationException::withMessages(['batch' => 'Batch produksi bukan milik outlet aktif.']);
                }
                if ($lockedBatch->status !== 'posted') {
                    throw ValidationException::withMessages(['batch' => 'Hanya batch produksi posted yang dapat dikoreksi.']);
                }

                if (InventoryValuationCorrection::query()->where('production_batch_id', $lockedBatch->id)->lockForUpdate()->exists()) {
                    throw ValidationException::withMessages(['batch' => 'Koreksi untuk batch ini sudah pernah dibuat.']);
                }

                $movement = InventoryValuationMovement::query()
                    ->where('outlet_id', $outlet->id)
                    ->where('source_type', ProductionBatch::class)
                    ->where('source_id', $lockedBatch->id)
                    ->where('movement_type', 'production_output')
                    ->lockForUpdate()
                    ->first();
                if (! $movement || (int) $movement->product_id !== (int) $lockedBatch->recipe->finished_product_id) {
                    throw ValidationException::withMessages(['batch' => 'Movement output historis batch tidak ditemukan.']);
                }

                $originalValue = $this->money($movement->value_change);
                $expectedValue = $this->money($lockedBatch->total_cost);
                $output = $this->quantity($lockedBatch->output_quantity);
                $snapshotUnitCost = $this->money($lockedBatch->output_unit_cost);
                $roundedRecomputedValue = DecimalMath::multiply($output, $snapshotUnitCost, 1000);
                $roundingDifference = $originalValue - $expectedValue;

                // Scope is deliberately narrow: only the known historical +Rp0.05 pattern is eligible.
                if ($roundingDifference !== 5 || $roundedRecomputedValue !== $originalValue) {
                    throw ValidationException::withMessages(['batch' => 'Batch tidak memenuhi pola selisih pembulatan historis yang diizinkan.']);
                }

                $balance = InventoryValuationBalance::query()
                    ->where('outlet_id', $outlet->id)
                    ->where('product_id', $movement->product_id)
                    ->lockForUpdate()
                    ->firstOrFail();
                $quantity = $this->quantity($balance->quantity);
                $valueBefore = $this->money($balance->inventory_value);
                $valueAfter = $valueBefore - $roundingDifference;
                if ($valueAfter < 0) {
                    throw ValidationException::withMessages(['valuation' => 'Nilai valuasi setelah koreksi tidak valid.']);
                }

                $correction = InventoryValuationCorrection::create([
                    'outlet_id' => $outlet->id,
                    'production_batch_id' => $lockedBatch->id,
                    'product_id' => $movement->product_id,
                    'created_by' => $user->id,
                    'original_value' => $this->formatMoney($originalValue),
                    'expected_value' => $this->formatMoney($expectedValue),
                    'correction_value' => $this->formatMoney(-$roundingDifference),
                    'reason' => trim($reason),
                    'idempotency_key' => $idempotencyKey,
                ]);

                $correctionMovement = InventoryValuationMovement::create([
                    'outlet_id' => $outlet->id,
                    'product_id' => $movement->product_id,
                    'source_type' => InventoryValuationCorrection::class,
                    'source_id' => $correction->id,
                    'movement_type' => 'historical_rounding_correction',
                    'quantity_change' => '0.000',
                    'value_change' => $this->formatMoney(-$roundingDifference),
                    'quantity_before' => DecimalMath::format($quantity, 3),
                    'quantity_after' => DecimalMath::format($quantity, 3),
                    'value_before' => $this->formatMoney($valueBefore),
                    'value_after' => $this->formatMoney($valueAfter),
                    'unit_cost' => null,
                    'idempotency_key' => $idempotencyKey.':movement',
                    'notes' => 'Koreksi selisih pembulatan produksi historis; tidak mengubah stok fisik atau jurnal.',
                ]);

                $averageCost = $quantity === 0 ? null : DecimalMath::multiply($valueAfter, 1000, $quantity);
                $balance->update([
                    'inventory_value' => $this->formatMoney($valueAfter),
                    'average_cost' => $averageCost === null ? null : $this->formatMoney($averageCost),
                ]);
                $correction->update(['inventory_valuation_movement_id' => $correctionMovement->id]);

                return $correction->fresh(['movement', 'batch', 'creator']);
            });
        } catch (QueryException $exception) {
            if ($exception->getCode() === '23000') {
                throw ValidationException::withMessages(['batch' => 'Koreksi historis untuk batch atau idempotency key tersebut sudah diproses.']);
            }
            throw $exception;
        }
    }

    private function quantity(mixed $value): int
    {
        return DecimalMath::parse($value, 3);
    }

    private function money(mixed $value): int
    {
        return DecimalMath::parse($value, 2);
    }

    private function formatMoney(int $value): string
    {
        return DecimalMath::format($value, 2);
    }
}
