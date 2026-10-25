<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreProductionBatchRequest extends FormRequest
{
    public function authorize(): bool { return $this->user()?->role === 'owner'; }

    protected function prepareForValidation(): void
    {
        $costs = collect($this->input('additional_costs', []))
            ->map(function ($cost): array {
                $cost = is_array($cost) ? $cost : [];

                return [
                    'description' => trim((string) ($cost['description'] ?? '')),
                    'amount' => $cost['amount'] ?? null,
                    'payment_method' => $cost['payment_method'] ?? null,
                ];
            })
            ->filter(fn (array $cost): bool => $cost['description'] !== '' || $cost['amount'] !== null && $cost['amount'] !== '' || $cost['payment_method'] !== null && $cost['payment_method'] !== '')
            ->values()
            ->all();

        $this->merge(['additional_costs' => $costs]);
    }

    public function rules(): array
    {
        return [
            'production_date' => ['required', 'date'],
            'output_quantity' => ['required', 'numeric', 'gt:0'],
            'idempotency_key' => ['required', 'uuid', 'max:100'],
            'notes' => ['nullable', 'string'],
            'additional_costs' => ['nullable', 'array'],
            'additional_costs.*.description' => ['required', 'string', 'max:255'],
            'additional_costs.*.amount' => ['required', 'numeric', 'gt:0'],
            'additional_costs.*.payment_method' => ['required', Rule::in(['cash', 'bank'])],
        ];
    }
}
