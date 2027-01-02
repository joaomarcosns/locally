import { Head, Link, router, usePage } from '@inertiajs/react';
import { Bot, History, RotateCcw, User } from 'lucide-react';
import { Fragment } from 'react';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { useTranslations } from '@/hooks/use-translations';
import { localeName } from '@/lib/locales';
import { restore } from '@/routes/keys';
import { activity, index, show } from '@/routes/projects';
import { activity as teamActivity } from '@/routes/team';
import type { ActivityEvent, Project } from '@/types';

type Filters = {
    action: string | null;
    locale: string | null;
    actor: string | null;
    since: string | null;
    until: string | null;
    project?: string | null;
};

/** The team-wide feed passes no project, and instead the team's projects and languages. */
type Props = {
    project: Project | null;
    projects?: { id: string; name: string }[];
    locales?: string[];
    events: {
        data: ActivityEvent[];
        total: number;
        prev_page_url: string | null;
        next_page_url: string | null;
    };
    filters: Filters;
    actions: string[];
    actors: string[];
    canRestoreKeys: boolean;
};

const ALL = '__all';

/** What each action did, as the end of "<actor> …". */
const ACTION_LABELS: Record<string, string> = {
    'translation.updated': 'changed a translation',
    'translation.state_changed': 'changed a translation’s state',
    'key.created': 'added a key',
    'key.updated': 'changed a key',
    'key.deleted': 'deleted a key',
    'key.restored': 'restored a key',
    'key.merged': 'merged a key into main',
    'branch.deleted': 'deleted a branch of',
    'key.screenshot_added': 'added a screenshot',
    'key.screenshot_removed': 'removed a screenshot',
    'key.comment_added': 'commented on a key',
    'key.comment_removed': 'removed a comment',
    'import.completed': 'imported a file',
    'project.created': 'created the project',
    'project.updated': 'changed the project settings',
    'project.locale_added': 'added a language',
    'project.locale_removed': 'removed a language',
    'project.locale_access_changed': 'changed the languages of',
    'project.delivery_changed': 'changed the delivery link of',
    'project.fallbacks_changed': 'changed the fallback languages of',
    'release.created': 'froze version',
    'release.deleted': 'deleted version',
    'translation.ai_batch_completed': 'translated missing texts with AI in',
    'glossary.term_added': 'added the glossary term',
    'glossary.term_updated': 'changed the glossary term',
    'glossary.term_removed': 'removed the glossary term',
    'api_token.created': 'created an API token',
    'api_token.revoked': 'revoked an API token',
    'webhook.created': 'added a webhook',
    'webhook.deleted': 'deleted a webhook',
    'github.connected': 'connected the GitHub repository',
    'github.disconnected': 'disconnected the GitHub repository',
    'github.revoked': 'lost access to the GitHub repository',
    'github.pull_request_opened': 'opened a GitHub pull request for',
    'github.pull_request_updated': 'updated the GitHub pull request for',
    'invitation.created': 'invited',
    'invitation.accepted': 'accepted the invitation of',
    'invitation.cancelled': 'cancelled the invitation of',
    'member.role_changed': 'changed a member’s role in',
    'member.removed': 'removed a member from',
    'team.updated': 'renamed the team',
    'team.deleted': 'deleted the team',
    'ai_provider.saved': 'saved the AI provider',
    'ai_provider.removed': 'removed the AI provider',
};

function text(value: unknown): string {
    if (value === null || value === undefined || value === '') {
        return '—';
    }

    return typeof value === 'string' ? value : JSON.stringify(value);
}

