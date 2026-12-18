import { Form, router } from '@inertiajs/react';
import { ExternalLink } from 'lucide-react';
import { useState } from 'react';
import AiProviderIcon from '@/components/ai-provider-icon';
import InputError from '@/components/input-error';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { useTranslations } from '@/hooks/use-translations';
import { destroy, update } from '@/routes/teams/ai';
import type { AiProviderSetting } from '@/types';

const keyPages: Record<AiProviderSetting['provider'], string> = {
    anthropic: 'https://console.anthropic.com/settings/keys',
    openai: 'https://platform.openai.com/api-keys',
    gemini: 'https://aistudio.google.com/apikey',
    mistral: 'https://console.mistral.ai/api-keys',
    ollama: 'https://ollama.com/download',
};

export default function AiProviderCard({
    teamSlug,
    setting,
}: {
    teamSlug: string;
    setting: AiProviderSetting;
}) {
    const t = useTranslations();
    const [open, setOpen] = useState(false);
    const [removing, setRemoving] = useState(false);
    const id = (field: string) => `${setting.provider}-${field}`;

    const remove = () => {
        if (
            !window.confirm(
                t('Remove :provider and forget its key?', {
                    provider: setting.label,
                }),
            )
        ) {
            return;
        }

        router.delete(destroy.url([teamSlug, setting.provider]), {
            preserveScroll: true,
            onStart: () => setRemoving(true),
            onFinish: () => setRemoving(false),
        });
    };

    return (
        <div className="rounded-xl border bg-card">
            <div className="flex items-center gap-4 p-4">
                <AiProviderIcon provider={setting.provider} />
                <div className="min-w-0 flex-1">
                    <div className="flex flex-wrap items-center gap-2">
                        <p className="font-medium">{setting.label}</p>
                        {setting.active ? (
                            <Badge>{t('In use')}</Badge>
                        ) : setting.configured ? (
                            <Badge variant="secondary">{t('Set up')}</Badge>
                        ) : null}
                    </div>
                    <p className="truncate text-sm text-muted-foreground">
                        {setting.configured
                            ? [
                                  setting.model,
                                  setting.key_hint &&
                                      t('key :hint', {
                                          hint: setting.key_hint,
                                      }),
                                  setting.base_url,
                              ]
                                  .filter(Boolean)
                                  .join(' · ')
                            : setting.uses_key
                              ? t('Not set up')
                              : t('Runs on your own server')}
                    </p>
                </div>
                <Button
                    type="button"
                    variant={setting.configured ? 'outline' : 'secondary'}
                    size="sm"
                    onClick={() => setOpen(!open)}
                    aria-expanded={open}
                >
                    {open
                        ? t('Close')
                        : setting.configured
                          ? t('Edit')
                          : t('Set up')}
                </Button>
            </div>

            {open && (
                <Form
                    {...update.form([teamSlug, setting.provider])}
                    // Remount with fresh defaults once the saved provider comes back with a new version.
                    key={setting.version ?? 'new'}
                    options={{ preserveScroll: true }}
                    onSuccess={() => setOpen(false)}
                    className="space-y-4 border-t p-4"
                >
                    {({ errors, processing }) => (
                        <>
                            <input
                                type="hidden"
                                name="version"
                                value={setting.version ?? ''}
                            />

                            {setting.uses_key ? (
                                <div className="grid gap-2">
                                    <Label htmlFor={id('key')}>
                                        {t('API key')}
                                    </Label>
                                    <Input
                                        id={id('key')}
                                        name="key"
                                        type="password"
                                        autoComplete="off"
                                        placeholder={
                                            setting.key_hint
                                                ? t(
                                                      'Saved (:hint). Leave empty to keep it.',
                                                      {
                                                          hint: setting.key_hint,
                                                      },
                                                  )
                                                : t('Paste your API key')
                                        }
                                        required={!setting.configured}
                                    />
                                    <a
                                        href={keyPages[setting.provider]}
                                        target="_blank"
                                        rel="noreferrer"
                                        className="inline-flex w-fit items-center gap-1 text-xs text-muted-foreground underline-offset-4 hover:underline"
                                    >
                                        {t('Get a key from :provider', {
                                            provider: setting.label,
                                        })}
                                        <ExternalLink className="size-3" />
                                    </a>
                                    <InputError message={errors.key} />
                                </div>
                            ) : (
                                <div className="grid gap-2">
                                    <Label htmlFor={id('base_url')}>
                                        {t('Server address')}
                                    </Label>
                                    <Input
                                        id={id('base_url')}
                                        name="base_url"
                                        type="url"
                                        defaultValue={setting.base_url ?? ''}
                                        placeholder="http://localhost:11434"
                                        required
                                    />
                                    <a
                                        href={keyPages.ollama}
                                        target="_blank"
                                        rel="noreferrer"
                                        className="inline-flex w-fit items-center gap-1 text-xs text-muted-foreground underline-offset-4 hover:underline"
                                    >
                                        {t('Install Ollama')}
                                        <ExternalLink className="size-3" />
                                    </a>
                                    <InputError message={errors.base_url} />
                                </div>
                            )}

                            <div className="grid gap-2">
                                <Label htmlFor={id('model')}>
                                    {t('Model')}
                                </Label>
                                <Input
                                    id={id('model')}
                                    name="model"
                                    defaultValue={setting.model ?? ''}
                                    placeholder={setting.default_model}
                                    className="font-mono"
                                />
                                <p className="text-xs text-muted-foreground">
                                    {t('Leave empty to use :model.', {
                                        model: setting.default_model,
                                    })}
                                </p>
                                <InputError message={errors.model} />
                            </div>

                            <label className="flex items-start gap-3">
                                <input type="hidden" name="active" value="0" />
                                <Checkbox
                                    name="active"
                                    value="1"
                                    defaultChecked={setting.active}
                                    className="mt-0.5"
                                />
                                <span className="grid gap-1">
                                    <span className="text-sm font-medium">
                                        {t('Use for translations')}
                                    </span>
                                    <span className="text-sm text-muted-foreground">
                                        {t(
                                            'The Generate with AI button uses this provider. Only one is used at a time.',
                                        )}
                                    </span>
                                </span>
                            </label>

                            <InputError message={errors.version} />

                            <div className="flex items-center gap-2">
                                <Button type="submit" disabled={processing}>
                                    {processing && <Spinner />}
                                    {t('Save')}
                                </Button>
                                {setting.configured && (
                                    <Button
                                        type="button"
                                        variant="ghost"
                                        className="text-destructive hover:text-destructive"
                                        onClick={remove}
                                        disabled={removing}
                                    >
                                        {t('Remove')}
                                    </Button>
                                )}
                            </div>
                        </>
                    )}
                </Form>
            )}
        </div>
    );
}
