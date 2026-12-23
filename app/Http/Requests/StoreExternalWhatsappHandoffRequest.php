<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Caso que Sol2 (bot de Tu Dr. En Casa) deriva a la Bandeja de WhatsApp de Farmadoc.
 */
class StoreExternalWhatsappHandoffRequest extends FormRequest
{
    public const REFERENCE_PATTERN = '/^SOL2-[A-Za-z0-9][A-Za-z0-9-]{0,59}$/';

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
            'phone' => ['required', 'string', 'max:30', 'regex:/^[0-9+\s().-]{8,30}$/'],
            'name' => ['nullable', 'string', 'max:160'],
            'document_number' => ['nullable', 'string', 'max:20', 'regex:/^[0-9]{5,10}$/'],
            'reason' => ['nullable', 'string', 'max:300'],
            'summary' => ['nullable', 'string', 'max:4000'],
            'line' => ['nullable', 'string', 'regex:/^sol\d{0,2}$/i'],
            'origin' => ['nullable', 'string', 'in:sol2,integracorp'],
            'referred_by' => ['nullable', 'string', 'max:120'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'reference.required' => 'Falta la referencia del caso.',
            'reference.regex' => 'La referencia del caso no tiene el formato esperado (SOL2-…).',
            'phone.*' => 'El teléfono del cliente no es válido.',
            'document_number.regex' => 'La cédula debe tener solo números (5 a 10 dígitos).',
            'summary.max' => 'El resumen no puede pasar de 4000 caracteres.',
        ];
    }
}