export default function ProjectActivity({
    project,
    projects,
    locales,
    events,
    filters,
    actions,
    actors,
    canRestoreKeys,
}: Props) {
    const t = useTranslations();
    const page = usePage();
    const team = page.props.currentTeam!;
    const teamSlug = team.slug;
    const projectNames = Object.fromEntries(
        (projects ?? []).map((item) => [item.id, item.name]),
    );
    const interfaceLocale = page.props.locale;

    const filter = (changes: Partial<Filters>) =>
        router.get(
            project
                ? activity([teamSlug, project.slug]).url
                : teamActivity(teamSlug).url,
            Object.fromEntries(
                Object.entries({ ...filters, ...changes }).filter(
                    ([, value]) => value,
                ),
            ),
            { preserveScroll: true, preserveState: true },
        );

    const day = (iso: string) =>
        new Date(iso).toLocaleDateString(interfaceLocale, {
            dateStyle: 'full',
        });

    return (
        <>
            <Head title={t('Activity')} />

            <div className="mx-auto w-full max-w-[1080px] px-5 py-8 lg:px-10 lg:py-12">
                <header className="space-y-1.5">
                    <p className="font-mono text-[11px] font-medium tracking-[0.08em] text-brand uppercase">
                        {project ? project.slug : team.name}
                    </p>
                    <h1 className="font-display text-[30px] leading-[36px] font-semibold tracking-[-0.025em] lg:text-[34px] lg:leading-[40px]">
                        {t('Activity')}
                    </h1>
                    <p className="text-sm text-muted-foreground">
                        {project
                            ? t(
                                  'Every change to this project, from people, API tokens, and imports. Nothing here can be edited or deleted.',
                              )
                            : t(
                                  'Every change in this team and its projects, including removed ones. Nothing here can be edited or deleted.',
                              )}
                    </p>
                </header>

                <div className="mt-8 flex flex-wrap items-end gap-3">
                    {projects && (
                        <FilterSelect
                            label={t('Project')}
                            value={filters.project ?? null}
                            onChange={(value) => filter({ project: value })}
                            options={projects.map((item) => ({
                                value: item.id,
                                label: item.name,
                            }))}
                        />
                    )}
                    <FilterSelect
                        label={t('What')}
                        value={filters.action}
                        onChange={(action) => filter({ action })}
                        options={actions.map((action) => ({
                            value: action,
                            label: t(ACTION_LABELS[action] ?? action),
                        }))}
                    />
                    <FilterSelect
                        label={t('Who')}
                        value={filters.actor}
                        onChange={(actor) => filter({ actor })}
                        options={actors.map((actor) => ({
                            value: actor,
                            label: actor,
                        }))}
                    />
                    <FilterSelect
                        label={t('Language')}
                        value={filters.locale}
                        onChange={(locale) => filter({ locale })}
                        options={(project?.locales ?? locales ?? []).map(
                            (locale) => ({
                                value: locale,
                                label: localeName(locale, interfaceLocale),
                            }),
                        )}
                    />
                    <label className="grid gap-1.5 text-xs text-muted-foreground">
                        {t('From')}
                        <Input
                            type="date"
                            className="w-40"
                            value={filters.since ?? ''}
                            onChange={(event) =>
                                filter({ since: event.target.value || null })
                            }
                        />
                    </label>
                    <label className="grid gap-1.5 text-xs text-muted-foreground">
                        {t('To')}
                        <Input
                            type="date"
                            className="w-40"
                            value={filters.until ?? ''}
                            onChange={(event) =>
                                filter({ until: event.target.value || null })
                            }
                        />
                    </label>
                </div>

                {events.data.length === 0 ? (
                    <div className="mt-8 rounded-xl border bg-card px-5 py-10 text-center text-sm text-muted-foreground">
                        {t('No activity matches these filters.')}
                    </div>
                ) : (
                    <ol className="mt-8 space-y-2">
                        {events.data.map((event, position) => {
                            const previous = events.data[position - 1];
                            const newDay =
                                !previous ||
                                day(previous.occurred_at) !==
                                    day(event.occurred_at);

                            return (
                                <Fragment key={event.id}>
                                    {newDay && (
                                        <li className="pt-4 pb-1 font-mono text-[11px] font-medium tracking-[0.08em] text-muted-foreground uppercase first:pt-0">
                                            {day(event.occurred_at)}
                                        </li>
                                    )}
                                    <ActivityItem
                                        event={event}
                                        place={
                                            project
                                                ? undefined
                                                : event.project_id
                                                  ? (projectNames[
                                                        event.project_id
                                                    ] ?? event.project_id)
                                                  : t('Team activity')
                                        }
                                        onRestore={
                                            project &&
                                            canRestoreKeys &&
                                            event.action === 'key.deleted'
                                                ? () =>
                                                      router.post(
                                                          restore.url([
                                                              teamSlug,
                                                              project.slug,
                                                              event.id,
                                                          ]),
                                                          {},
                                                          {
                                                              preserveScroll: true,
                                                          },
                                                      )
                                                : undefined
                                        }
                                    />
                                </Fragment>
                            );
                        })}
                    </ol>
                )}

                {(events.prev_page_url || events.next_page_url) && (
                    <div className="mt-6 flex justify-end gap-2">
                        {events.prev_page_url && (
                            <Button variant="outline" size="sm" asChild>
                                <Link
                                    href={events.prev_page_url}
                                    preserveScroll
                                >
                                    {t('Newer')}
                                </Link>
                            </Button>
                        )}
                        {events.next_page_url && (
                            <Button variant="outline" size="sm" asChild>
                                <Link
                                    href={events.next_page_url}
                                    preserveScroll
                                >
                                    {t('Older')}
                                </Link>
                            </Button>
                        )}
                    </div>
                )}
            </div>
        </>
    );
}

