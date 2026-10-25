<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use App\Support\DecimalMath;
use App\Models\Product;

class StoreTransactionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'payment_method' => ['required', 'string', Rule::in(['cash', 'qris'])],
            'idempotency_key' => ['nullable', 'uuid', 'max:80'],
            'discount_type' => ['nullable', 'string', Rule::in(['none', 'amount', 'percent'])],
            'discount_value' => ['nullable', 'numeric', 'min:0'],
            'discount' => ['nullable', 'numeric', 'min:0'],
            'cash_received' => ['nullable', 'numeric', 'min:0'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.product_id' => ['required', 'integer', Rule::exists('products', 'id')],
            'items.*.quantity' => ['nullable', 'numeric', 'min:0.001'],
            'items.*.weight_grams' => ['nullable', 'integer', 'min:1'],
        ];
    }

    public function withValidator($validator): void
    {
        $validator->after(function ($validator): void {
            $discountValue = $this->input('discount_value', 0);
            $discountPercent = is_numeric($discountValue) ? DecimalMath::parse($discountValue, 2) : 0;
            if ($this->input('discount_type') === 'percent' && $discountPercent > 10000) {
                $validator->errors()->add('discount_value', 'Diskon persen maksimal 100.');
            }
        });

        $validator->after(function ($validator): void {
            foreach ((array) $this->input('items', []) as $index => $item) {
                $product = Product::query()->with('unit')->find($item['product_id'] ?? null);
                if (! $product || $product->unit?->type !== 'count') {
                    continue;
                }

                if (array_key_exists('weight_grams', $item) && filled($item['weight_grams'])) {
                    $validator->errors()->add("items.{$index}.weight_grams", 'Produk satuan tidak boleh menggunakan input gram.');
                    continue;
                }

                $quantity = $item['quantity'] ?? null;
                if ($quantity !== null && is_numeric($quantity) && fmod((float) $quantity, 1.0) !== 0.0) {
                    $validator->errors()->add("items.{$index}.quantity", 'Produk satuan harus menggunakan jumlah unit utuh.');
                }
            }
        });
    }
}
