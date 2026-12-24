# Version 0.1.6

The public copy passed PHP syntax checks, 76 behavior checks and 22 API key checks on each of PHP 7.4.33 and 8.5.13 using PHP.wasm. Node.js also passed the syntax check for `assets/admin.js`.

The tests use WordPress stubs and dummy credentials. They make no live API requests. This run did not exercise a live WordPress installation or evaluate generated text. The runtime PHP, JavaScript and CSS match the recovered 0.1.6 plugin.

## Historical notes for version 0.1.1

Validated October 28, 2026.

Passed:

- PHP syntax checks for all plugin PHP files and the isolated test harness using PHP 8.5.10 (PHP.wasm).
- 33 isolated PHP behavior checks on PHP 7.4 and PHP 8.5.10. Coverage includes missing fields, optional filename detection, API response failures/refusals, native image references, nested/synced block handling, private/protected post exclusion, selective updates, quote/backslash preservation, stale suggestions, undo protection, and same-image operation locking.
- JavaScript syntax check with Node.js.
- Admin DOM workflow with jsdom and mocked REST responses: scan without API generation, generate a suggestion, preserve an existing title, edit a description, apply it, and invoke undo from the persistent history section.

Not validated here:

- Activation, database creation, permissions, and media handling inside a real WordPress installation.
- Live OpenAI calls, API project/model availability, billing, or generated prose quality.
- GD/Imagick image resizing and temporary-file behavior on a real host.
- Your theme, page builders, CDN/offloaded media, or full browser layout. The DOM workflow test is not a rendered-browser visual test.

Treat this as a staging candidate. The included `tests/run.php` is a self-contained behavior harness using WordPress stubs, not a WordPress integration test suite. Installation and staging checks are described in `README.md`.

### WordPress staging follow-up for 0.1.1

An isolated WordPress 7.1.3 installation with PHP 8.3.33 and SQLite passed 44 integration checks and 11 Chromium 153 browser checks. Tests used deterministic image/post fixtures and intercepted OpenAI responses at WordPress's HTTP API; no real API calls or charges occurred.

Verified activation/table creation, scanning across post/image batches, supported native usage references, exclusion of private/protected/draft contexts, real GD JPEG resizing, PNG/WebP preparation, strict outbound request format, response caching, malformed/refused/incomplete/rate-limited API responses, preservation of supplied metadata/caption/alt text, stale-write protection, REST permissions/nonces, and persistent browser undo after reload.

The rendered-browser check found that WordPress button styling overrode the HTML hidden attribute. Version 0.1.1 adds a scoped CSS rule to keep hidden controls hidden. No metadata-generation logic changed.

Live OpenAI visual understanding, a MySQL/MariaDB host, and the user's production theme/builders/CDN remain untested. This staging copy is a fresh fixture site, not a clone of a production site.
