/** Locales offered in pickers. Any valid BCP 47 tag can still be typed. */
export const COMMON_LOCALES = [
    'en',
    'en-GB',
    'pt-BR',
    'pt-PT',
    'es',
    'es-419',
    'fr',
    'fr-CA',
    'de',
    'it',
    'nl',
    'sv',
    'da',
    'nb',
    'fi',
    'pl',
    'cs',
    'ro',
    'hu',
    'el',
    'tr',
    'uk',
    'ru',
    'ar',
    'he',
    'hi',
    'id',
    'ms',
    'th',
    'vi',
    'ja',
    'ko',
    'zh-Hans',
    'zh-Hant',
];

/** Same rule as App\Support\Locales::PATTERN. */
export const LOCALE_PATTERN =
    /^[a-z]{2,3}(-[A-Z][a-z]{3})?(-([A-Z]{2}|\d{3}))?$/;

/** "pt_br" → "pt-BR", "ZH-hans" → "zh-Hans"; mirrors Locales::normalize on the server. */
export function normalizeLocale(tag: string): string {
    const [language = '', ...rest] = tag.trim().replace(/_/g, '-').split('-');

    return [
        language.toLowerCase(),
        ...rest.map((part) =>
            part.length === 4
                ? part[0].toUpperCase() + part.slice(1).toLowerCase()
                : part.toUpperCase(),
        ),
    ].join('-');
}

/** "pt-BR" → "Portuguese (Brazil)" in the interface language; the tag itself if unknown. */
export function localeName(tag: string, interfaceLocale: string): string {
    try {
        return (
            new Intl.DisplayNames([interfaceLocale.replace('_', '-')], {
                type: 'language',
            }).of(tag) ?? tag
        );
    } catch {
        return tag;
    }
}
