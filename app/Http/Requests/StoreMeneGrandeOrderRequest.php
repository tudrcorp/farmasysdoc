<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreMeneGrandeOrderRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'partner_company' => ['required', 'string', 'max:255', Rule::exists('partner_companies', 'code')],
            'client_id' => ['required', 'integer', Rule::exists('clients', 'id')],
            'order_number' => ['required', 'string', 'regex:/^MG-[A-Z0-9-]{6,40}$/'],
            'branch_id' => ['nullable', 'integer', 'min:1'],
            'requested_by' => ['nullable', 'string', 'max:200'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'items' => ['required', 'array', 'min:1', 'max:200'],
            'items.*.product_id' => ['required', 'integer', 'distinct', Rule::exists('products', 'id')],
            'items.*.quantity' => ['required', 'integer', 'min:1', 'max:100000'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'partner_company.exists' => 'La compañía aliada no existe en Farmadoc.',
            'client_id.exists' => 'El cliente del aliado no existe en Farmadoc.',
            'branch_id.integer' => 'La sucursal indicada no es válida.',
            'branch_id.min' => 'La sucursal indicada no es válida.',
            'order_number.regex' => 'El número de pedido no tiene el formato esperado (MG-…).',
            'items.required' => 'El pedido no tiene productos.',
            'items.max' => 'El pedido no puede tener más de 200 productos.',
            'items.*.product_id.exists' => 'Uno de los productos no existe en Farmadoc.',
            'items.*.product_id.distinct' => 'Hay productos repetidos en el pedido.',
            'items.*.quantity.min' => 'Cada cantidad debe ser al menos 1.',
        ];
    }
}
