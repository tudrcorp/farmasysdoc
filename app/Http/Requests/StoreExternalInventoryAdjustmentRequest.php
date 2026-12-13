<?php

namespace App\Http\Requests;

use App\Support\Inventory\InventoryAdjustmentReason;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreExternalInventoryAdjustmentRequest extends FormRequest
{
    public const REFERENCE_PATTERN = '/^AJ-[A-Z0-9-]{6,40}$/';

    public const MAX_ITEMS = 200;

    public const MAX_QUANTITY = 100000;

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
            'reference' => ['required', 'string', 'regex:'.self::REFERENCE_PATTERN],
            'branch_id' => ['required', 'integer', 'min:1'],
            'reason' => ['required', 'string', Rule::in(array_keys(InventoryAdjustmentReason::externalOptions()))],
            'notes' => ['required', 'string', 'min:5', 'max:1000'],
            'requested_by' => ['required', 'string', 'max:200'],
            'items' => ['required', 'array', 'min:1', 'max:'.self::MAX_ITEMS],
            'items.*.product_id' => ['required', 'integer', 'min:1', 'distinct'],
            'items.*.quantity' => ['required', 'integer', 'min:1', 'max:'.self::MAX_QUANTITY],
            'items.*.unit_cost' => ['nullable', 'numeric', 'gt:0', 'max:1000000'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'reference.regex' => 'La referencia del ajuste no tiene el formato esperado.',
            'branch_id.*' => 'La sucursal no es válida.',
            'reason.*' => 'El motivo del ajuste no es válido.',
            'notes.required' => 'Falta la explicación del ajuste.',
            'notes.min' => 'La explicación del ajuste es muy corta.',
            'notes.max' => 'La explicación del ajuste no puede pasar de 1.000 caracteres.',
            'requested_by.required' => 'Falta el nombre del analista.',
            'items.required' => 'El ajuste no tiene productos.',
            'items.max' => 'El ajuste no puede tener más de '.self::MAX_ITEMS.' productos.',
            'items.*.product_id.distinct' => 'Un producto está repetido en el ajuste.',
            'items.*.product_id.*' => 'Uno de los productos no es válido.',
            'items.*.quantity.*' => 'Las cantidades deben ser números enteros entre 1 y '.number_format(self::MAX_QUANTITY, 0, ',', '.').'.',
            'items.*.unit_cost.*' => 'El costo unitario debe ser mayor a cero.',
        ];
    }
}
