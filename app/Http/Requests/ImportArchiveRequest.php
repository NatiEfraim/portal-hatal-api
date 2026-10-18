<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class ImportArchiveRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // the route is limited to admins
    }

    public function rules(): array
    {
        return [
            // without a file, the tasks waiting in the bucket's import folders are imported
            'file' => ['nullable', 'file', 'mimetypes:application/json,text/plain', 'max:' . config('archive.import_max_kb', 20480)],
        ];
    }

    public function messages()
    {
        return [
            'file.required' => 'יש לבחור קובץ לייבוא',
            'file.mimetypes' => 'הקובץ חייב להיות קובץ JSON',
            'file.max' => 'הקובץ גדול מדי',
        ];
    }
}
