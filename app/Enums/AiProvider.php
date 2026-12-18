<?php

namespace App\Enums;

/**
 * AI services a team can use to suggest translations.
 */
enum AiProvider: string
{
    case Anthropic = 'anthropic';
    case OpenAi = 'openai';
    case Gemini = 'gemini';
    case Mistral = 'mistral';
    case Ollama = 'ollama';

    public function label(): string
    {
        return match ($this) {
            self::Anthropic => 'Claude (Anthropic)',
            self::OpenAi => 'OpenAI',
            self::Gemini => 'Google Gemini',
            self::Mistral => 'Mistral',
            self::Ollama => 'Ollama',
        };
    }

    /** The model used when the team leaves the field empty. */
    public function defaultModel(): string
    {
        return match ($this) {
            self::Anthropic => 'claude-opus-5-5',
            self::OpenAi => 'gpt-5-mini',
            self::Gemini => 'gemini-2.5-flash',
            self::Mistral => 'mistral-large-latest',
            self::Ollama => 'llama3.2',
        };
    }

    /** Ollama runs on a server the team points to and has no key; the others are cloud APIs with a key. */
    public function usesKey(): bool
    {
        return $this !== self::Ollama;
    }

    /**
     * The providers this install offers. Ollama makes the server call a URL a team admin types, so a shared,
     * multi-tenant install can turn it off with AI_ALLOW_OLLAMA=false.
     *
     * @return list<self>
     */
    public static function offered(): array
    {
        // Ollama is the last case, so filtering it out keeps the list keys.
        return array_filter(self::cases(), fn (self $provider) => $provider !== self::Ollama || config('services.ollama.allowed'));
    }
}
