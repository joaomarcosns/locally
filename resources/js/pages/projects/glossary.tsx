import { Form, Head, router, usePage } from '@inertiajs/react';
import { Plus } from 'lucide-react';
import { useState } from 'react';
import Heading from '@/components/heading';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { useTranslations } from '@/hooks/use-translations';
import { localeName } from '@/lib/locales';
import { destroy, store, update } from '@/routes/glossary';
import { glossary, index, show } from '@/routes/projects';
import type { Project } from '@/types';

type Term = {
    id: string;
    term: string;
    translations: Record<string, string>;
    note: string | null;
    version: number;
};

type Props = {
    project: Project;
    terms: Term[];
    canUpdate: boolean;
};

/** The term, one field per target language, and the note: shared by "New term" and each term's edit form. */
function TermFields({
    project,
    targets,
    term,
    error,
}: {
    project: Project;
    targets: string[];
    term?: Term;
    error?: string;
}) {
    const t = useTranslations();
    const interfaceLocale = usePage().props.locale;
    const prefix = term?.id ?? 'new';

    return (
        <>
            <div className="grid gap-2">
                <Label htmlFor={`${prefix}-term`}>
                    {t('Term')} ({project.base_locale})
                </Label>
                <Input
                    id={`${prefix}-term`}
                    name="term"
                    required
                    maxLength={200}
                    defaultValue={term?.term}
                />
                <InputError message={error} />
            </div>
            {targets.map((tag) => (
                <div key={tag} className="grid gap-2">
                    <Label htmlFor={`${prefix}-${tag}`}>
                        {localeName(tag, interfaceLocale)}{' '}
                        <span className="font-mono text-xs text-muted-foreground">
                            {tag}
                        </span>
                    </Label>
                    <Input
                        id={`${prefix}-${tag}`}
                        name={`translations[${tag}]`}
                        maxLength={200}
                        lang={tag}
                        defaultValue={term?.translations[tag]}
                    />
                </div>
            ))}
            <div className="grid gap-2">
                <Label htmlFor={`${prefix}-note`}>{t('Note')}</Label>
                <Input
                    id={`${prefix}-note`}
                    name="note"
                    maxLength={500}
                    defaultValue={term?.note ?? ''}
                    placeholder={t(
                        'Optional, e.g. "the product name, never translated"',
                    )}
                />
            </div>
        </>
    );
}

