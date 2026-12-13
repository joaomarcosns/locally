import type { ReactNode } from 'react';
import type { BreadcrumbItem } from '@/types/navigation';

export type AppLayoutProps = {
    children: ReactNode;
    breadcrumbs?: BreadcrumbItem[];
};

export type AppVariant = 'header' | 'sidebar';

export type FlashToast = {
    type: 'success' | 'info' | 'warning' | 'error';
    message: string;
};

export type AuthLayoutProps = {
    children?: ReactNode;
    name?: string;
    /** Small label above the title. Title, description, and eyebrow are English keys, translated by the layout. */
    eyebrow?: string;
    title?: string;
    description?: string;
    /** Which auth page the top-right link leads to. */
    switchTo?: 'login' | 'register' | 'back';
};
