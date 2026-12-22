# Self-hosting

Run Locally on one server with Docker. The image serves the app with FrankenPHP on port 8080, as a non-root
user, and the same image runs the queue worker and the scheduler.

## Start

On the server, in a checkout of the repository:

1. Create `.env.production` from `.env.example` and set at least:

    | Variable     | Value                                                                       |
    | ------------ | --------------------------------------------------------------------------- |
    | `APP_KEY`    | `base64:` followed by 32 random bytes in base64 (`openssl rand -base64 32`) |
    | `APP_URL`    | The public address, such as `https://locally.example.com`                   |
    | `MAIL_*`     | Your SMTP server, for invitations, review e-mails and mentions              |
    | `APP_LOCALE` | Optional; `pt_BR` for Portuguese by default                                 |

    `MONGODB_URI` and `REDIS_HOST` are set by `compose.prod.yaml`. Never commit this file.

2. Start the stack:

    ```bash
    docker compose -f compose.prod.yaml up -d --build --wait
    ```

    `migrate` creates the collections and indexes and exits; then `web`, `worker` and `scheduler` start.
    MongoDB runs as a single-node replica set, because transactions need one. Set `LOCALLY_PORT` to publish the
    app on a port other than 8080.

3. Put HTTPS in front of port 8080 (a load balancer, Caddy, or nginx), and run `php artisan db:seed` only if
   you want the test user.

To update, pull the repository and run the same `up` command again. Uploaded screenshots live in the `storage`
volume; back up it and `mongo-data`.

## Health

| Path      | Answers                                                             | Use it for                    |
| --------- | ------------------------------------------------------------------- | ----------------------------- |
| `/up`     | `200` while the app process runs                                    | Container and liveness checks |
| `/health` | `200` or `503` with `{"status", "checks": {mongodb, redis, queue}}` | Monitors and readiness checks |

`queue` fails when a job has waited more than five minutes, which means no worker is taking jobs. `/health` is
public, sends no error details (they go to the log), and is limited to 60 requests a minute per IP.

## Errors

Set `SENTRY_LARAVEL_DSN` to a [Sentry](https://sentry.io) DSN (or a compatible service, such as GlitchTip) to
send exceptions there. Left empty, nothing is sent. Personal data is not sent unless you set
`SENTRY_SEND_DEFAULT_PII=true`. Logs go to the containers' standard error (`docker compose logs`).
