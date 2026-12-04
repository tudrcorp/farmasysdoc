<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class ReviewMeneGrandeTransferRequest extends FormRequest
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
        $isDifference = $this->routeIs('api.external.mene-grande.orders.difference');

        return [
            'fingerprint' => ['required', 'string', 'regex:/^[a-f0-9]{64}$/'],
            'reviewed_by' => ['required', 'string', 'max:200'],
            'note' => $isDifference ? ['required', 'string', 'min:5', 'max:1000'] : ['prohibited'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'fingerprint.required' => 'Falta la huella del traslado revisado.',
            'fingerprint.regex' => 'La huella del traslado no es válida.',
            'note.required' => 'Describa la diferencia encontrada.',
            'note.min' => 'Describa la diferencia con al menos 5 caracteres.',
        ];
    }
}
