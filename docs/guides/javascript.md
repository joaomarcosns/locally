# JavaScript: React, Next.js, Vue, Node.js

Pull translations into your repository with a Node script, then load them with the i18n library you already
use. The script runs on Node 18 or newer and needs no dependencies.

> [!WARNING]
> Run the pull script at build time or on your server. Never put the token in code that runs in the browser:
> anything in a bundle can be read by anyone.

## Load translations at runtime

For texts that should change without a new release, turn on the delivery link in project settings and fetch
it from the app. It needs no token, so it is safe in browser and mobile code:

```js
const url = `https://locally.example.com/api/v1/delivery/${DELIVERY_KEY}/${locale}`;
const messages = await fetch(url).then((response) => response.json());
```

Or use [`locally-js`](../../packages/js/README.md), which adds the `ETag` cache, offline fallback and a React
hook (`useLocally`).

In development, `locally-js/screenshots` can attach pictures of the screens where keys appear; see its
[README](../../packages/js/README.md#development-screenshots).

Ship the pulled files below as the fallback for the first start and for when the network is down.

To pin a build to texts that will not change under it, freeze a version in project settings (for example
`v2.3`) and add `?release=v2.3` to the URL.

## Pull translations

Create `scripts/pull-translations.mjs`:

```js
import { mkdir, readFile, writeFile } from 'node:fs/promises';

const { LOCALLY_URL, LOCALLY_PROJECT, LOCALLY_TOKEN } = process.env;
const OUT_DIR = 'src/locales';
const drafts = process.argv.includes('--drafts');
const base = `${LOCALLY_URL.replace(/\/$/, '')}/api/v1/projects/${LOCALLY_PROJECT}`;
const headers = {
    Authorization: `Bearer ${LOCALLY_TOKEN}`,
    Accept: 'application/json',
};

async function call(path, extraHeaders = {}) {
    const response = await fetch(`${base}${path}`, {
        headers: { ...headers, ...extraHeaders },
    });
    if (!response.ok && response.status !== 304) {
        const problem = await response.json().catch(() => ({}));
        throw new Error(
            `${response.status} ${problem.title ?? ''}: ${problem.detail ?? ''} (${problem.type ?? ''})`,
        );
    }
    return response;
}

const etagsFile = `${OUT_DIR}/.etags.json`;
const etags = JSON.parse(await readFile(etagsFile, 'utf8').catch(() => '{}'));
const { data: project } = await (await call('')).json();
await mkdir(OUT_DIR, { recursive: true });

for (const locale of project.locales) {
    const query = new URLSearchParams({ format: 'json' });
    if (drafts) query.set('states', 'draft,reviewed,approved,outdated');

    const response = await call(
        `/locales/${locale}/translations?${query}`,
        etags[locale] ? { 'If-None-Match': etags[locale] } : {},
    );
    if (response.status === 304) {
        console.log(`${locale}: unchanged`);
        continue;
    }

    await writeFile(`${OUT_DIR}/${locale}.json`, await response.text());
    etags[locale] = response.headers.get('etag');
    console.log(`${locale}: updated`);
}

await writeFile(etagsFile, JSON.stringify(etags, null, 2));
```

Add it to `package.json`:

```json
{
    "scripts": {
        "i18n:pull": "node --env-file-if-exists=.env scripts/pull-translations.mjs"
    }
}
```

Put `LOCALLY_URL`, `LOCALLY_PROJECT`, and `LOCALLY_TOKEN` in `.env` (ignored by git), then:

```bash
npm run i18n:pull -- --drafts
```

Each language lands in `src/locales/<locale>.json` with namespaces at the top level:
`{"shop": {"cart": {"empty": "..."}}}`. Add `src/locales/.etags.json` to `.gitignore`. Unchanged languages
answer `304` and are not downloaded again.

## React with i18next

i18next's resources have the same shape as Locally's files, and its default separators match Locally's
`namespace:key` labels. Install `i18next`, `react-i18next`, and `i18next-icu` (for plurals and variables):

```bash
npm install i18next react-i18next i18next-icu intl-messageformat
```

```js
// src/i18n.js
import i18n from 'i18next';
import ICU from 'i18next-icu';
import { initReactI18next } from 'react-i18next';
import en from './locales/en.json';
import ptBR from './locales/pt-BR.json';

