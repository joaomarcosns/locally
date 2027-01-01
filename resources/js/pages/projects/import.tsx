import { Form, Head, usePage, usePoll } from '@inertiajs/react';
import { Download, FileUp } from 'lucide-react';
import { useEffect, useState } from 'react';
import Heading from '@/components/heading';
import ImportPreview from '@/components/import-preview';
import InputError from '@/components/input-error';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { Spinner } from '@/components/ui/spinner';
import { useTranslations } from '@/hooks/use-translations';
import { localeName } from '@/lib/locales';
import { store } from '@/routes/imports';
import { exportMethod, importMethod, index, show } from '@/routes/projects';
import type { ImportRecord, Project } from '@/types';

type Props = {
    project: Project;
    imports: ImportRecord[];
    formats: string[];
    canImport: boolean;
};

const FORMAT_LABELS: Record<string, string> = {
    json: 'JSON',
    'json-flat': 'JSON (flat keys)',
    'android-xml': 'Android XML',
    'apple-strings': 'Apple .strings',
    xliff: 'XLIFF 1.2',
    arb: 'Flutter ARB',
    po: 'gettext PO',
};

/** The format a file most likely has, from its name. */
function guessFormat(name: string): string | null {
    const extension = name.split('.').pop()?.toLowerCase();

    return (
        {
            json: 'json',
            xml: 'android-xml',
            strings: 'apple-strings',
            xlf: 'xliff',
            xliff: 'xliff',
            arb: 'arb',
            po: 'po',
        }[extension ?? ''] ?? null
    );
}