export default function ProjectGlossary({ project, terms, canUpdate }: Props) {
    const t = useTranslations();
    const teamSlug = usePage().props.currentTeam!.slug;
    const [editing, setEditing] = useState<string | null>(null);
    const targets = project.locales.filter(
        (tag) => tag !== project.base_locale,
    );

    return (
        <>
            <Head title={t('Glossary')} />

            <div className="mx-auto w-full max-w-[1080px] px-5 py-8 lg:px-10 lg:py-12">
                <header className="space-y-1.5">
                    <p className="font-mono text-[11px] font-medium tracking-[0.08em] text-brand uppercase">
                        {project.slug}
                    </p>
                    <h1 className="font-display text-[30px] leading-[36px] font-semibold tracking-[-0.025em] lg:text-[34px] lg:leading-[40px]">
                        {t('Glossary')}
                    </h1>
                    <p className="text-sm text-muted-foreground">
                        {t(
                            'Terms with an agreed translation. Translators see them next to each key, and AI translations follow them. Leave a language empty to keep the term as is.',
                        )}
                    </p>
                </header>

                <div className="mt-10 max-w-2xl space-y-12">
                    {canUpdate && (
                        <section className="space-y-6">
                            <Heading variant="small" title={t('New term')} />
                            <Form
                                {...store.form([teamSlug, project.slug])}
                                resetOnSuccess
                                options={{ preserveScroll: true }}
                                className="grid gap-4"
                            >
                                {({ errors, processing }) => (
                                    <>
                                        <TermFields
                                            project={project}
                                            targets={targets}
                                            error={errors.term}
                                        />
                                        <div>
                                            <Button disabled={processing}>
                                                {processing ? (
                                                    <Spinner />
                                                ) : (
                                                    <Plus />
                                                )}
                                                {t('Add term')}
                                            </Button>
                                        </div>
                                    </>
                                )}
                            </Form>
                        </section>
                    )}

                    <section className="space-y-4 border-t border-border/70 pt-12">
                        <Heading variant="small" title={t('Terms')} />
                        {terms.length === 0 ? (
                            <p className="text-sm text-muted-foreground">
                                {t('No terms yet.')}
                            </p>
                        ) : (
                            <ul className="divide-y rounded-xl border bg-card">
                                {terms.map((term) =>
                                    editing === term.id ? (
                                        <li key={term.id} className="p-4">
                                            <Form
                                                {...update.form([
                                                    teamSlug,
                                                    project.slug,
                                                    term.id,
                                                ])}
                                                options={{
                                                    preserveScroll: true,
                                                }}
                                                onSuccess={() =>
                                                    setEditing(null)
                                                }
                                                className="grid gap-4"
                                            >
                                                {({ errors, processing }) => (
                                                    <>
                                                        <input
                                                            type="hidden"
                                                            name="version"
                                                            value={term.version}
                                                        />
                                                        <TermFields
                                                            project={project}
                                                            targets={targets}
                                                            term={term}
                                                            error={errors.term}
                                                        />
                                                        <div className="flex gap-2">
                                                            <Button
                                                                size="sm"
                                                                disabled={
                                                                    processing
                                                                }
                                                            >
                                                                {processing && (
                                                                    <Spinner />
                                                                )}
                                                                {t('Save')}
                                                            </Button>
                                                            <Button
                                                                type="button"
                                                                size="sm"
                                                                variant="outline"
                                                                onClick={() =>
                                                                    setEditing(
                                                                        null,
                                                                    )
                                                                }
                                                            >
                                                                {t('Cancel')}
                                                            </Button>
                                                        </div>
                                                    </>
                                                )}
                                            </Form>
                                        </li>
                                    ) : (
                                        <li
                                            key={term.id}
                                            className="flex flex-wrap items-start justify-between gap-3 px-4 py-3 text-sm"
                                        >
                                            <div className="space-y-1">
                                                <p className="font-medium">
                                                    {term.term}
                                                </p>
                                                <p className="text-muted-foreground">
                                                    {targets
                                                        .map(
                                                            (tag) =>
                                                                `${tag}: ${term.translations[tag] ?? t('keep as is')}`,
                                                        )
                                                        .join(' · ')}
                                                </p>
                                                {term.note && (
                                                    <p className="text-xs text-muted-foreground">
                                                        {term.note}
                                                    </p>
                                                )}
                                            </div>
                                            {canUpdate && (
                                                <div className="flex gap-2">
                                                    <Button
                                                        variant="outline"
                                                        size="sm"
                                                        onClick={() =>
                                                            setEditing(term.id)
                                                        }
                                                    >
                                                        {t('Edit')}
                                                    </Button>
                                                    <Button
                                                        variant="outline"
                                                        size="sm"
                                                        onClick={() =>
                                                            confirm(
                                                                t(
                                                                    'Remove :term?',
                                                                    {
                                                                        term: term.term,
                                                                    },
                                                                ),
                                                            ) &&
                                                            router.delete(
                                                                destroy([
                                                                    teamSlug,
                                                                    project.slug,
                                                                    term.id,
                                                                ]),
                                                                {
                                                                    preserveScroll: true,
                                                                },
                                                            )
                                                        }
                                                    >
                                                        {t('Remove')}
                                                    </Button>
                                                </div>
                                            )}
                                        </li>
                                    ),
                                )}
                            </ul>
                        )}
                    </section>
                </div>
            </div>
        </>
    );
}

ProjectGlossary.layout = (props: {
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
            title: 'Glossary',
            href: props.currentTeam
                ? glossary([props.currentTeam.slug, props.project.slug])
                : '/',
        },
    ],
});
