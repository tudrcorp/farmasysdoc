<?php

namespace App\Http\Requests;

use App\Services\WhatsappAgent\ExternalWhatsappHandoffReceiver;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Documento (récipe, informe, cédula) que el cliente le mandó a Sol2 y que acompaña el caso derivado.
 */
class StoreExternalWhatsappHandoffFileRequest extends FormRequest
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
        $maxBase64 = (int) ceil(ExternalWhatsappHandoffReceiver::MAX_FILE_BYTES * 4 / 3) + 8;

        return [
            'message_id' => ['required', 'string', 'regex:/^[A-Za-z0-9._:-]{4,120}$/'],
            'mime_type' => ['nullable', 'string', 'max:120'],
            'file_name' => ['nullable', 'string', 'max:150'],
            'caption' => ['nullable', 'string', 'max:1000'],
            'content_base64' => ['required', 'string', 'min:20', 'max:'.$maxBase64],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'message_id.*' => 'El identificador del archivo no es válido.',
            'content_base64.required' => 'Falta el contenido del archivo.',
            'content_base64.max' => 'El archivo pasa del tamaño permitido ('.(int) (ExternalWhatsappHandoffReceiver::MAX_FILE_BYTES / 1048576).' MB).',
        ];
    }
}
