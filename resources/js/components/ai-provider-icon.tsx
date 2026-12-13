import { Aperture, Asterisk, Server } from 'lucide-react';
import { cn } from '@/lib/utils';
import type { AiProviderSetting } from '@/types';

// Simple marks in each provider's colours, not their official logos.
const tiles: Record<AiProviderSetting['provider'], string> = {
    anthropic: 'bg-[#D97757] text-white',
    openai: 'bg-neutral-900 text-white dark:bg-white dark:text-neutral-900',
    gemini: 'bg-gradient-to-br from-[#4285F4] via-[#9B72CB] to-[#D96570] text-white',
    mistral: 'bg-[#FA520F] text-white',
    ollama: 'border bg-card text-foreground',
};

function Mark({ provider }: { provider: AiProviderSetting['provider'] }) {
    switch (provider) {
        case 'anthropic':
            return <Asterisk className="size-5" strokeWidth={2.5} />;
        case 'openai':
            return <Aperture className="size-5" />;
        case 'gemini':
            return (
                <svg
                    viewBox="0 0 24 24"
                    className="size-5"
                    fill="currentColor"
                    aria-hidden
                >
                    <path d="M12 2c.6 5.4 4.6 9.4 10 10-5.4.6-9.4 4.6-10 10-.6-5.4-4.6-9.4-10-10 5.4-.6 9.4-4.6 10-10Z" />
                </svg>
            );
        case 'mistral':
            return (
                <svg
                    viewBox="0 0 20 20"
                    className="size-5"
                    fill="currentColor"
                    aria-hidden
                >
                    <path d="M2 3h4v4H2zM14 3h4v4h-4zM2 7h8v3H2zM10 7h8v3h-8zM2 10h4v7H2zM8 10h4v3H8zM14 10h4v7h-4z" />
                </svg>
            );
        case 'ollama':
            return <Server className="size-5" />;
    }
}

export default function AiProviderIcon({
    provider,
    className,
}: {
    provider: AiProviderSetting['provider'];
    className?: string;
}) {
    return (
        <span
            className={cn(
                'flex size-10 shrink-0 items-center justify-center rounded-lg',
                tiles[provider],
                className,
            )}
        >
            <Mark provider={provider} />
        </span>
    );
}
