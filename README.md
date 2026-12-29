# InkRail

InkRail is an application for writing, managing, and publishing Markdown articles in English and Japanese. Keep drafts private and share finished articles through public URLs.

## Writing and publishing

- Create, edit, and delete your own articles.
- Keep articles as private drafts, publish them, or unpublish them at any time.
- Set an article slug and copy its public URL to share it with readers who do not need an account.
- Browse published articles through an optional public index, controlled by `ARTICLES_PUBLIC_INDEX_ENABLED`. Set `ARTICLES_HOME_PAGE=articles` to show that index at `/` instead of the welcome page.
- Render Markdown with [Inkstream](https://github.com/catatsumuri/inkstream), including supported GitHub, Zenn, and Mintlify syntax, diagrams, and charts.

Publication times and backup timestamps use `APP_BUSINESS_TIMEZONE` (default `Asia/Tokyo`). Setting a new publication time requires a local time that maps to exactly one UTC instant. If a clock change skips or repeats that time, choose another time. Leaving the displayed minute unchanged preserves the original UTC timestamp, even during a repeated hour.

The application uses Laravel, Inertia, React, and Tailwind CSS.

## Account security

InkRail includes registration, email verification, password resets, two-factor authentication, and passkeys. Users can manage their profile, review active sessions, and revoke access from other browsers. Session management requires `SESSION_DRIVER=database`.

Account security notifications, in-app notifications, security event logging, and configurable operational alerts provide the supporting account and operations features.

## Article languages

An article can contain English and Japanese versions of its title and Markdown body. Its URL, owner, and publication status are shared. Use the language tabs in the editor to edit both versions and save them together; one language is enough to save or publish an article.

The header language switch changes the UI and article display together. If a translation is missing, InkRail uses the configured fallback language, then another available supported language, and shows which language is being displayed. Missing translations remain empty in the editor. Clear both fields of a translation to remove it; at least one title must remain.

Existing articles migrate to English without changing their contents or URLs. Migration rollback retains only one version, preferring English; back up the database before rolling back a multilingual installation.

## Local development

The application runs on PHP 8.5 using Laravel Sail. With dependencies installed and Sail running:

```sh
vendor/bin/sail composer setup
vendor/bin/sail npm run dev
```

Keep `DEMO_MODE=false` for an ordinary installation. Optional sample content can be loaded with `vendor/bin/sail artisan db:seed --no-interaction`; it creates one welcome article with English and Japanese versions.

### AI agent setup (Laravel Boost)

`composer install` installs [Laravel Boost](https://github.com/laravel/boost), but does not configure its MCP server or agent guidelines. After cloning, run this once with Sail running and choose your agents:

```sh
vendor/bin/sail artisan boost:install
```

Then restart your agent. The MCP server runs through Sail, so Sail must be up when the agent connects. The generated files, such as `.mcp.json`, `boost.json` and `AGENTS.md`, are ignored by Git and are local to each clone.

## Live demo branch

The `live-demo` branch maintains the Inkstream showcase presentation and disposable visitor sandboxes. Laravel Cloud's demo environment follows that branch. Changes to `main` are not automatically deployed to the live demo.

To run the checks:

```sh
vendor/bin/sail composer ci:check
```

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

## Built on

InkRail builds on the [Laravel React Secure Starter Kit](https://github.com/catatsumuri/laravel-react-secure-starter-kit), retaining its authentication, account security notifications, session management, audit logging, and localization support.

The frontend requires `@erag/lang-sync-inertia` ^3.1.1, which fixes unreplaced placeholders when translation keys are missing. Existing installations should run `vendor/bin/sail npm install '@erag/lang-sync-inertia@^3.1.1'` and `vendor/bin/sail npm run build`. See the [upstream release notes](https://github.com/eramitgupta/lang-sync-inertia/releases/tag/v3.1.1).

For Inkstream itself, visit the [library repository](https://github.com/catatsumuri/inkstream). For the underlying starter kit, see its [English](https://catatsumuri.github.io/laravel-react-secure-starter-kit/about/) or [Japanese](https://catatsumuri.github.io/laravel-react-secure-starter-kit/ja/about/) documentation.
