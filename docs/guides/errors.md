# Errors

Every API error uses the Problem Details format ([RFC 9457](https://www.rfc-editor.org/rfc/rfc9457)) with
`Content-Type: application/problem+json`. Read `status` to decide what to do and `detail` to tell a person what
went wrong. `type` is a link to the matching section of this page.

```json
{
    "type": "https://<your-locally-host>/docs/errors#unauthenticated",
    "title": "Unauthenticated",
    "status": 401,
    "detail": "The token is missing, invalid, expired, or revoked."
}
```

Some errors add fields: `errors` on a validation failure, `current` on a version conflict, `conflicts` on a
merge conflict.

| Status | Type                                        | Retry?                                  |
| ------ | ------------------------------------------- | --------------------------------------- |
| `400`  | [`bad-request`](#bad-request)               | No. Fix the request.                    |
| `401`  | [`unauthenticated`](#unauthenticated)       | No. Fix the token.                      |
| `403`  | [`forbidden`](#forbidden)                   | No. Use a token with the scope.         |
| `404`  | [`not-found`](#not-found)                   | No. Check the identifiers.              |
| `405`  | [`method-not-allowed`](#method-not-allowed) | No. Use the documented method.          |
| `409`  | [`key-exists`](#key-exists)                 | No. Update the key instead.             |
| `409`  | [`version-conflict`](#version-conflict)     | After re-reading, with the new version. |
| `409`  | [`merge-conflict`](#merge-conflict)         | After choosing, with the new versions.  |
| `413`  | [`payload-too-large`](#payload-too-large)   | No. Send a smaller file.                |
| `422`  | [`validation-failed`](#validation-failed)   | No. Fix the values.                     |
| `429`  | [`too-many-requests`](#too-many-requests)   | Yes, after `Retry-After` seconds.       |
| `5xx`  | [`server-error`](#server-error)             | Yes, with backoff.                      |

## Bad request

`400`. The request is malformed: a `cursor` that did not come from Locally, a query parameter in the wrong
shape, or JSON that does not parse.

```json
{
    "type": "https://<your-locally-host>/docs/errors#bad-request",
    "title": "Bad request",
    "status": 400,
    "detail": "The cursor is not valid."
}
```

Send cursors back exactly as you received them in `next_cursor`, and send `Content-Type: application/json`
with JSON bodies.

## Unauthenticated

`401`. There is no `Authorization: Bearer` header, or the token does not exist, expired, or was revoked.

```json
{
    "type": "https://<your-locally-host>/docs/errors#unauthenticated",
    "title": "Unauthenticated",
    "status": 401,
    "detail": "The token is missing, invalid, expired, or revoked."
}
```

Check that the variable holding the token is set in this shell or CI job (`echo ${LOCALLY_TOKEN:0:8}` prints
the prefix, `lcl_` and four characters). Compare the prefix with the list under **API tokens** in the project
settings. If the token is not there, it was revoked: create a new one. Do not retry.

## Forbidden

`403`. The token is valid but lacks the scope this endpoint needs, for example a `translations:read` token
creating a key.

```json
{
    "type": "https://<your-locally-host>/docs/errors#forbidden",
    "title": "Forbidden",
    "status": 403,
    "detail": "The token lacks the translations:write scope."
}
```

Create a token with the scope named in `detail`. Scopes cannot be added to an existing token.

## Not found

`404`. The project, key, language, or import does not exist, or the token belongs to another project. Locally
answers `404` rather than `403` for another project's slug so a token cannot discover which projects exist.

```json
{
    "type": "https://<your-locally-host>/docs/errors#not-found",
    "title": "Not found",
    "status": 404,
    "detail": "Project not found."
}
```

Check the project slug in the URL (it is shown under the project name in the web app), that the language is
one of the project's languages, and that keys are written as `namespace:key` and URL-encoded
(`shop%3Acart.empty`).

## Method not allowed

`405`. The path exists but not with this HTTP method, for example `PATCH` on a translation, which takes `PUT`.
Check the [API reference](../api/README.md#endpoints).

## Key exists

`409`. You tried to create a key that the project already has.

```json
{
    "type": "https://<your-locally-host>/docs/errors#key-exists",
    "title": "The key already exists",
    "status": 409,
    "detail": "Key shop:cart.empty already exists. Update its translations instead."
}
```

To change its texts, `PUT` each translation. To add many keys without caring which exist, upload a file with
the `add_missing` import mode instead.

## Version conflict

`409`. Someone changed this translation after you read it. Every write carries the `expected_version` you
read; Locally refuses the write instead of overwriting the other change, and returns the current key.

```json
{
    "type": "https://<your-locally-host>/docs/errors#version-conflict",
    "title": "The key changed since you read it",
    "status": 409,
    "detail": "Translation shop:cart.empty in pt-BR is at version 8; you sent expected_version 7.",
    "current": {
        "id": "shop:cart.empty",
        "translations": {
            "pt-BR": {
                "value": "Carrinho vazio",
                "state": "draft",
                "version": 8
            }
        }
    }
}
```

Look at `current`, decide whether your text should still replace theirs, and if so retry with
`expected_version` set to the version in `current`. Never retry automatically with that version: you would
overwrite a person's change without anyone seeing it.

## Merge conflict

`409`. A [branch merge](../api/README.md#branches) would replace texts that changed on main since the branch
took them, and the request has no choice for them, or a choice made against an older main version. Nothing was
merged. `conflicts` lists each text with the branch text, main's current text and main's current `version`.

```json
{
    "type": "https://<your-locally-host>/docs/errors#merge-conflict",
    "title": "The branch conflicts with main",
    "status": 409,
    "detail": "Some texts changed on main since the branch took them. Preview the merge again and choose which text to keep for each.",
    "conflicts": [
        {
            "key": "checkout:pay",
            "locale": "en",
            "change": "conflict",
            "branch": "Pay now",
            "main": "Pay today",
            "version": 2
        }
    ]
}
```

Let a person choose `branch` or `main` for each, then send the merge again with those choices and the versions
in `conflicts`.

## Payload too large

`413`. The request body is larger than the server accepts (PHP's `post_max_size`). Files up to 5 MB are
accepted; a larger file under the server limit gets [`validation-failed`](#validation-failed) instead. Split the
file by namespace and import each part.

## Validation failed

`422`. The request was well formed but a value is not acceptable: an unknown language, an invalid key name, an
ICU message that does not parse, or a missing field. `errors` lists the problems per field.

```json
{
    "type": "https://<your-locally-host>/docs/errors#validation-failed",
    "title": "Validation failed",
    "status": 422,
    "detail": "The value field is required.",
    "errors": {
        "value": ["The value field is required."]
    }
}
```

Show the messages to whoever wrote the value. Key names use letters, numbers, dots, `-`, and `_`;
namespaces use lowercase letters, numbers, `-`, and `_`.

## Too many requests

`429`. The token made more requests in the last minute than its limit (600 by default). The response carries
`Retry-After` (seconds) and `X-RateLimit-Reset`.

```json
{
    "type": "https://<your-locally-host>/docs/errors#too-many-requests",
    "title": "Too many requests",
    "status": 429
}
```

Wait `Retry-After` seconds and retry. To stay under the limit, send `If-None-Match` on exports (an unchanged
file costs a request but no download) and avoid polling more than once a minute.

## Server error

`500`, `502`, `503`. Something failed on the server. The body may not be Problem Details.

Retry with exponential backoff (1, 2, 4, 8, 16 seconds), at most 5 times. Writes are safe to retry because they
carry `expected_version`: a write that did go through answers the retry with `version-conflict`, and the
`current` value shows it is yours. If it keeps failing, the server's logs have the cause.
