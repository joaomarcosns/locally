<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Resend, Postmark, AWS, and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    // Optional server-wide Claude key, used by teams that have not set up an AI provider in their settings.
    'anthropic' => [
        'key' => env('ANTHROPIC_API_KEY'),
        'model' => env('ANTHROPIC_MODEL', 'claude-opus-5-5'),
    ],

    // Ollama makes the server call a URL that a team admin types. Turn it off on shared, multi-tenant installs.
    'ollama' => [
        'allowed' => (bool) env('AI_ALLOW_OLLAMA', true),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    // Live key presence in the editor (Laravel Reverb, Pusher protocol). Without a key and secret it is off.
    // The browser connects to host:port, so these are the public address of the Reverb server.
    'reverb' => [
        'key' => env('REVERB_APP_KEY'),
        'secret' => env('REVERB_APP_SECRET'),
        'host' => env('REVERB_HOST', 'localhost'),
        'port' => env('REVERB_PORT', 8080),
        'scheme' => env('REVERB_SCHEME', 'http'),
    ],

    // Pull requests with approved translations (a GitHub App). Without an app ID, private key and OAuth client it is
    // off. The app's callback URL is APP_URL/github/callback; it needs contents and pull requests read and write.
    'github' => [
        'app_id' => env('GITHUB_APP_ID'),
        'app_slug' => env('GITHUB_APP_SLUG'),
        'private_key' => env('GITHUB_APP_PRIVATE_KEY'),
        'client_id' => env('GITHUB_APP_CLIENT_ID'),
        'client_secret' => env('GITHUB_APP_CLIENT_SECRET'),
        'api_url' => env('GITHUB_API_URL', 'https://api.github.com'),
        'web_url' => env('GITHUB_WEB_URL', 'https://github.com'),
        // Approvals within this many seconds go into one commit.
        'batch_seconds' => env('GITHUB_BATCH_SECONDS', 60),
    ],

    'api' => [
        // Requests per minute for each API token.
        'rate_limit' => env('API_RATE_LIMIT', 600),
    ],

];
