import { router, usePage } from '@inertiajs/react';
import { MessageSquare, Trash2 } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';
import { toast } from 'sonner';
import { Button } from '@/components/ui/button';
import { Spinner } from '@/components/ui/spinner';
import { useTranslations } from '@/hooks/use-translations';
import { destroy, index, store } from '@/routes/keys/comments';

type Comment = {
    id: string;
    author: string;
    body: string;
    created_at: string;
    can_remove: boolean;
};

type Member = { id: string; name: string };

type Props = {
    teamSlug: string;
    projectSlug: string;
    keyId: string;
};

/**
 * Questions and answers about a key. Typing @ lists teammates by name; the ones picked get an e-mail.
 */
export default function KeyComments({ teamSlug, projectSlug, keyId }: Props) {
    const t = useTranslations();
    const { locale } = usePage().props;
    const textarea = useRef<HTMLTextAreaElement>(null);
    const [comments, setComments] = useState<Comment[] | null>(null);
    const [members, setMembers] = useState<Member[]>([]);
    const [body, setBody] = useState('');
    const [mentions, setMentions] = useState<string[]>([]);
    const [query, setQuery] = useState<string | null>(null);
    const [busy, setBusy] = useState(false);
    const [reload, setReload] = useState(0);

    useEffect(() => {
        const controller = new AbortController();

        fetch(index.url([teamSlug, projectSlug, keyId]), {
            headers: { Accept: 'application/json' },
            signal: controller.signal,
        })
            .then((response) => {
                if (!response.ok) {
                    throw new Error(String(response.status));
                }

                return response.json();
            })
            .then((data: { comments: Comment[]; members: Member[] }) => {
                setComments(data.comments);
                setMembers(data.members);
            })
            .catch((error: unknown) => {
                if (!controller.signal.aborted) {
                    console.error(error);
                    setComments([]);
                }
            });

        return () => controller.abort();
    }, [teamSlug, projectSlug, keyId, reload]);

    // The @word being typed right before the cursor, if any.
    const track = (value: string, caret: number) => {
        const match = /(?:^|\s)@([^\s@]*)$/.exec(value.slice(0, caret));
        setQuery(match ? match[1] : null);
    };

    const suggestions =
        query === null
            ? []
            : members
                  .filter((member) =>
                      member.name.toLowerCase().includes(query.toLowerCase()),
                  )
                  .slice(0, 5);

    const pick = (member: Member) => {
        const caret = textarea.current?.selectionStart ?? body.length;
        const before = body
            .slice(0, caret)
            .replace(/@[^\s@]*$/, `@${member.name} `);
        setBody(before + body.slice(caret));
        setMentions((ids) => [...new Set([...ids, member.id])]);
        setQuery(null);
        textarea.current?.focus();
    };

    const send = () => {
        if (body.trim() === '') {
            return;
        }

        setBusy(true);
        router.post(
            store.url([teamSlug, projectSlug, keyId]),
            { body, mentions },
            {
                preserveScroll: true,
                preserveState: true,
                onSuccess: () => {
                    setBody('');
                    setMentions([]);
                    setReload((count) => count + 1);
                },
                onError: (errors) =>
                    toast.error(
                        errors.body ?? t('Could not save the comment.'),
                    ),
                onFinish: () => setBusy(false),
            },
        );
    };

    const remove = (comment: Comment) => {
        setBusy(true);
        router.delete(destroy.url([teamSlug, projectSlug, keyId, comment.id]), {
            preserveScroll: true,
            preserveState: true,
            onSuccess: () => setReload((count) => count + 1),
            onFinish: () => setBusy(false),
        });
    };

    return (
        <section className="border-b p-4">
            <h3 className="mb-3 flex items-center gap-2 text-sm font-medium">
                <MessageSquare className="size-4" />
                {t('Comments')}
            </h3>

            {comments === null ? (
                <Spinner />
            ) : (
                comments.length > 0 && (
                    <ol className="mb-3 space-y-3">
                        {comments.map((comment) => (
                            <li key={comment.id} className="group text-sm">
                                <div className="flex items-center gap-2 text-xs text-muted-foreground">
                                    <span className="font-medium text-foreground">
                                        {comment.author}
                                    </span>
                                    <time dateTime={comment.created_at}>
                                        {new Date(
                                            comment.created_at,
                                        ).toLocaleString(locale)}
                                    </time>
                                    {comment.can_remove && (
                                        <Button
                                            variant="ghost"
                                            size="icon"
                                            disabled={busy}
                                            aria-label={t('Remove comment')}
                                            onClick={() => remove(comment)}
                                            className="ml-auto size-6 opacity-0 group-hover:opacity-100 focus-visible:opacity-100"
                                        >
                                            <Trash2 className="size-3.5" />
                                        </Button>
                                    )}
                                </div>
                                <p className="mt-0.5 break-words whitespace-pre-wrap">
                                    {comment.body}
                                </p>
                            </li>
                        ))}
                    </ol>
                )
            )}

            <div className="relative grid gap-2">
                <textarea
                    ref={textarea}
                    value={body}
                    rows={2}
                    maxLength={2000}
                    aria-label={t('Comment')}
                    placeholder={t(
                        'Ask or answer something. Type @ to mention someone.',
                    )}
                    onChange={(event) => {
                        setBody(event.target.value);
                        track(event.target.value, event.target.selectionStart);
                    }}
                    onKeyDown={(event) => {
                        if (
                            event.key === 'Enter' &&
                            (event.metaKey || event.ctrlKey)
                        ) {
                            event.preventDefault();
                            send();
                        } else if (event.key === 'Escape') {
                            setQuery(null);
                        }
                    }}
                    className="w-full rounded-md border bg-card px-3 py-2 text-sm"
                />
                {suggestions.length > 0 && (
                    <ul
                        role="listbox"
                        aria-label={t('People to mention')}
                        className="absolute top-full left-0 z-10 mt-1 w-56 rounded-md border bg-popover p-1 shadow-md"
                    >
                        {suggestions.map((member) => (
                            <li
                                key={member.id}
                                role="option"
                                aria-selected={false}
                            >
                                <button
                                    type="button"
                                    onMouseDown={(event) =>
                                        event.preventDefault()
                                    }
                                    onClick={() => pick(member)}
                                    className="w-full rounded-sm px-2 py-1 text-left text-sm hover:bg-accent"
                                >
                                    {member.name}
                                </button>
                            </li>
                        ))}
                    </ul>
                )}
                <div className="flex justify-end">
                    <Button
                        size="sm"
                        variant="outline"
                        disabled={busy || body.trim() === ''}
                        onClick={send}
                    >
                        {busy && <Spinner />}
                        {t('Comment')}
                    </Button>
                </div>
            </div>
        </section>
    );
}
