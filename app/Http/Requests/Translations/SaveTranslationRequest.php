<?php

namespace App\Http\Requests\Translations;

use App\Rules\IcuMessageRule;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class SaveTranslationRequest extends FormRequest
{
    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'value' => ['required', 'string', 'max:10000', new IcuMessageRule],
            // Null when the translation did not exist yet.
            'version' => ['present', 'nullable', 'integer', 'min:1'],
        ];
    }
}
