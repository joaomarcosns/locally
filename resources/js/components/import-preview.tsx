import { Eye } from 'lucide-react';
import { useState } from 'react';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Spinner } from '@/components/ui/spinner';
import { useTranslations } from '@/hooks/use-translations';
import { preview as previewRoute } from '@/routes/imports';

type Change = 'created' | 'updated' | 'skipped' | 'rejected';

type Preview = {
    counts: Record<Change, number>;
    rows: {
        key: string;
        change: Exclude<Change, 'skipped'>;
        before?: string | null;
        after?: string;
        reason?: string;
    }[];
};

const LABELS: Record<Change, string> = {
    created: 'New keys',
    updated: 'Changed texts',
    skipped: 'Unchanged',
    rejected: 'Rejected',
};

function xsrfToken(): string {
    const match = document.cookie.match(/(?:^|; )XSRF-TOKEN=([^;]*)/);

    return match ? decodeURIComponent(match[1]) : '';
}

/**
 * "Preview changes" for the import form: sends the same fields to the preview endpoint, which saves nothing,
 * and lists what the import would create, change, and reject.
 */
export default function ImportPreview({
    teamSlug,
    projectSlug,
}: {
    teamSlug: string;
    projectSlug: string;
}) {
    const t = useTranslations();
    const [preview, setPreview] = useState<Preview | null>(null);
    const [error, setError] = useState<string | null>(null);
    const [loading, setLoading] = useState(false);

    const run = async (form: HTMLFormElement | null) => {
        if (!form?.reportValidity()) {
            return;
        }

        setLoading(true);
        setError(null);

        try {
            const response = await fetch(
                previewRoute.url([teamSlug, projectSlug]),
                {
                    method: 'POST',
                    body: new FormData(form),
                    headers: {
                        Accept: 'application/json',
                        'X-XSRF-TOKEN': xsrfToken(),
                    },
                },
            );
            const body = await response.json();

            if (!response.ok) {
                const errors = (body.errors ?? {}) as Record<string, string[]>;
                setPreview(null);
                setError(
                    Object.values(errors).flat()[0] ??
                        t('Could not preview this file.'),
                );

                return;
            }

            setPreview(body as Preview);
        } catch {
            setError(t('Could not preview this file.'));
        } finally {
            setLoading(false);
        }
    };

    return (
        <div className="grid gap-3">
            <div>
                <Button
                    type="button"
                    variant="outline"
                    disabled={loading}
                    onClick={(event) => run(event.currentTarget.form)}
                >
                    {loading ? <Spinner /> : <Eye />}
                    {t('Preview changes')}
                </Button>
            </div>
            {error && <p className="text-sm text-destructive">{error}</p>}
            {preview && (
                <div className="grid gap-3 rounded-xl border bg-card p-4 text-sm">
                    <div className="flex flex-wrap gap-2">
                        {(Object.keys(LABELS) as Change[]).map((change) => (
                            <Badge key={change} variant="secondary">
                                {t(LABELS[change])}: {preview.counts[change]}
                            </Badge>
                        ))}
                    </div>
                    {preview.rows.length === 0 ? (
                        <p className="text-muted-foreground">
                            {t('This file changes nothing.')}
                        </p>
                    ) : (
                        <ul className="max-h-80 divide-y overflow-y-auto">
                            {preview.rows.map((row) => (
                                <li key={row.key} className="grid gap-0.5 py-2">
                                    <p className="flex items-center gap-2">
                                        <span className="font-mono text-xs break-all">
                                            {row.key}
                                        </span>
                                        <span
                                            className={
                                                row.change === 'rejected'
                                                    ? 'text-xs text-destructive'
                                                    : 'text-xs text-muted-foreground'
                                            }
                                        >
                                            {t(LABELS[row.change])}
                                        </span>
                                    </p>
                                    {row.reason ? (
                                        <p className="text-xs text-destructive">
                                            {row.reason}
                                        </p>
                                    ) : (
                                        <p className="break-words">
                                            {row.before && (
                                                <>
                                                    <span className="text-muted-foreground line-through">
                                                        {row.before}
                                                    </span>
                                                    {' → '}
                                                </>
                                            )}
                                            {row.after}
                                        </p>
                                    )}
                                </li>
                            ))}
                        </ul>
                    )}
                    {preview.rows.length >= 200 && (
                        <p className="text-xs text-muted-foreground">
                            {t('Showing the first 200 changes.')}
                        </p>
                    )}
                </div>
            )}
        </div>
    );
}
