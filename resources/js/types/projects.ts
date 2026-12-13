/** Mirrors App\Http\Resources\ProjectResource. */
export type Project = {
    id: string;
    name: string;
    slug: string;
    base_locale: string;
    locales: string[];
    require_review: boolean;
    version: number;
    updated_at: string | null;
};

export type TranslationState = 'draft' | 'approved' | 'outdated';

export type Translation = {
    value: string;
    state: TranslationState;
    version: number;
};

/** Mirrors App\Http\Resources\TranslationKeyResource. */
export type TranslationKeyRow = {
    id: string;
    namespace: string;
    key: string;
    description: string | null;
    base: Translation | null;
    target: Translation | null;
    variables: string[];
    missing_variables: string[];
    unknown_variables: string[];
};
