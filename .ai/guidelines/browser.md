# Browser Verification

- For user-visible UI changes, activate the `playwright-cli` skill and verify the affected page with `./bin/playwright` from the project root.
- Use the local Playwright service. If it is stopped, start it with `vendor/bin/sail up -d playwright`. Inside the browser, use `http://localhost/` for the app served on host port 8000.
- If `http://localhost/` refuses the connection while the app is running, `laravel.test` was restarted underneath the Playwright container. Recreate it with `vendor/bin/sail --profile playwright up -d --force-recreate --no-deps playwright`. Stop all services with `vendor/bin/sail --profile playwright stop`.
- Use accessibility snapshots to select elements and exercise the changed interaction. Check desktop and mobile widths for responsive layout changes.
- Wait for `document.fonts.ready` and relevant transitions before taking a screenshot. Save screenshots under `/artifacts/` and inspect the corresponding images in `storage/playwright/` before reporting visual results. Check Japanese text for missing glyphs, wrapping and clipping when present.
- Close sessions you opened after verification. Keep screenshots, logs and authentication state out of Git.