function FilterSelect({
    label,
    value,
    onChange,
    options,
}: {
    label: string;
    value: string | null;
    onChange: (value: string | null) => void;
    options: { value: string; label: string }[];
}) {
    const t = useTranslations();

    return (
        <label className="grid gap-1.5 text-xs text-muted-foreground">
            {label}
            <Select
                value={value ?? ALL}
                onValueChange={(next) => onChange(next === ALL ? null : next)}
            >
                <SelectTrigger className="w-52 text-foreground">
                    <SelectValue />
                </SelectTrigger>
                <SelectContent>
                    <SelectItem value={ALL}>{t('All')}</SelectItem>
                    {options.map((option) => (
                        <SelectItem key={option.value} value={option.value}>
                            {option.label}
                        </SelectItem>
                    ))}
                </SelectContent>
            </Select>
        </label>
    );
}

function ActivityItem({
    event,
    place,
    onRestore,
}: {
    event: ActivityEvent;
    /** In the team-wide feed: the event's project, or "Team activity". */
    place?: string;
    onRestore?: () => void;
}) {
    const t = useTranslations();
    const { locale: interfaceLocale } = usePage().props;
    const ActorIcon =
        event.actor.type === 'user'
            ? User
            : event.actor.type === 'api_token'
              ? Bot
              : History;
    const changes = Object.entries(event.changes);

    return (
        <li className="rounded-xl border bg-card px-4 py-3 text-sm">
            <div className="flex flex-wrap items-center gap-x-2 gap-y-1">
                {place && (
                    <Badge variant="outline" className="max-w-48 truncate">
                        {place}
                    </Badge>
                )}
                <ActorIcon className="size-4 text-muted-foreground" />
                <span className="font-medium">{event.actor.display}</span>
                <span className="text-muted-foreground">
                    {t(ACTION_LABELS[event.action] ?? event.action)}
                </span>
                <span className="font-mono text-xs">{event.subject.label}</span>
                {event.subject.locale && (
                    <Badge variant="secondary" className="font-mono">
                        {event.subject.locale}
                    </Badge>
                )}
                <span className="ml-auto text-xs text-muted-foreground tabular-nums">
                    {new Date(event.occurred_at).toLocaleTimeString(
                        interfaceLocale,
                        { timeStyle: 'short' },
                    )}
                    {event.channel === 'api' && ` · ${t('API')}`}
                </span>
            </div>
            {changes.length > 0 && (
                <dl className="mt-2 grid gap-1 text-xs">
                    {changes.map(([field, change]) => (
                        <div
                            key={field}
                            className="grid grid-cols-[7rem_1fr] gap-2"
                        >
                            <dt className="font-mono text-muted-foreground">
                                {field}
                            </dt>
                            <dd className="min-w-0 break-words">
                                {change.before !== null &&
                                change.before !== undefined ? (
                                    <>
                                        <span className="text-muted-foreground line-through">
                                            {text(change.before)}
                                        </span>
                                        {' → '}
                                    </>
                                ) : null}
                                <span>{text(change.after)}</span>
                            </dd>
                        </div>
                    ))}
                </dl>
            )}
            {onRestore && (
                <Button
                    variant="outline"
                    size="sm"
                    className="mt-2 h-7"
                    onClick={onRestore}
                >
                    <RotateCcw />
                    {t('Restore this key')}
                </Button>
            )}
        </li>
    );
}

ProjectActivity.layout = (props: {
    currentTeam?: { slug: string } | null;
    project: Project | null;
}) => ({
    breadcrumbs: !props.project
        ? [
              {
                  title: 'Team activity',
                  href: props.currentTeam
                      ? teamActivity(props.currentTeam.slug)
                      : '/',
              },
          ]
        : [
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
                  title: 'Activity',
                  href: props.currentTeam
                      ? activity([props.currentTeam.slug, props.project.slug])
                      : '/',
              },
          ],
});