i18n.use(ICU)
    .use(initReactI18next)
    .init({
        resources: { en, 'pt-BR': ptBR },
        lng: navigator.language,
        fallbackLng: 'en',
        ns: Object.keys(en),
        defaultNS: 'common',
        interpolation: { escapeValue: false },
    });

export default i18n;
```

```jsx
import { useTranslation } from 'react-i18next';

export function Cart({ items }) {
    const { t } = useTranslation();

    return items.length === 0 ? (
        <p>{t('shop:cart.empty')}</p>
    ) : (
        <p>{t('shop:cart.items', { count: items.length })}</p>
    );
}
```

With many languages, import the files lazily (`import(\`./locales/${lng}.json\`)`) instead of bundling all.

## Next.js with next-intl

next-intl reads ICU messages natively and takes the same nested shape. Point it at the pulled files:

```ts
// src/i18n/request.ts
import { getRequestConfig } from 'next-intl/server';

export default getRequestConfig(async () => {
    const locale = 'pt-BR'; // from the URL, a cookie, or Accept-Language

    return {
        locale,
        messages: (await import(`../locales/${locale}.json`)).default,
    };
});
```

```tsx
import { useTranslations } from 'next-intl';

export default function Cart({ count }: { count: number }) {
    const t = useTranslations('shop');

    return <p>{t('cart.items', { count })}</p>;
}
```

Run `npm run i18n:pull` before `next build`, for example as a `prebuild` script.

## Vue with vue-i18n

vue-i18n reads the nested files as they are:

```js
import { createI18n } from 'vue-i18n';
import en from './locales/en.json';
import ptBR from './locales/pt-BR.json';

export const i18n = createI18n({
    legacy: false,
    locale: 'pt-BR',
    fallbackLocale: 'en',
    messages: { en, 'pt-BR': ptBR },
});
```

```vue
<p>{{ $t('shop.cart.empty') }}</p>
```

Named variables (`{name}`) work as written. vue-i18n has its own plural syntax (`one item | {count} items`),
not ICU: for texts that use ICU plurals, format them with `intl-messageformat`, or write those texts in the
vue-i18n syntax in Locally.

## Node.js servers

On a server the token is safe, so you can fetch at runtime and refresh without a deploy. This cache asks
Locally at most once a minute per language and only downloads what changed:

```js
const cache = new Map(); // locale -> { etag, messages, checkedAt }

export async function messages(locale) {
    const entry = cache.get(locale);
    if (entry && Date.now() - entry.checkedAt < 60_000) return entry.messages;

    const response = await fetch(
        `${process.env.LOCALLY_URL}/api/v1/projects/${process.env.LOCALLY_PROJECT}/locales/${locale}/translations?format=json`,
        {
            headers: {
                Authorization: `Bearer ${process.env.LOCALLY_TOKEN}`,
                ...(entry ? { 'If-None-Match': entry.etag } : {}),
            },
        },
    );

    if (response.status === 304) {
        entry.checkedAt = Date.now();
        return entry.messages;
    }
    if (!response.ok) {
        if (entry) return entry.messages; // keep serving the last good copy
        throw new Error(`Locally answered ${response.status}`);
    }

    const fresh = {
        etag: response.headers.get('etag'),
        messages: await response.json(),
        checkedAt: Date.now(),
    };
    cache.set(locale, fresh);
    return fresh.messages;
}
```

Pass the result to i18next, next-intl, or your own formatter. Keep a pulled copy in the repository as well, so
the app still starts when Locally is unreachable.

## Push new keys

To create keys from your English file in CI, upload it as an import:

```bash
curl -X POST "$LOCALLY_URL/api/v1/projects/$LOCALLY_PROJECT/imports" \
  -H "Authorization: Bearer $LOCALLY_TOKEN" -H "Accept: application/json" \
  -F file=@src/locales/en.json -F locale=en -F format=json -F mode=add_missing
```

`add_missing` creates keys and never changes existing texts. See [CI/CD](ci.md) for a full workflow.
