# Locally

Locally is an open source translation management system: teams store their application strings in one
place, translate them per locale, review them, and ship them to their apps through an API. Every change is
recorded in an immutable audit log.

Built with [Laravel for Go](docs/decisions/0003-laravel-for-go.md), Inertia, React, TypeScript, and MongoDB.

## Status

Early. The Go scaffold runs on MongoDB (sessions, cache, queue, users). Translation features are designed in
[`docs/`](docs/README.md) and not built yet.

## Run it locally

Requirements: Go 1.27, Node 22+, Docker, and the `laravel` CLI.

```bash
docker compose up -d --wait   # MongoDB replica set and Mailpit
cp .env.example .env
laravel key:generate
npm install
laravel mongodb:migrate
npm run dev                   # app, queue worker, and Vite
```

Tests:

```bash
go test ./...
```

## Documentation

- [`docs/`](docs/README.md): architecture, data model, audit log, API, decisions.
- [`AGENTS.md`](AGENTS.md): working agreement for humans and AI agents changing the code.

## License

[MIT](LICENSE).
