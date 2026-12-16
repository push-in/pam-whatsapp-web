# Contributing

Thanks for helping improve PAM WhatsApp Web. Keep changes focused, add tests for behavior changes, and never commit WhatsApp sessions, QR payloads, credentials or generated certification reports containing private conversation data.

## Requirements

- PHP 8.5 or newer, with `ext-mbstring`.
- [PAM](https://pamphp.com/) for the runtime and browser integration scripts. Run `pam doctor` if the runtime or browser setup is not detected.
- Chrome or Chromium for QR, enrollment and authenticated integration scripts.
- Composer dependencies installed with `composer install`.

The Composer commands below also work through PAM as `pam composer <command>`, for example `pam composer test`.

## Local checks

Run the checks relevant to your change before opening a pull request:

```bash
composer test
composer analyse
composer parity:check
```

- `composer test` runs the PHPUnit suite from `phpunit.xml`.
- `composer analyse` runs PHPStan with the project configuration.
- `composer parity:check` runs `bin/parity check --allow-incomplete`. It compares the typed PHP API against the pinned `whatsapp-web.js` declaration contract and reports entries that are not implemented yet. `api-matrix.json` records the mapping and certification state.
- `composer parity:gate` is the strict variant used when every matrix entry must be complete. `composer parity:refresh` updates generated matrix state; inspect and commit only intentional changes.

The parity commands download the pinned upstream declaration and verify its digest. See `CERTIFICATION.md` for the full certification process and `RELEASE.md` for releases.

## WhatsApp integration tests

The unit and static-analysis checks do not need a WhatsApp account. Browser integration and authenticated tests do:

```bash
composer test:integration
PAM_WWEB_AUTH_PATH="$HOME/.local/state/pam-wweb-certification" composer auth:enroll
PAM_WWEB_AUTH_PATH="$HOME/.local/state/pam-wweb-certification" composer test:authenticated
```

`auth:enroll` and `test:authenticated` stop unless `PAM_WWEB_AUTH_PATH` names the profile root. Point it to a directory outside the clone: under the repository, a profile can land somewhere `.gitignore` does not cover.

`auth:enroll` opens a visible Chrome window so you can scan the QR code and persist a dedicated `LocalAuth` profile. Use a test account and a dedicated profile, not a personal production session. Authenticated scenarios may send messages or mutate the configured test data; read `CERTIFICATION.md` and its explicit mutation guards before enabling them.

`.sessions/` and other local authentication profiles must never be committed. Keep QR payloads and certification output out of public issues, pull requests and logs.

## Upstream bridge files

`bin/sync-upstream-bridge` downloads the pinned upstream `Utils.js`, verifies its SHA-256 digest, and atomically restores `resources/upstream/Utils.js`. That file is the browser-side bridge used by this package. The script is tied to the upstream version and commit recorded in the script; updating the upstream pin is a separate, reviewed change that also requires parity and integration verification.

## Pull requests

- Branch from the current default branch and describe the behavior change and tests run.
- Link the issue your change addresses.
- Include the PHP, PAM and browser versions when reporting integration failures.
- Do not include `.sessions/`, vendor directories, caches, QR images or private chat data.
