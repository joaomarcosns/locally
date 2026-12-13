<?php

namespace App\Http\Requests\Projects;

use App\Support\Locales;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class SaveProjectRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        if (is_string($this->base_locale)) {
            $this->merge(['base_locale' => Locales::normalize($this->base_locale)]);
        }

        if (is_array($this->locales)) {
            $this->merge(['locales' => array_values(array_map(
                fn ($tag) => is_string($tag) ? Locales::normalize($tag) : $tag,
                $this->locales,
            ))]);
        }
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $updating = $this->isMethod('patch');

        return [
            'name' => ['required', 'string', 'max:80'],
            'base_locale' => ['required', 'string', 'regex:'.Locales::PATTERN],
            'locales' => ['array', 'max:100', ...($updating ? ['required', 'min:1'] : [])],
            'locales.*' => ['string', 'distinct', 'regex:'.Locales::PATTERN],
            'require_review' => [$updating ? 'required' : 'sometimes', 'boolean'],
            'version' => [$updating ? 'required' : 'prohibited', 'integer', 'min:1'],
        ];
    }

    /**
     * @return array<int, callable(Validator): void>
     */
    public function after(): array
    {
        return [function (Validator $validator) {
            if ($this->isMethod('patch') && is_array($this->locales) && ! in_array($this->base_locale, $this->locales, true)) {
                $validator->errors()->add('base_locale', __('The base language must be one of the project languages.'));
            }
        }];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'base_locale.regex' => __('Use a language code like en, pt-BR, or zh-Hans.'),
            'locales.*.regex' => __('Use a language code like en, pt-BR, or zh-Hans.'),
            'locales.*.distinct' => __('Each language can be added only once.'),
        ];
    }
}