export default function ProjectImport({
    project,
    imports,
    formats,
    canImport,
}: Props) {
    const t = useTranslations();
    const page = usePage();
    const teamSlug = page.props.currentTeam!.slug;
    const interfaceLocale = page.props.locale;
    const [format, setFormat] = useState('json');
    const [locale, setLocale] = useState(project.base_locale);
    const [mode, setMode] = useState('add_missing');
    const [exportFormat, setExportFormat] = useState('json');
    const working = imports.some(
        (item) => item.status === 'queued' || item.status === 'running',
    );

    // Imports run in the background; refresh the list until they finish.
    const { start, stop } = usePoll(
        2000,
        { only: ['imports'] },
        { autoStart: false },
    );

    useEffect(() => {
        if (working) {
            start();

            return stop;
        }
    }, [working, start, stop]);

    return (
        <>
            <Head title={t('Import and export')} />

            <div className="mx-auto w-full max-w-[1080px] px-5 py-8 lg:px-10 lg:py-12">
                <header className="space-y-1.5">
                    <p className="font-mono text-[11px] font-medium tracking-[0.08em] text-brand uppercase">
                        {project.slug}
                    </p>
                    <h1 className="font-display text-[30px] leading-[36px] font-semibold tracking-[-0.025em] lg:text-[34px] lg:leading-[40px]">
                        {t('Import and export')}
                    </h1>
                    <p className="text-sm text-muted-foreground">
                        {t(
                            'Bring in the translation files you already have, or download this project’s translations.',
                        )}
                    </p>
                </header>

                <div className="mt-10 max-w-2xl space-y-12">
                    <section className="space-y-6">
                        <Heading
                            variant="small"
                            title={t('Import a file')}
                            description={
                                canImport
                                    ? t(
                                          'New keys are created. Existing texts are kept unless you choose to replace them.',
                                      )
                                    : t(
                                          'Only team owners and admins can import files.',
                                      )
                            }
                        />

                        {canImport && (
                            <Form
                                {...store.form([teamSlug, project.slug])}
                                resetOnSuccess
                                options={{ preserveScroll: true }}
                                className="space-y-5"
                            >
                                {({ errors, processing }) => (
                                    <>
                                        <div className="grid gap-2">
                                            <Label htmlFor="file">
                                                {t('File')}
                                            </Label>
                                            <Input
                                                id="file"
                                                name="file"
                                                type="file"
                                                required
                                                accept=".json,.xml,.strings,.xlf,.xliff"
                                                onChange={(event) => {
                                                    const guessed = guessFormat(
                                                        event.target.files?.[0]
                                                            ?.name ?? '',
                                                    );

                                                    if (guessed) {
                                                        setFormat(guessed);
                                                    }
                                                }}
                                            />
                                            <InputError message={errors.file} />
                                        </div>

                                        <div className="grid gap-5 sm:grid-cols-2">
                                            <div className="grid gap-2">
                                                <Label htmlFor="format">
                                                    {t('Format')}
                                                </Label>
                                                <Select
                                                    name="format"
                                                    value={format}
                                                    onValueChange={setFormat}
                                                >
                                                    <SelectTrigger
                                                        id="format"
                                                        className="w-full"
                                                    >
                                                        <SelectValue />
                                                    </SelectTrigger>
                                                    <SelectContent>
                                                        {formats.map((item) => (
                                                            <SelectItem
                                                                key={item}
                                                                value={item}
                                                            >
                                                                {t(
                                                                    FORMAT_LABELS[
                                                                        item
                                                                    ] ?? item,
                                                                )}
                                                            </SelectItem>
                                                        ))}
                                                    </SelectContent>
                                                </Select>
                                                <InputError
                                                    message={errors.format}
                                                />
                                            </div>

                                            <div className="grid gap-2">
                                                <Label htmlFor="locale">
                                                    {t('Language of the file')}
                                                </Label>
                                                <Select
                                                    name="locale"
                                                    value={locale}
                                                    onValueChange={setLocale}
                                                >
                                                    <SelectTrigger
                                                        id="locale"
                                                        className="w-full"
                                                    >
                                                        <SelectValue />
                                                    </SelectTrigger>
                                                    <SelectContent>
                                                        {project.locales.map(
                                                            (item) => (
                                                                <SelectItem
                                                                    key={item}
                                                                    value={item}
                                                                >
                                                                    {localeName(
                                                                        item,
                                                                        interfaceLocale,
                                                                    )}{' '}
                                                                    <span className="font-mono text-xs text-muted-foreground">
                                                                        {item}
                                                                    </span>
                                                                </SelectItem>
                                                            ),
                                                        )}
                                                    </SelectContent>
                                                </Select>
                                                <InputError
                                                    message={errors.locale}
                                                />
                                            </div>
                                        </div>

                                        <div className="grid gap-2">
                                            <Label htmlFor="namespace">
                                                {t('Namespace')}{' '}
                                                <span className="font-normal text-muted-foreground">
                                                    {t('(optional)')}
                                                </span>
                                            </Label>
                                            <Input
                                                id="namespace"
                                                name="namespace"
                                                placeholder="common"
                                                className="font-mono"
                                            />
                                            <p className="text-xs text-muted-foreground">
                                                {t(
                                                    'Put every key of the file in this namespace, as for an app’s own en.json. Leave it empty when the top level of the file names the namespaces, as in files exported from Locally.',
                                                )}
                                            </p>
                                            <InputError
                                                message={errors.namespace}
                                            />
                                        </div>

                                        <div className="grid gap-2">
                                            <Label htmlFor="mode">
                                                {t('Existing texts')}
                                            </Label>
                                            <Select
                                                name="mode"
                                                value={mode}
                                                onValueChange={setMode}
                                            >
                                                <SelectTrigger
                                                    id="mode"
                                                    className="w-full"
                                                >
                                                    <SelectValue />
                                                </SelectTrigger>
                                                <SelectContent>
                                                    <SelectItem value="add_missing">
                                                        {t(
                                                            'Keep them; only add what is missing',
                                                        )}
                                                    </SelectItem>
                                                    <SelectItem value="overwrite">
                                                        {t(
                                                            'Replace them with the file’s texts',
                                                        )}
                                                    </SelectItem>
                                                </SelectContent>
                                            </Select>
                                            <InputError message={errors.mode} />
                                        </div>

                                        <ImportPreview
                                            teamSlug={teamSlug}
                                            projectSlug={project.slug}
                                            error={errors.resolutions}
                                        />

                                        <Button disabled={processing}>
                                            {processing ? (
                                                <Spinner />
                                            ) : (
                                                <FileUp />
                                            )}
                                            {t('Import')}
                                        </Button>
                                    </>
                                )}
                            </Form>
                        )}
                    </section>

                    {imports.length > 0 && (
                        <section className="space-y-4 border-t border-border/70 pt-12">
                            <Heading
                                variant="small"
                                title={t('Recent imports')}
                            />
                            <ul className="divide-y rounded-xl border bg-card">
                                {imports.map((item) => (
                                    <ImportItem key={item.id} item={item} />
                                ))}
                            </ul>
                        </section>
                    )}

                    <section className="space-y-6 border-t border-border/70 pt-12">
                        <Heading
                            variant="small"
                            title={t('Export')}
                            description={t(
                                'Download approved translations, with the base text where a translation is missing.',
                            )}
                        />
                        <div className="grid max-w-xs gap-2">
                            <Label htmlFor="export-format">{t('Format')}</Label>
                            <Select
                                value={exportFormat}
                                onValueChange={setExportFormat}
                            >
                                <SelectTrigger
                                    id="export-format"
                                    className="w-full"
                                >
                                    <SelectValue />
                                </SelectTrigger>
                                <SelectContent>
                                    {formats.map((item) => (
                                        <SelectItem key={item} value={item}>
                                            {t(FORMAT_LABELS[item] ?? item)}
                                        </SelectItem>
                                    ))}
                                </SelectContent>
                            </Select>
                        </div>
                        <ul className="divide-y rounded-xl border bg-card">
                            {project.locales.map((item) => (
                                <li
                                    key={item}
                                    className="flex items-center justify-between gap-4 px-4 py-3 text-sm"
                                >
                                    <span>
                                        {localeName(item, interfaceLocale)}{' '}
                                        <span className="font-mono text-xs text-muted-foreground">
                                            {item}
                                        </span>
                                    </span>
                                    <Button variant="outline" size="sm" asChild>
                                        <a
                                            href={
                                                exportMethod(
                                                    [
                                                        teamSlug,
                                                        project.slug,
                                                        item,
                                                    ],
                                                    {
                                                        query: {
                                                            format: exportFormat,
                                                        },
                                                    },
                                                ).url
                                            }
                                        >
                                            <Download />
                                            {t('Download')}
                                        </a>
                                    </Button>
                                </li>
                            ))}
                        </ul>
                    </section>
                </div>
            </div>
        </>
    );
}

