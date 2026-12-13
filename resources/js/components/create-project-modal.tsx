import { Form, usePage } from '@inertiajs/react';
import type { PropsWithChildren } from 'react';
import { useState } from 'react';
import InputError from '@/components/input-error';
import LocalePicker from '@/components/locale-picker';
import { Button } from '@/components/ui/button';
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
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { useTranslations } from '@/hooks/use-translations';
import { COMMON_LOCALES, localeName } from '@/lib/locales';
import { store } from '@/routes/projects';

export default function CreateProjectModal({
    teamSlug,
    children,
}: PropsWithChildren<{ teamSlug: string }>) {
    const t = useTranslations();
    const { locale } = usePage().props;
    const [open, setOpen] = useState(false);
    const [base, setBase] = useState('en');
    const [targets, setTargets] = useState<string[]>([]);

    return (
        <Dialog
            open={open}
            onOpenChange={(next) => {
                setOpen(next);
                setTargets([]);
                setBase('en');
            }}
        >
            <DialogTrigger asChild>{children}</DialogTrigger>
            <DialogContent className="sm:max-w-lg">
                <Form
                    {...store.form(teamSlug)}
                    className="space-y-6"
                    onSuccess={() => setOpen(false)}
                >
                    {({ errors, processing }) => (
                        <>
                            <DialogHeader>
                                <DialogTitle>{t('New project')}</DialogTitle>
                                <DialogDescription>
                                    {t(
                                        'A project holds the keys and translations of one app or website.',
                                    )}
                                </DialogDescription>
                            </DialogHeader>

                            <div className="grid gap-2">
                                <Label htmlFor="project-name">
                                    {t('Name')}
                                </Label>
                                <Input
                                    id="project-name"
                                    name="name"
                                    placeholder={t('Checkout app')}
                                    required
                                    autoFocus
                                />
                                <InputError message={errors.name} />
                            </div>

                            <div className="grid gap-2">
                                <Label htmlFor="base-locale">
                                    {t('Base language')}
                                </Label>
                                <select
                                    id="base-locale"
                                    name="base_locale"
                                    value={base}
                                    onChange={(event) => {
                                        setBase(event.target.value);
                                        setTargets(
                                            targets.filter(
                                                (tag) =>
                                                    tag !== event.target.value,
                                            ),
                                        );
                                    }}
                                    className="h-9 rounded-md border bg-card px-3 text-sm"
                                >
                                    {COMMON_LOCALES.map((tag) => (
                                        <option key={tag} value={tag}>
                                            {localeName(tag, locale)} ({tag})
                                        </option>
                                    ))}
                                </select>
                                <p className="text-xs text-muted-foreground">
                                    {t(
                                        'The language your developers write keys in. Other languages are translated from it.',
                                    )}
                                </p>
                                <InputError message={errors.base_locale} />
                            </div>

                            <div className="grid gap-2">
                                <Label>
                                    {t('Languages to translate into')}
                                </Label>
                                <LocalePicker
                                    name="locales"
                                    value={targets}
                                    onChange={(next) =>
                                        setTargets(
                                            next.filter((tag) => tag !== base),
                                        )
                                    }
                                />
                                <InputError
                                    message={
                                        errors.locales ??
                                        Object.entries(errors).find(([field]) =>
                                            field.startsWith('locales.'),
                                        )?.[1]
                                    }
                                />
                            </div>

                            <DialogFooter className="gap-2">
                                <DialogClose asChild>
                                    <Button type="button" variant="secondary">
                                        {t('Cancel')}
                                    </Button>
                                </DialogClose>
                                <Button type="submit" disabled={processing}>
                                    {processing && <Spinner />}
                                    {t('Create project')}
                                </Button>
                            </DialogFooter>
                        </>
                    )}
                </Form>
            </DialogContent>
        </Dialog>
    );
}
