# locally-js

Load [Locally](../../README.md) translations at runtime from a project's delivery link, so approved texts reach
users without a new release. No dependencies; the React hook needs React 18 or newer.

- Keeps the last copy (in `localStorage` by default) and revalidates it with its `ETag`, so an unchanged
  language costs a `304` and no body.
- Never throws for network errors: offline, it keeps the stored copy, then the texts you ship with the app.
- `release: 'v2.3'` pins the app to a frozen version (project settings → Delivery link → Versions).

The delivery key (`dlv_…`) is public by design and only reads approved texts. Never put an API token in app
code.

## Use

```js
import { createLocally } from 'locally-js';
import en from './locales/en.json';

export const locally = createLocally({
    url: 'https://locally.example.com',
    deliveryKey: 'dlv_…',
    release: 'v2.3', // optional
    fallback: { en },
    fallbackLocales: { 'pt-PT': 'pt-BR' }, // optional: the project's fallback languages, for offline starts
});

await locally.load('pt-BR');
locally.t('pt-BR', 'checkout:button.pay', { amount: 'R$ 5' }); // "Pagar R$ 5"
```

## React

```jsx
import { useLocally } from 'locally-js/react';
import { locally } from './locally';

function PayButton({ locale }) {
    const { t, ready } = useLocally(locally, locale);

    return (
        <button disabled={!ready}>
            {t('checkout:button.pay', { amount: 'R$ 5' })}
        </button>
    );
}
```

## Plurals

`t` fills `{name}` placeholders. For ICU plurals and selects, pass a formatter, for example
[`intl-messageformat`](https://www.npmjs.com/package/intl-messageformat):

```js
import { IntlMessageFormat } from 'intl-messageformat';

createLocally({ …, format: (message, values, locale) => new IntlMessageFormat(message, locale).format(values) });
```

To use i18next or react-intl instead, read the loaded texts with `locally.messages(locale)` and hand them over.

## Development screenshots

`locally-js/screenshots` attaches a picture of a screen to every key shown on it, so translators see the
context in the key's side panel. It needs a token with only the `screenshots:write` scope.

It does nothing unless you pass `enabled: true` **and** the build is a development build
(`process.env.NODE_ENV === 'development'`, which Vite, webpack and Next.js write into the code). A production
build, or one without `NODE_ENV`, never captures or sends, even with `enabled: true`. Still, load it behind your
bundler's development check, so the module and the token are dropped from production bundles, and keep the
token in a local development file that is never committed (`.env.development.local`):

```js
if (import.meta.env.DEV) {
    const { createScreenshotCollector } =
        await import('locally-js/screenshots');
    const { toBlob } = await import('html-to-image'); // or any function that returns a PNG, JPEG or WebP Blob

    const collector = createScreenshotCollector({
        enabled: true,
        url: 'http://localhost:8000',
        project: 'checkout',
        token: import.meta.env.VITE_LOCALLY_SCREENSHOT_TOKEN,
        capture: toBlob,
    });

    window.captureLocally = () =>
        collector.capture(document.querySelector('[data-locally-surface]'));
}
```

Mark what may be captured and which keys it shows:

```jsx
<main data-locally-surface>
    <button data-locally-key="checkout:button.pay">
        {t('checkout:button.pay')}
    </button>
</main>
```

- Only an element with `data-locally-surface` is captured; anything else throws. A surface with a password field
  is never captured. Do not mark screens that show personal or customer data.
- The keys are the visible `data-locally-key` elements inside it, in `namespace:key` form, at most 20. One
  capture is sent once per key; `capture()` resolves to `{ keys, uploaded, failed }` and reports failed uploads
  instead of throwing.
- The image must be PNG, JPEG or WebP and at most 5 MB, as for uploads in the web app. Pass `branch` to attach to
  a branch's keys.

## Develop

```bash
npm --prefix packages/js test
```
