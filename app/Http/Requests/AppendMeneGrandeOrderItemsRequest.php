<?php

namespace App\Http\Requests;

use App\Support\Orders\MeneGrandeManualItems;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Líneas que IntegraCorp agrega a un Pedido de Medicamentos pendiente (desde Fallas de inventario).
 * La referencia es única por envío: repetirla devuelve el pedido sin agregar dos veces.
 */
class AppendMeneGrandeOrderItemsRequest extends FormRequest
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
            'reference' => ['required', 'string', 'regex:/^[A-Z0-9-]{6,60}$/'],
            'requested_by' => ['nullable', 'string', 'max:200'],
            'items' => ['nullable', 'array', 'max:200'],
            'items.*.product_id' => ['required', 'integer', 'distinct', Rule::exists('products', 'id')],
            'items.*.quantity' => ['required', 'integer', 'min:1', 'max:100000'],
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
                $items = $this->input('items');
                $manual = $this->input('manual_items');

                if ((! is_array($items) || $items === []) && (! is_array($manual) || $manual === [])) {
                    $validator->errors()->add('items', 'No hay productos para agregar al pedido.');

                    return;
                }

                foreach (is_array($manual) ? $manual : [] as $index => $line) {
                    if (! is_array($line) || ! MeneGrandeManualItems::hasDescription($line)) {
                        $validator->errors()->add('manual_items.'.$index, 'Cada producto no catalogado necesita al menos el nombre, el principio activo o el código.');
                    }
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
            'reference.regex' => 'La referencia del envío no tiene el formato esperado.',
            'items.*.product_id.exists' => 'Uno de los productos no existe en Farmadoc.',
            'items.*.product_id.distinct' => 'Hay productos repetidos en el envío.',
            'items.*.quantity.min' => 'Cada cantidad debe ser al menos 1.',
            'manual_items.*.quantity.min' => 'La cantidad de cada producto no catalogado debe ser al menos 1.',
            'manual_items.*.*.max' => 'Los datos de un producto no catalogado no pueden pasar de 255 caracteres.',
        ];
    }
}
