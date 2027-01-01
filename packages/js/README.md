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

## Develop

```bash
npm --prefix packages/js test
```
