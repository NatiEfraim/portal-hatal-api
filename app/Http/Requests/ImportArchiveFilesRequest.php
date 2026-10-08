<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class ImportArchiveFilesRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // the route is limited to admins
    }

    public function rules(): array
    {
        $extensions = implode(',', array_merge(config('archive.allowed_extensions', []), ['zip']));
        return [
            'files' => ['required', 'array', 'min:1'],
            'files.*' => ['file', 'extensions:' . $extensions, 'max:' . config('archive.file_max_kb', 102400)],
        ];
    }

    public function messages()
    {
        return [
            'files.required' => 'יש לבחור קבצים לייבוא',
            'files.*.extensions' => 'סוג הקובץ אינו נתמך',
            'files.*.max' => 'הקובץ גדול מדי',
        ];
    }
}
