<?php

namespace App\Http\Requests\Api\Members;

use App\Support\ListFile;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ExportMembersRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** The user list has no filters: only the file format is chosen (Doc 12 section 8). */
    public function rules(): array
    {
        return ['format' => ['nullable', Rule::in(ListFile::FORMATS)]];
    }
}
