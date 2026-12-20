<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ __('Unsubscribed') }} - {{ config('app.name') }}</title>
    <style>body{font-family:system-ui,sans-serif;max-width:32rem;margin:4rem auto;padding:0 1.25rem;line-height:1.5;color:#1a1a1a}a{color:inherit}</style>
</head>
<body>
    <h1>{{ __('You will no longer get the daily review e-mail.') }}</h1>
    <p>{{ __('You can turn it back on at any time in your profile settings.') }} <a href="{{ route('profile.edit') }}">{{ __('Open settings') }}</a></p>
</body>
</html>
