<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreExternalBranchTransferRequest extends FormRequest
{
    public const NUMBER_PATTERN = '/^TS-[A-Z0-9-]{6,40}$/';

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
            'transfer_number' => ['required', 'string', 'regex:'.self::NUMBER_PATTERN],
            'from_branch_id' => ['required', 'integer', 'min:1'],
            'to_branch_id' => ['required', 'integer', 'min:1', 'different:from_branch_id'],
            'requested_by' => ['required', 'string', 'max:200'],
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
            'transfer_number.regex' => 'El número de traslado no tiene el formato esperado (TS-…).',
            'from_branch_id.*' => 'La sucursal de origen no es válida.',
            'to_branch_id.different' => 'La sucursal destino debe ser distinta a la de origen.',
            'to_branch_id.*' => 'La sucursal destino no es válida.',
            'requested_by.required' => 'Falta el nombre del analista que solicita el traslado.',
            'items.required' => 'El traslado no tiene productos.',
            'items.max' => 'El traslado no puede tener más de 200 productos.',
            'items.*.product_id.exists' => 'Uno de los productos no existe en Farmadoc.',
            'items.*.product_id.distinct' => 'Hay productos repetidos en el traslado.',
            'items.*.quantity.min' => 'Cada cantidad debe ser al menos 1.',
            'items.*.quantity.*' => 'Las cantidades deben ser números enteros entre 1 y 100.000.',
        ];
    }
}
