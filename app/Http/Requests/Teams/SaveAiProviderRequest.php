<?php

namespace App\Http\Requests\Teams;

use App\Enums\AiProvider;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class SaveAiProviderRequest extends FormRequest
{
    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $usesUrl = $this->route('provider') === AiProvider::Ollama;

        return [
            'key' => ['nullable', 'string', 'max:500'],
            'base_url' => [$usesUrl ? 'required' : 'nullable', 'url:http,https', 'max:500'],
            'model' => ['nullable', 'string', 'max:100', 'regex:/^[\w.:\/-]+$/'],
            'active' => ['boolean'],
            'version' => ['nullable', 'integer'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return ['model.regex' => __('Use the model name as the provider writes it, like gpt-5-mini.')];
    }
}
