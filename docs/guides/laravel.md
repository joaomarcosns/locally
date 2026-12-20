# Laravel

Pull translations into `lang/` with an Artisan command, and push new keys from your English files. Each Locally
namespace becomes one Laravel translation file, so `shop:cart.empty` is `__('shop.cart.empty')`.

| Locally                    | Laravel                    |
| -------------------------- | -------------------------- |
| Language `pt-BR`           | Folder `lang/pt_BR`        |
| Namespace `shop`           | File `lang/pt_BR/shop.php` |
| Key `cart.empty` in `shop` | `__('shop.cart.empty')`    |

You need a token with `translations:read` (and `translations:write` to push). Read
[getting started](getting-started.md) first if you have not created one.

## Configure

Add the connection to `config/services.php`:

```php
'locally' => [
    'url' => env('LOCALLY_URL'),
    'project' => env('LOCALLY_PROJECT'),
    'token' => env('LOCALLY_TOKEN'),
],
```

And to `.env` (never commit the token; put it in `.env.example` empty):

```dotenv
LOCALLY_URL=https://<your-locally-host>
LOCALLY_PROJECT=checkout-app
LOCALLY_TOKEN=
```

## Pull translations

Create `app/Console/Commands/PullTranslations.php`:

```php
<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;

class PullTranslations extends Command
{
    protected $signature = 'locally:pull {--drafts : Include texts that nobody has approved yet}';

    protected $description = 'Download the translations from Locally into lang/';

    public function handle(): int
    {
        $project = $this->client()->get('')->json('data');

        foreach ($project['locales'] as $locale) {
            $namespaces = $this->client()->get("locales/{$locale}/translations", array_filter([
                'format' => 'json',
                'states' => $this->option('drafts') ? 'draft,reviewed,approved,outdated' : null,
            ]))->json();

            $folder = lang_path(str_replace('-', '_', $locale));
            File::ensureDirectoryExists($folder);

            foreach ($namespaces as $namespace => $strings) {
                File::put("{$folder}/{$namespace}.php", "<?php\n\nreturn ".var_export($strings, true).";\n");
            }

            $this->components->info("{$locale}: ".count($namespaces).' namespaces');
        }

        return self::SUCCESS;
    }

    private function client(): PendingRequest
    {
        $config = config('services.locally');

        return Http::baseUrl(rtrim($config['url'], '/')."/api/v1/projects/{$config['project']}/")
            ->withToken($config['token'])
            ->acceptJson()
            ->throw();
    }
}
```

Run it whenever you want the latest texts on your machine:

```bash
php artisan locally:pull --drafts
```

Leave out `--drafts` in production builds so only reviewed texts ship. A failed request throws an
`Illuminate\Http\Client\RequestException`; its response body is a [Problem Details error](errors.md).

> [!NOTE]
> The command overwrites the files of every namespace that exists in Locally. Files Locally does not know
> about, such as Laravel's own `validation.php`, are left alone.

## Use the texts

```blade
<p>{{ __('shop.cart.empty') }}</p>
```

Set the language per request as usual, with `App::setLocale('pt_BR')`.

### Variables and plurals

Locally stores texts in ICU MessageFormat, so `{name}` and `{count, plural, ...}` replace Laravel's `:name`
and `|` syntax. Format them with PHP's `intl` extension. A small helper, for example in `app/helpers.php`:

```php
function icu(string $key, array $values = []): string
{
    $message = __($key);

    return \MessageFormatter::formatMessage(app()->getLocale(), $message, $values) ?: $message;
}
```

```blade
{{ icu('shop.cart.items', ['count' => $cart->count()]) }}
```

With `shop:cart.items` set to `{count, plural, one {# item} other {# items}}`, this prints `3 items`.
Texts without variables work with plain `__()`.

## Push new keys

Developers add English strings to `lang/en/*.php`; this command sends them to Locally, which creates the keys
that are missing and never changes existing texts. Add it next to the pull command as
`app/Console/Commands/PushTranslations.php`:

```php
<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;

class PushTranslations extends Command
{
    protected $signature = 'locally:push {locale=en} {--only=* : Namespaces to send, such as shop}';

    protected $description = 'Send new keys from lang/ to Locally';

    public function handle(): int
    {
        $locale = $this->argument('locale');
        $files = collect(File::files(lang_path(str_replace('-', '_', $locale))))
            ->filter(fn ($file) => $file->getExtension() === 'php')
            ->filter(fn ($file) => ! $this->option('only') || in_array($file->getFilenameWithoutExtension(), $this->option('only')));

        $payload = $files->mapWithKeys(fn ($file) => [$file->getFilenameWithoutExtension() => require $file->getPathname()]);

        $config = config('services.locally');
        $import = Http::withToken($config['token'])
            ->acceptJson()
            ->attach('file', json_encode($payload), "{$locale}.json")
            ->post(rtrim($config['url'], '/')."/api/v1/projects/{$config['project']}/imports", [
                'locale' => $locale,
                'format' => 'json',
                'mode' => 'add_missing',
            ])
            ->throw()
            ->json('data');

        $this->components->info("Import {$import['id']} is {$import['status']}.");

        return self::SUCCESS;
    }
}
```

```bash
php artisan locally:push en --only=shop --only=checkout
```

Use `--only` to skip Laravel's own files (`auth`, `pagination`, `passwords`, `validation`) unless you want
to translate them in Locally too. Imports run in the background; follow them in the web app under
**Import and export**, or with `GET imports/{id}`.

Pushing needs a `translations:write` token. Give it to CI, not to every developer: see [CI/CD](ci.md).
