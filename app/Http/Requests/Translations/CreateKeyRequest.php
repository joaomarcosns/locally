<?php

namespace App\Http\Requests\Translations;

use App\Models\TranslationKey;
use App\Rules\IcuMessageRule;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class CreateKeyRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        $namespace = trim((string) $this->input('namespace'));

        $this->merge([
            'namespace' => $namespace === '' ? TranslationKey::DEFAULT_NAMESPACE : $namespace,
            'key' => trim((string) $this->input('key')),
        ]);
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'namespace' => ['required', 'string', 'max:64', 'regex:'.TranslationKey::NAMESPACE_PATTERN],
            'key' => ['required', 'string', 'max:200', 'regex:'.TranslationKey::KEY_PATTERN],
            'description' => ['nullable', 'string', 'max:1000'],
            'value' => ['nullable', 'string', 'max:10000', new IcuMessageRule],
            'translations' => ['nullable', 'array'],
            'translations.*' => ['nullable', 'string', 'max:10000', new IcuMessageRule],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'namespace.regex' => __('Use lowercase letters, numbers, - and _.'),
            'key.regex' => __('Use letters, numbers, dots, - and _.'),
        ];
    }
}
