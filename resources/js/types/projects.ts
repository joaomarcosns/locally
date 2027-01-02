/** Mirrors App\Http\Resources\ProjectResource. */
export type Project = {
    id: string;
    name: string;
    slug: string;
    base_locale: string;
    locales: string[];
    require_review: boolean;
    /** Fallback edges by locale: "pt-PT" → "pt-BR". Languages without one fall back to the base. */
    fallback_locales: Record<string, string>;
    version: number;
    updated_at: string | null;
};

export type TranslationState = 'draft' | 'reviewed' | 'approved' | 'outdated';

export type Translation = {
    value: string;
    state: TranslationState;
    version: number;
};

export type LengthPlatform = 'ios' | 'android' | 'web';

/** Mirrors App\Http\Resources\TranslationKeyResource. */
export type TranslationKeyRow = {
    id: string;
    namespace: string;
    key: string;
    description: string | null;
    version: number;
    max_length: number | null;
    /** The key's own limit per platform; null falls back to max_length. */
    length_limits: Record<LengthPlatform, number | null>;
    /** The strictest limit that applies, with every platform that shares it. */
    length_limit: { limit: number; platforms: LengthPlatform[] } | null;
    tags: string[];
    base: Translation | null;
    target: Translation | null;
    variables: string[];
    missing_variables: string[];
    unknown_variables: string[];
    /** The text apps get from a fallback language (never the base) when this language has none they may use. */
    fallback: { locale: string; value: string } | null;
    checks: (
        | 'too_long'
        | 'whitespace'
        | 'punctuation'
        | 'double_space'
        | 'markup'
        | 'numbers'
        | 'urls'
    )[];
};

export type ImportStatus = 'queued' | 'running' | 'completed' | 'failed';

/** Mirrors App\Http\Resources\ImportResource. */
export type ImportRecord = {
    id: string;
    file_name: string;
    locale: string;
    format: string;
    mode: 'add_missing' | 'overwrite';
    namespace: string | null;
    status: ImportStatus;
    counts: {
        created: number;
        updated: number;
        skipped: number;
        rejected: number;
    } | null;
    rejected_rows: { key: string; reason: string }[];
    error: string | null;
    actor: string | null;
    created_at: string | null;
    finished_at: string | null;
};

/** Mirrors App\Http\Resources\ApiTokenResource. */
export type ApiTokenRow = {
    id: string;
    name: string;
    prefix: string;
    scopes: string[];
    last_used_at: string | null;
    created_at: string | null;
};

/** Mirrors App\Http\Resources\ActivityResource. */
/** Mirrors App\Support\ProjectProgress: keys per review state for each language. */
export type ProjectProgress = {
    total: number;
    locales: Record<
        string,
        {
            approved: number;
            reviewed: number;
            draft: number;
            outdated: number;
            missing: number;
        }
    >;
};

export type ActivityEvent = {
    id: string;
    occurred_at: string;
    action: string;
    project_id: string | null;
    actor: { type: 'user' | 'api_token' | 'system'; display: string };
    subject: { type: string; label: string; locale: string | null };
    changes: Record<string, { before: unknown; after: unknown }>;
    channel: string | null;
};
