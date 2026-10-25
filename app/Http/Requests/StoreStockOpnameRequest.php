<?php

namespace App\Http\Requests;

use Illuminate\Support\Str;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreStockOpnameRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->role === 'owner';
    }

    protected function prepareForValidation(): void
    {
        $this->merge([
            'idempotency_key' => $this->input('idempotency_key') ?: (string) Str::uuid(),
        ]);
    }

    public function rules(): array
    {
        return [
            'opname_date' => ['required', 'date'],
            'idempotency_key' => ['required', 'uuid'],
            'notes' => ['nullable', 'string'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.product_id' => ['required', 'integer', 'distinct', Rule::exists('products', 'id')],
            'items.*.physical_quantity' => ['required', 'numeric', 'min:0'],
            'items.*.snapshot_token' => ['nullable', 'string', 'size:64'],
            'items.*.notes' => ['nullable', 'string', 'max:255'],
        ];
    }
}
