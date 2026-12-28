# Laravel React Secure Starter Kit: `extended`

The `extended` branch builds on the [Laravel React Secure Starter Kit](https://github.com/catatsumuri/laravel-react-secure-starter-kit). It adds username sign-in, optional email addresses, configurable authentication policies and a Docker development environment.

Everything the base kit provides is described in the [`main` README](https://github.com/catatsumuri/laravel-react-secure-starter-kit/blob/main/README.md) and is not repeated here: account change notifications, database session management, security event logging, rate limits, operational alerts, localization and the published documentation.

## Changes from `main`

### Accounts and authentication

- **Sign in with a username or an email address.** One field accepts either. Usernames are lowercase, 3-30 characters of `a-z 0-9 . _ -`, start and end with a letter or digit, and never contain `@`. Failed attempts are throttled per account, so alternating between the two identifiers does not give extra guesses.
- **Email address is optional.** Registration requires a username; the email address can be left out, added later, and changed, but not removed once set. Accounts without one skip email verification, receive security notices in the app instead of by mail, and cannot read the security log.
- **Password recovery requires email.** Users who forget their password before adding an email address cannot reset it. The kit has no operator command for recovery.
- **Password policy.** Set `PASSWORD_MIN_LENGTH` to change the minimum length and `PASSWORD_RULES` to select checks for mixed case, letters, numbers, symbols and compromised passwords. See [`.env.example`](.env.example) for the defaults and accepted values.
- **Feature flags.** Registration, passkeys, two-factor authentication and password confirmation can be switched off with [environment variables](#feature-flags).

### Installation and development

- **No Chisel.** The install-time feature selection of the official starter kit was removed so this branch can keep merging `main`. The `@chisel-*` marker comments are left in place on purpose.
- **Laravel Sail with PostgreSQL.** The [development setup](#getting-started) defaults to PostgreSQL and serves the app on host port 8000. For SQLite, set `DB_CONNECTION=sqlite` and remove the other `DB_` entries.
- **Browser verification.** An optional [Playwright service](#browser-verification) includes Japanese fonts. Run the CLI through `bin/playwright` from the project root.

## Feature flags

They are read when the application boots, so they are decisions to make before launch, not switches to flip while the application is in use. Turning two-factor authentication off, for example, lets accounts that already enrolled sign in with their password alone.

| Variable                        | Default | Turns off                                                                    |
| ------------------------------- | ------- | ---------------------------------------------------------------------------- |
| `FEATURE_REGISTRATION`          | `true`  | Self-service registration                                                    |
| `FEATURE_PASSKEYS`              | `true`  | Passkey sign-in and management                                               |
| `FEATURE_TWO_FACTOR`            | `true`  | Two-factor setup, recovery codes and the sign-in challenge                   |
| `FEATURE_PASSWORD_CONFIRMATION` | `true`  | Password re-entry for sensitive settings, and the browser session management |

See [FEATURE_FLAGS.md](FEATURE_FLAGS.md) for what each flag does, what to read before turning one off, accounts without an email address, how to add a flag, and how to merge `main` into this branch.

## Getting started

The project runs in [Laravel Sail](https://laravel.com/docs/sail) with PostgreSQL, so you need Docker.

```bash
git clone --branch extended https://github.com/catatsumuri/laravel-react-secure-starter-kit.git
cd laravel-react-secure-starter-kit
docker run --rm -u "$(id -u):$(id -g)" -e HOME=/tmp -v "$PWD:/var/www/html" -w /var/www/html laravelsail/php84-composer:latest composer install --ignore-platform-reqs
cp .env.example .env
vendor/bin/sail up -d
vendor/bin/sail composer setup
vendor/bin/sail npm run dev
```

The app is served at http://localhost:8000.

`composer setup` installs dependencies, creates `.env` if it is missing, generates the application key, runs the migrations and builds the frontend. `vendor/bin/sail artisan db:seed` creates a development account (username `test`, email `test@example.com`, password `password`); do not use it outside development.

After pulling changes, run `vendor/bin/sail artisan migrate`. `composer install` and `composer update` regenerate the language files (`patch-vendor` and `lang:update`) on their own; run `composer patch-vendor` and `php artisan lang:update` by hand if only the translation sources changed.

## Browser verification

A `playwright` service runs the Playwright CLI next to the app. It is off unless you ask for it.

```bash
vendor/bin/sail --profile playwright up -d
bin/playwright open http://localhost/
bin/playwright screenshot --filename=welcome.png   # storage/playwright/welcome.png
bin/playwright close
```

- Inside the browser the app is at `http://localhost/`, not port 8000.
- The service shares the network of `laravel.test`. If `laravel.test` restarts and the browser gets "connection refused", run `vendor/bin/sail --profile playwright up -d --force-recreate --no-deps playwright`.
- Stop everything with `vendor/bin/sail --profile playwright stop`.
- The agent skill in `.ai/skills/playwright-cli` comes from the CLI itself. After bumping `@playwright/cli` and rebuilding the service, run `bin/update-playwright-skill`; it fetches the skill again and reapplies `scripts/playwright-skill.patch`, which holds all local changes.

## Documentation

The documentation site and its sources describe the `main` branch. See the [`main` README](https://github.com/catatsumuri/laravel-react-secure-starter-kit/blob/main/README.md#documentation) for links.
