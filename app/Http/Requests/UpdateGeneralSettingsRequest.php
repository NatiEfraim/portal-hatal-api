<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class UpdateGeneralSettingsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'content' => 'required|array',
            'type' => 'required|string'
        ];
    }
    public function messages(): array
    {
        return [
            'content.required' => 'הכנס פרטי הגדרות האתר ',
            'content.json' => 'המידע אינו בפורמט הנכון',
            'type.required' => 'הכנס את סוג הגדרות האתר ',
            'type.string' => 'סוג הגדרות האתר אינו בפורמט הנכון ',
        ];
    }
}
