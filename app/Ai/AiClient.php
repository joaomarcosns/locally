<?php

namespace App\Ai;

use Anthropic\Beta\Messages\BetaTextBlock;
use Anthropic\Client;
use Anthropic\Core\Exceptions\AnthropicException;
use App\Enums\AiProvider;
use App\Models\TeamAiProvider;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;

/**
 * Asks the team's AI provider for a JSON object with one string per requested field.
 *
 * Claude goes through the official Anthropic SDK; the other providers have no PHP SDK in this project, so they are
 * called over their HTTP APIs. Every method returns the model's JSON text, or null when it gave none.
 *
 * @throws AnthropicException
 * @throws RequestException
 * @throws ConnectionException
 */
class AiClient
{
    /**
     * @param  list<string>  $fields  the keys the JSON object must have, each with a string value
     */
    public function json(TeamAiProvider $provider, string $system, string $prompt, array $fields): ?string
    {
        $schema = [
            'type' => 'object',
            'properties' => array_fill_keys($fields, ['type' => 'string']),
            'required' => $fields,
            'additionalProperties' => false,
        ];

        return match ($provider->provider) {
            AiProvider::Anthropic => $this->anthropic($provider, $system, $prompt, $schema),
            AiProvider::OpenAi => $this->chatCompletions($provider, 'https://api.openai.com/v1', $system, $prompt, [
                'type' => 'json_schema',
                'json_schema' => ['name' => 'answer', 'strict' => true, 'schema' => $schema],
            ]),
            AiProvider::Mistral => $this->chatCompletions($provider, 'https://api.mistral.ai/v1', $system, $prompt, [
                'type' => 'json_schema',
                'json_schema' => ['name' => 'answer', 'strict' => true, 'schema' => $schema],
            ]),
            AiProvider::Gemini => $this->gemini($provider, $system, $prompt, $fields),
            AiProvider::Ollama => $this->ollama($provider, $system, $prompt, $schema),
        };
    }

    /**
     * @param  array<string, mixed>  $schema
     */
    private function anthropic(TeamAiProvider $provider, string $system, string $prompt, array $schema): ?string
    {
        $message = (new Client(apiKey: $provider->secret))->beta->messages->create(
            maxTokens: 4096,
            messages: [['role' => 'user', 'content' => $prompt]],
            model: $provider->model,
            system: $system,
            outputConfig: ['format' => ['type' => 'json_schema', 'schema' => $schema]],
            // If the model declines for policy reasons, the API retries on its default fallback model.
            fallbacks: 'default',
            betas: ['server-side-fallback-2026-07-01'],
        );

        if ($message->stopReason === 'refusal') {
            return null;
        }

        foreach ($message->content as $block) {
            if ($block instanceof BetaTextBlock) {
                return $block->text;
            }
        }

        return null;
    }

    /**
     * OpenAI and Mistral share the chat completions shape.
     *
     * @param  array<string, mixed>  $responseFormat
     */
    private function chatCompletions(TeamAiProvider $provider, string $baseUrl, string $system, string $prompt, array $responseFormat): ?string
    {
        $response = $this->http()->withToken((string) $provider->secret)->post("$baseUrl/chat/completions", [
            'model' => $provider->model,
            'messages' => [
                ['role' => 'system', 'content' => $system],
                ['role' => 'user', 'content' => $prompt],
            ],
            'response_format' => $responseFormat,
        ])->throw();

        return $this->text($response->json('choices.0.message.content'));
    }

    /**
     * @param  list<string>  $fields
     */
    private function gemini(TeamAiProvider $provider, string $system, string $prompt, array $fields): ?string
    {
        $response = $this->http()
            ->withHeader('x-goog-api-key', (string) $provider->secret)
            ->post('https://generativelanguage.googleapis.com/v1beta/models/'.rawurlencode($provider->model).':generateContent', [
                'systemInstruction' => ['parts' => [['text' => $system]]],
                'contents' => [['role' => 'user', 'parts' => [['text' => $prompt]]]],
                'generationConfig' => [
                    'responseMimeType' => 'application/json',
                    'responseSchema' => [
                        'type' => 'OBJECT',
                        'properties' => array_fill_keys($fields, ['type' => 'STRING']),
                        'required' => $fields,
                    ],
                ],
            ])->throw();

        return $this->text($response->json('candidates.0.content.parts.0.text'));
    }

    /**
     * @param  array<string, mixed>  $schema
     */
    private function ollama(TeamAiProvider $provider, string $system, string $prompt, array $schema): ?string
    {
        $response = $this->http()->post(rtrim((string) $provider->base_url, '/').'/api/chat', [
            'model' => $provider->model,
            'messages' => [
                ['role' => 'system', 'content' => $system],
                ['role' => 'user', 'content' => $prompt],
            ],
            'format' => $schema,
            'stream' => false,
        ])->throw();

        return $this->text($response->json('message.content'));
    }

    private function http(): PendingRequest
    {
        // Local models can take a while on modest hardware; the browser waits on this request. Redirects are not
        // followed, so a provider address cannot bounce the server to another host.
        return Http::acceptJson()->timeout(90)->withoutRedirecting();
    }

    private function text(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }
}
