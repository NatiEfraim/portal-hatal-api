<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class UuidsArrayRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            '*' => 'uuid',
        ];
    }

    public function messages()
    {
        return [
            '*.uuid' => 'נא לשלוח את הפורמט הנכון עבור מזהה האתר (UUID)',

        ];
    }
}
