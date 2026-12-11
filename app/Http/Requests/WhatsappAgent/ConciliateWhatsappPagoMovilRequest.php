<?php

namespace App\Http\Requests\WhatsappAgent;

use Illuminate\Foundation\Http\FormRequest;

class ConciliateWhatsappPagoMovilRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        foreach (['reading_id'] as $key) {
            if ((int) $this->input($key, 0) <= 0) {
                $this->merge([$key => null]);
            }
        }

        foreach (['payer_document', 'reference', 'amount', 'date', 'bank'] as $key) {
            if (trim((string) $this->input($key, '')) === '') {
                $this->merge([$key => null]);
            }
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'payer_phone' => ['required', 'string', 'max:32'],
            'payer_document' => ['nullable', 'string', 'max:20'],
            'reading_id' => ['nullable', 'integer'],
            'reference' => ['nullable', 'string', 'max:40'],
            'amount' => ['nullable', 'string', 'max:40'],
            'date' => ['nullable', 'string', 'max:40'],
            'bank' => ['nullable', 'string', 'max:80'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'payer_phone.required' => 'Pídele al cliente el número de teléfono desde el que hizo el pago móvil.',
        ];
    }
}
