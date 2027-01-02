import { router } from '@inertiajs/react';
import { GitMerge } from 'lucide-react';
import { useEffect, useState } from 'react';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import {
    Dialog,
    DialogClose,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
    DialogTrigger,
} from '@/components/ui/dialog';
import { Spinner } from '@/components/ui/spinner';
import { useTranslations } from '@/hooks/use-translations';
import { choiceId, mergePayload } from '@/lib/branch-merge';
import type { Choice, MergePreview, MergeRow } from '@/lib/branch-merge';
import { merge, preview as previewRoute } from '@/routes/branches';

const CHANGE_LABELS: Record<MergeRow['change'], string> = {
    created: 'New on main',
    updated: 'Updates main',
    unchanged: 'Same as main',
    conflict: 'Conflict',
};

/**
 * "Merge into main": preview what the branch changes on main, pick the keys to publish and, for each text main
 * changed too, which one to keep. The server checks main's versions again when merging.
 */
export default function BranchMergeDialog({
    teamSlug,
    projectSlug,
    branch,
}: {
    teamSlug: string;
    projectSlug: string;
    branch: string;
}) {
    const t = useTranslations();
    const [open, setOpen] = useState(false);
    const [preview, setPreview] = useState<MergePreview | null>(null);
    const [failed, setFailed] = useState(false);
    const [selected, setSelected] = useState<Set<string>>(new Set());
    const [choices, setChoices] = useState<Record<string, Choice>>({});
    const [error, setError] = useState<string | null>(null);
    const [processing, setProcessing] = useState(false);
    const [reload, setReload] = useState(0);

    useEffect(() => {
        if (!open) {
            return;
        }

        let current = true;
        setPreview(null);
        setFailed(false);
        fetch(
            previewRoute.url([teamSlug, projectSlug], { query: { branch } }),
            { headers: { Accept: 'application/json' } },
        )
            .then((response) => {
                if (!response.ok) {
                    throw new Error(String(response.status));
                }

                return response.json() as Promise<MergePreview>;
            })
            .then((body) => {
                if (current) {
                    setPreview(body);
                    setSelected(new Set(body.keys.map((row) => row.key)));
                    setChoices({});
                }
            })
            .catch(() => current && setFailed(true));

        return () => {
            current = false;
        };
    }, [open, reload, teamSlug, projectSlug, branch]);

    const payload = preview ? mergePayload(preview, selected, choices) : null;

    const toggle = (key: string, on: boolean) =>
        setSelected((current) => {
            const next = new Set(current);

            if (on) {
                next.add(key);
            } else {
                next.delete(key);
            }

            return next;
        });

    const run = () => {
        if (!payload) {
            return;
        }

        router.post(merge.url([teamSlug, projectSlug]), payload, {
            onStart: () => {
                setProcessing(true);
                setError(null);
            },
            onFinish: () => setProcessing(false),
            onSuccess: () => setOpen(false),
            onError: (errors) => {
                setError(Object.values(errors)[0] ?? null);
                // Main may have moved on: show its current texts and versions.
                setReload((value) => value + 1);
            },
        });
    };

    return (
        <Dialog open={open} onOpenChange={setOpen}>
            <DialogTrigger asChild>
                <Button variant="outline">
                    <GitMerge />
                    {t('Merge into main')}
                </Button>
            </DialogTrigger>
            <DialogContent className="sm:max-w-3xl">
                <DialogHeader>
                    <DialogTitle>
                        {t('Merge :branch into main', { branch })}
                    </DialogTitle>
                    <DialogDescription>
                        {t(
                            'Selected keys and their texts are published on main and leave the branch. Where main changed a text too, choose which one to keep.',
                        )}
                    </DialogDescription>
                </DialogHeader>

                {failed ? (
                    <p className="text-sm text-destructive">
                        {t('Could not load the merge preview.')}
                    </p>
                ) : preview === null ? (
                    <Spinner />
                ) : (
                    <ul className="max-h-[55vh] space-y-3 overflow-y-auto pr-1">
                        {preview.keys.map((row) => (
                            <li
                                key={row.key}
                                className="rounded-xl border bg-card p-3 text-sm"
                            >
                                <label className="flex items-center gap-2">
                                    <Checkbox
                                        checked={selected.has(row.key)}
                                        onCheckedChange={(value) =>
                                            toggle(row.key, value === true)
                                        }
                                    />
                                    <span className="font-mono">{row.key}</span>
                                    <Badge
                                        variant={
                                            row.change === 'conflict'
                                                ? 'destructive'
                                                : 'secondary'
                                        }
                                    >
                                        {t(CHANGE_LABELS[row.change])}
                                    </Badge>
                                </label>
                                {row.translations
                                    .filter(
                                        (translation) =>
                                            translation.change === 'conflict',
                                    )
                                    .map((translation) => {
                                        const id = choiceId(
                                            row.key,
                                            translation.locale,
                                        );

                                        return (
                                            <fieldset
                                                key={id}
                                                disabled={
                                                    !selected.has(row.key)
                                                }
                                                className="mt-2 grid gap-1 rounded-md bg-muted/40 p-2 sm:grid-cols-2"
                                            >
                                                <legend className="font-mono text-xs text-muted-foreground">
                                                    {translation.locale}
                                                </legend>
                                                {(
                                                    ['branch', 'main'] as const
                                                ).map((side) => (
                                                    <label
                                                        key={side}
                                                        className="flex items-start gap-2"
                                                    >
                                                        <input
                                                            type="radio"
                                                            name={id}
                                                            checked={
                                                                choices[id] ===
                                                                side
                                                            }
                                                            onChange={() =>
                                                                setChoices(
                                                                    (
                                                                        current,
                                                                    ) => ({
                                                                        ...current,
                                                                        [id]: side,
                                                                    }),
                                                                )
                                                            }
                                                            className="mt-1"
                                                        />
                                                        <span>
                                                            <span className="block text-xs text-muted-foreground">
                                                                {side ===
                                                                'branch'
                                                                    ? t(
                                                                          'Keep the branch text',
                                                                      )
                                                                    : t(
                                                                          'Keep the main text',
                                                                      )}
                                                            </span>
                                                            {side === 'branch'
                                                                ? translation.branch
                                                                : translation.main}
                                                        </span>
                                                    </label>
                                                ))}
                                            </fieldset>
                                        );
                                    })}
                            </li>
                        ))}
                    </ul>
                )}

                {error && <p className="text-sm text-destructive">{error}</p>}

                <DialogFooter className="gap-2">
                    <DialogClose asChild>
                        <Button variant="outline">{t('Cancel')}</Button>
                    </DialogClose>
                    <Button
                        disabled={
                            processing ||
                            payload === null ||
                            payload.keys.length === 0
                        }
                        onClick={run}
                    >
                        {processing ? <Spinner /> : <GitMerge />}
                        {t('Merge :count keys', {
                            count: payload?.keys.length ?? 0,
                        })}
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}
