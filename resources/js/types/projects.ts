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
