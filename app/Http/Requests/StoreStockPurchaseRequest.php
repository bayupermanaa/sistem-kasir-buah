<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreStockPurchaseRequest extends FormRequest
{
    public function authorize(): bool { return $this->user()?->role === 'owner'; }

    protected function prepareForValidation(): void
    {
        if (! $this->filled('idempotency_key')) {
            $this->merge(['idempotency_key' => (string) \Illuminate\Support\Str::uuid()]);
        }
    }

    public function rules(): array
    {
        return [
            'quantity' => ['required', 'numeric', 'gt:0'],
            'unit_cost' => ['required', 'numeric', 'gt:0'],
            'selling_price' => ['nullable', 'numeric', 'min:0'],
            'purchase_date' => ['required', 'date'],
            'payment_method' => ['nullable', 'string', Rule::in(['cash', 'qris', 'transfer', 'credit'])],
            'supplier_id' => ['nullable', 'integer', Rule::exists('suppliers', 'id')->where(fn ($query) => $query->where('is_active', true))],
            'invoice_number' => ['nullable', 'string', 'max:255'],
            'due_date' => ['nullable', 'date', 'after_or_equal:purchase_date'],
            'notes' => ['nullable', 'string'],
            'idempotency_key' => ['required', 'uuid'],
        ];
    }

    public function withValidator($validator): void
    {
        $validator->after(function ($validator): void {
            if ($this->input('payment_method') === 'credit') {
                $validator->errors()->add('payment_method', 'Pembelian kredit/utang supplier tidak tersedia pada sistem saat ini.');
                return;
            }
        });
    }
}
