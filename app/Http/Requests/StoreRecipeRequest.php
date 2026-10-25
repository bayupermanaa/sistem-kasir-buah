<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreRecipeRequest extends FormRequest
{
    public function authorize(): bool { return $this->user()?->role === 'owner'; }
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'finished_product_id' => ['required', 'integer', Rule::exists('products', 'id')->where(fn ($q) => $q->where('is_active', true))],
            'standard_output_quantity' => ['required', 'numeric', 'gt:0'],
            'is_active' => ['nullable', 'boolean'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.ingredient_product_id' => ['required', 'integer', Rule::exists('products', 'id')->where(fn ($q) => $q->where('is_active', true))],
            'items.*.quantity_per_batch' => ['required', 'numeric', 'gt:0'],
        ];
    }
}
