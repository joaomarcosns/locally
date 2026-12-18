<?php

namespace App\Http\Requests\Translations;

use App\Rules\IcuMessageRule;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class ApproveTranslationRequest extends FormRequest
{
    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'version' => ['required', 'integer', 'min:1'],
            // Present when the reviewer corrected the text before approving.
            'value' => ['nullable', 'string', 'max:10000', new IcuMessageRule],
        ];
    }
}
