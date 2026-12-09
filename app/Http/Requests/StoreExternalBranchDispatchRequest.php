<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class StoreExternalBranchDispatchRequest extends FormRequest
{
    public const REFERENCE_PATTERN = '/^[A-Z0-9][A-Z0-9-]{3,79}$/';

    public const MAX_LINES = 100;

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
            'requested_by' => ['required', 'string', 'max:200'],
            'context' => ['nullable', 'array'],
            'context.case_code' => ['nullable', 'string', 'max:60'],
            'context.patient_name' => ['nullable', 'string', 'max:200'],
            'context.patient_identification' => ['nullable', 'string', 'max:40'],
            'context.service_order' => ['nullable', 'string', 'max:60'],
            'context.quote_number' => ['nullable', 'string', 'max:60'],
            'lines' => ['required', 'array', 'min:1', 'max:'.self::MAX_LINES],
            'lines.*.inventory_id' => ['required', 'integer', 'min:1'],
            'lines.*.product_id' => ['nullable', 'integer', 'min:1'],
            'lines.*.quantity' => ['required', 'integer', 'min:1', 'max:9999'],
            'lines.*.line_reference' => ['nullable', 'string', 'max:80'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'reference.regex' => 'La referencia del despacho no tiene el formato esperado.',
            'branch_id.*' => 'La sucursal no es válida.',
            'requested_by.required' => 'Falta el nombre del analista que entrega.',
            'lines.required' => 'El despacho no tiene productos.',
            'lines.max' => 'El despacho no puede tener más de '.self::MAX_LINES.' productos.',
            'lines.*.inventory_id.*' => 'Uno de los productos no indica su inventario.',
            'lines.*.quantity.*' => 'Las cantidades deben ser números enteros entre 1 y 9.999.',
        ];
    }
}
