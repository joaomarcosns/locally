<?php

namespace App\Http\Requests\Translations;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class ReviewSelectedRequest extends FormRequest
{
    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'decision' => ['required', 'in:approve,return'],
            'rows' => ['required', 'array', 'min:1', 'max:100'],
            'rows.*.key' => ['required', 'string', 'max:64'],
            'rows.*.locale' => ['required', 'string', 'max:35'],
            'rows.*.version' => ['required', 'integer', 'min:1'],
        ];
    }
}
