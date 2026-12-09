<?php

namespace App\Http\Requests;

use App\Models\InventoryStockFailure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreExternalStockFailureRequest extends FormRequest
{
    public const REFERENCE_PATTERN = '/^IC-FALLA-[1-9][0-9]{0,17}$/';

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
            'product_id' => ['nullable', 'integer', 'min:1'],
            'inventory_id' => ['nullable', 'integer', 'min:1'],
            'product_name' => ['required', 'string', 'max:255'],
            'reason' => ['required', 'string', Rule::in(array_keys(InventoryStockFailure::REASONS))],
            'stage' => ['required', 'string', Rule::in([InventoryStockFailure::STAGE_PRESCRIPTION, InventoryStockFailure::STAGE_DELIVERY])],
            'existence' => ['nullable', 'numeric', 'min:0', 'max:99999999'],
            'requested_quantity' => ['nullable', 'numeric', 'min:0', 'max:99999999'],
            'is_covered' => ['nullable', 'boolean'],
            'case_code' => ['nullable', 'string', 'max:60'],
            'patient_name' => ['nullable', 'string', 'max:200'],
            'patient_identification' => ['nullable', 'string', 'max:40'],
            'doctor_name' => ['nullable', 'string', 'max:200'],
            'service_order' => ['nullable', 'string', 'max:60'],
            'reported_by' => ['nullable', 'string', 'max:200'],
            'occurred_at' => ['nullable', 'date'],
            'review_status' => ['nullable', 'string', Rule::in([InventoryStockFailure::REVIEW_PENDING, InventoryStockFailure::REVIEW_DONE])],
            'reviewed_at' => ['nullable', 'date'],
            'reviewed_by' => ['nullable', 'string', 'max:200'],
            'review_notes' => ['nullable', 'string', 'max:2000'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'reference.regex' => 'La referencia de la falla no tiene el formato esperado (IC-FALLA-{número}).',
            'branch_id.*' => 'La sucursal no es válida.',
            'product_name.required' => 'Falta el nombre del medicamento.',
            'reason.in' => 'El motivo de la falla no es válido.',
            'stage.in' => 'La etapa de la falla no es válida (RECETA o ENTREGA).',
        ];
    }
}
