<?php

namespace App\Http\Requests;

use App\Support\Orders\MeneGrandeManualItems;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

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
            // Puede venir vacío si el pedido solo trae productos no catalogados (se valida en after()).
            'items' => ['present', 'array', 'max:200'],
            'items.*.product_id' => ['required', 'integer', 'distinct', Rule::exists('products', 'id')],
            'items.*.quantity' => ['required', 'integer', 'min:1', 'max:100000'],
            // Productos no catalogados (solo informativos): texto libre, al menos uno de los tres datos.
            'manual_items' => ['nullable', 'array', 'max:200'],
            'manual_items.*' => ['array'],
            'manual_items.*.name' => ['nullable', 'string', 'max:'.MeneGrandeManualItems::TEXT_MAX],
            'manual_items.*.active_ingredient' => ['nullable', 'string', 'max:'.MeneGrandeManualItems::TEXT_MAX],
            'manual_items.*.code' => ['nullable', 'string', 'max:'.MeneGrandeManualItems::TEXT_MAX],
            'manual_items.*.quantity' => ['required', 'integer', 'min:1', 'max:'.MeneGrandeManualItems::MAX_QUANTITY],
        ];
    }

    /**
     * @return array<int, \Closure(Validator): void>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                $manual = $this->input('manual_items');
                $items = $this->input('items');

                if ((! is_array($items) || $items === []) && (! is_array($manual) || $manual === [])) {
                    $validator->errors()->add('items', 'El pedido no tiene productos.');

                    return;
                }

                if (! is_array($manual)) {
                    return;
                }

                foreach ($manual as $index => $line) {
                    if (! is_array($line) || ! MeneGrandeManualItems::hasDescription($line)) {
                        $validator->errors()->add('manual_items.'.$index, 'Cada producto no catalogado necesita al menos el nombre, el principio activo o el código.');
                    }
                }

                if (count((array) $this->input('items')) + count($manual) > 200) {
                    $validator->errors()->add('manual_items', 'El pedido no puede tener más de 200 líneas entre productos y no catalogados.');
                }
            },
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
            'items.present' => 'El pedido no tiene productos.',
            'items.max' => 'El pedido no puede tener más de 200 productos.',
            'items.*.product_id.exists' => 'Uno de los productos no existe en Farmadoc.',
            'items.*.product_id.distinct' => 'Hay productos repetidos en el pedido.',
            'items.*.quantity.min' => 'Cada cantidad debe ser al menos 1.',
            'manual_items.max' => 'El pedido no puede tener más de 200 productos no catalogados.',
            'manual_items.*.quantity.required' => 'Indique la cantidad de cada producto no catalogado.',
            'manual_items.*.quantity.min' => 'La cantidad de cada producto no catalogado debe ser al menos 1.',
            'manual_items.*.*.max' => 'Los datos de un producto no catalogado no pueden pasar de 255 caracteres.',
        ];
    }
}
