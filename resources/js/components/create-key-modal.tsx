import { Form } from '@inertiajs/react';
import type { PropsWithChildren } from 'react';
import { useState } from 'react';
import InputError from '@/components/input-error';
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
import { store } from '@/routes/keys';

type Props = PropsWithChildren<{
    teamSlug: string;
    projectSlug: string;
    baseLocale: string;
}>;

export default function CreateKeyModal({
    teamSlug,
    projectSlug,
    baseLocale,
    children,
}: Props) {
    const t = useTranslations();
    const [open, setOpen] = useState(false);

    return (
        <Dialog open={open} onOpenChange={setOpen}>
            <DialogTrigger asChild>{children}</DialogTrigger>
            <DialogContent className="sm:max-w-lg">
                <Form
                    {...store.form([teamSlug, projectSlug])}
                    options={{ preserveScroll: true }}
                    className="space-y-5"
                    onSuccess={() => setOpen(false)}
                >
                    {({ errors, processing }) => (
                        <>
                            <DialogHeader>
                                <DialogTitle>{t('New key')}</DialogTitle>
                                <DialogDescription>
                                    {t(
                                        'Your app looks up text by namespace and key, like checkout:button.pay.',
                                    )}
                                </DialogDescription>
                            </DialogHeader>

                            <div className="grid grid-cols-[2fr_3fr] gap-3">
                                <div className="grid content-start gap-2">
                                    <Label htmlFor="namespace">
                                        {t('Namespace')}
                                    </Label>
                                    <Input
                                        id="namespace"
                                        name="namespace"
                                        placeholder="common"
                                        className="font-mono"
                                    />
                                    <InputError message={errors.namespace} />
                                </div>
                                <div className="grid content-start gap-2">
                                    <Label htmlFor="key">{t('Key')}</Label>
                                    <Input
                                        id="key"
                                        name="key"
                                        placeholder="button.pay"
                                        className="font-mono"
                                        required
                                        autoFocus
                                    />
                                    <InputError message={errors.key} />
                                </div>
                            </div>

                            <div className="grid gap-2">
                                <Label htmlFor="value">
                                    {t('Text in :locale', {
                                        locale: baseLocale,
                                    })}
                                </Label>
                                <textarea
                                    id="value"
                                    name="value"
                                    rows={3}
                                    placeholder={t('Pay {amount} now')}
                                    className="rounded-md border bg-card px-3 py-2 text-sm"
                                />
                                <p className="text-xs text-muted-foreground">
                                    {t(
                                        'Variables use ICU: {name}, or {count, plural, one {# item} other {# items}}.',
                                    )}
                                </p>
                                <InputError message={errors.value} />
                            </div>

                            <div className="grid gap-2">
                                <Label htmlFor="description">
                                    {t('Context for translators')}
                                </Label>
                                <Input
                                    id="description"
                                    name="description"
                                    placeholder={t(
                                        'Where the text appears, length limits…',
                                    )}
                                />
                                <InputError message={errors.description} />
                            </div>

                            <DialogFooter className="gap-2">
                                <DialogClose asChild>
                                    <Button type="button" variant="secondary">
                                        {t('Cancel')}
                                    </Button>
                                </DialogClose>
                                <Button type="submit" disabled={processing}>
                                    {processing && <Spinner />}
                                    {t('Add key')}
                                </Button>
                            </DialogFooter>
                        </>
                    )}
                </Form>
            </DialogContent>
        </Dialog>
    );
}