function ImportItem({ item }: { item: ImportRecord }) {
    const t = useTranslations();
    const statusLabel = {
        queued: t('Queued'),
        running: t('Running'),
        completed: t('Done'),
        failed: t('Failed'),
    }[item.status];

    return (
        <li className="space-y-2 px-4 py-3 text-sm">
            <div className="flex flex-wrap items-center justify-between gap-2">
                <span className="font-medium">
                    {item.file_name}{' '}
                    <span className="font-mono text-xs text-muted-foreground">
                        {item.locale}
                    </span>
                </span>
                <Badge
                    variant={
                        item.status === 'failed' ? 'destructive' : 'secondary'
                    }
                >
                    {statusLabel}
                </Badge>
            </div>
            {item.counts && (
                <p className="text-muted-foreground">
                    {t(
                        ':created created, :updated updated, :skipped kept, :rejected rejected',
                        item.counts,
                    )}
                </p>
            )}
            {item.error && <p className="text-destructive">{item.error}</p>}
            {item.rejected_rows.length > 0 && (
                <details className="text-xs text-muted-foreground">
                    <summary className="cursor-pointer">
                        {t('Rejected keys')}
                    </summary>
                    <ul className="mt-2 space-y-1">
                        {item.rejected_rows.map((row) => (
                            <li key={row.key}>
                                <span className="font-mono">{row.key}</span>
                                {' — '}
                                {row.reason}
                            </li>
                        ))}
                    </ul>
                </details>
            )}
        </li>
    );
}

ProjectImport.layout = (props: {
    currentTeam?: { slug: string } | null;
    project: Project;
}) => ({
    breadcrumbs: [
        {
            title: 'Projects',
            href: props.currentTeam ? index(props.currentTeam.slug) : '/',
        },
        {
            title: props.project.name,
            href: props.currentTeam
                ? show([props.currentTeam.slug, props.project.slug])
                : '/',
        },
        {
            title: 'Import and export',
            href: props.currentTeam
                ? importMethod([props.currentTeam.slug, props.project.slug])
                : '/',
        },
    ],
});
