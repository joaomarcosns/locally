<?php

namespace App\Http\Requests\Translations;

use App\Models\Import;
use App\Models\TranslationKey;
use App\Support\TranslationFile;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ImportRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        $this->merge(['namespace' => trim((string) $this->input('namespace')) ?: null]);
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            // 5 MB holds tens of thousands of keys.
            'file' => ['required', 'file', 'max:5120'],
            'locale' => ['required', 'string'],
            'format' => ['required', Rule::in(array_keys(TranslationFile::FORMATS))],
            'mode' => ['required', Rule::in(Import::MODES)],
            'namespace' => ['nullable', 'string', 'max:64', 'regex:'.TranslationKey::NAMESPACE_PATTERN],
            // One entry per conflict shown on the preview; an entry without a choice counts as missing.
            'resolutions' => ['nullable', 'array', 'max:10000'],
            'resolutions.*.key' => ['required', 'string', 'max:300'],
            'resolutions.*.choice' => ['nullable', Rule::in(['file', 'current'])],
            'resolutions.*.version' => ['required', 'integer'],
        ];
    }

    /**
     * The chosen sides, without entries left unchosen.
     *
     * @return list<array{key: string, choice: 'file'|'current', version: int}>
     */
    public function resolutions(): array
    {
        $chosen = array_filter($this->validated('resolutions') ?? [], fn (array $entry) => ($entry['choice'] ?? null) !== null);

        return array_values(array_map(fn (array $entry) => [
            'key' => $entry['key'],
            'choice' => $entry['choice'],
            'version' => (int) $entry['version'],
        ], $chosen));
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return ['namespace.regex' => __('Use lowercase letters, numbers, - and _.')];
    }
}
