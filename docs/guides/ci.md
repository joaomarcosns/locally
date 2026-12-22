# CI/CD

Two jobs cover most teams:

- **Push** new keys from the base-language file whenever code merges, so translators see them at once.
- **Pull** translations before a build, or on a schedule that opens a pull request with the new texts.

Store the token as a CI secret, never in the repository. The push job needs `translations:write`; the pull job
only `translations:read`. Use two tokens so a leaked build log cannot write.

The [Locally CLI](../../packages/cli/README.md) does both in one line each (`npx locally-cli push` and
`npx locally-cli pull`) and fails the job when an import rejects rows. The workflows below use plain `curl`, for
pipelines that cannot run Node.

## GitHub Actions

Repository secrets `LOCALLY_READ_TOKEN` and `LOCALLY_WRITE_TOKEN`, and repository variables `LOCALLY_URL` and
`LOCALLY_PROJECT`, are assumed. Adjust `src/locales/en.json` and the format to your stack.

### Check keys on every pull request

`locally-cli scan` fails when the code uses a key the project does not have, so a missing text is caught before
the merge. It needs only a read token.

```yaml
# .github/workflows/locally-scan.yml
name: Translation keys
on: pull_request
permissions:
    contents: read
jobs:
    scan:
        runs-on: ubuntu-latest
        steps:
            - uses: actions/checkout@v4
            - uses: actions/setup-node@v4
              with:
                  node-version: 22
            - run: npx locally-cli scan
              env:
                  LOCALLY_URL: ${{ vars.LOCALLY_URL }}
                  LOCALLY_TOKEN: ${{ secrets.LOCALLY_READ_TOKEN }}
```

### Push new keys on merge

```yaml
# .github/workflows/locally-push.yml
name: Push new keys to Locally

on:
    push:
        branches: [main]
        paths: ['src/locales/en.json']

jobs:
    push:
        runs-on: ubuntu-latest
        steps:
            - uses: actions/checkout@v4

            - name: Upload the base language
              env:
                  LOCALLY_TOKEN: ${{ secrets.LOCALLY_WRITE_TOKEN }}
                  BASE: ${{ vars.LOCALLY_URL }}/api/v1/projects/${{ vars.LOCALLY_PROJECT }}
              run: |
                  id=$(curl -fsS -X POST "$BASE/imports" \
                    -H "Authorization: Bearer $LOCALLY_TOKEN" -H "Accept: application/json" \
                    -F file=@src/locales/en.json -F locale=en -F format=json -F mode=add_missing | jq -r .data.id)

                  for attempt in $(seq 1 30); do
                    import=$(curl -fsS "$BASE/imports/$id" -H "Authorization: Bearer $LOCALLY_TOKEN" -H "Accept: application/json")
                    status=$(echo "$import" | jq -r .data.status)
                    if [ "$status" = "completed" ]; then echo "$import" | jq .data.counts; exit 0; fi
                    if [ "$status" = "failed" ]; then echo "$import" | jq .data; exit 1; fi
                    sleep 2
                  done
                  echo "The import did not finish in time"; exit 1
```

`add_missing` creates new keys and never changes texts someone already translated or edited in Locally.

### Pull on a schedule and open a pull request

```yaml
# .github/workflows/locally-pull.yml
name: Pull translations from Locally

on:
    schedule:
        - cron: '0 6 * * 1-5'
    workflow_dispatch:

permissions:
    contents: write
    pull-requests: write

jobs:
    pull:
        runs-on: ubuntu-latest
        steps:
            - uses: actions/checkout@v4

            - name: Download every language
              env:
                  LOCALLY_TOKEN: ${{ secrets.LOCALLY_READ_TOKEN }}
                  BASE: ${{ vars.LOCALLY_URL }}/api/v1/projects/${{ vars.LOCALLY_PROJECT }}
              run: |
                  for locale in $(curl -fsS "$BASE" -H "Authorization: Bearer $LOCALLY_TOKEN" -H "Accept: application/json" | jq -r '.data.locales[]'); do
                    curl -fsS "$BASE/locales/$locale/translations?format=json" \
                      -H "Authorization: Bearer $LOCALLY_TOKEN" -o "src/locales/$locale.json"
                  done

            - name: Open a pull request if anything changed
              env:
                  GH_TOKEN: ${{ github.token }}
              run: |
                  git diff --quiet && exit 0
                  branch="translations/$(date +%Y-%m-%d)"
                  git config user.name "github-actions[bot]"
                  git config user.email "41898282+github-actions[bot]@users.noreply.github.com"
                  git switch -c "$branch"
                  git commit -am "Update translations from Locally"
                  git push -u origin "$branch"
                  gh pr create --title "Update translations from Locally" --body "Approved texts from Locally."
```

The pull request lets you review the new texts with the code before they ship. To pull right before a build
instead, run the download step in your build job and skip the commit.

## GitLab CI

```yaml
pull-translations:
  image: alpine:3
  before_script: [apk add --no-cache curl jq]
  script:
    - BASE="$LOCALLY_URL/api/v1/projects/$LOCALLY_PROJECT"
    - for locale in $(curl -fsS "$BASE" -H "Authorization: Bearer $LOCALLY_READ_TOKEN" | jq -r '.data.locales[]'); do
        curl -fsS "$BASE/locales/$locale/translations?format=json" -H "Authorization: Bearer $LOCALLY_READ_TOKEN" -o "src/locales/$locale.json";
      done
  artifacts:
    paths: [src/locales/]
```

Set `LOCALLY_READ_TOKEN` as a masked CI/CD variable.

## When a job fails

`curl -f` stops the job on any error status. Run the same command locally with `-sS` instead of `-fsS` to see
the [Problem Details body](errors.md): a `401` means the secret is missing or the token was revoked, a `403`
that the token lacks the scope, and a `429` that jobs call too often.
