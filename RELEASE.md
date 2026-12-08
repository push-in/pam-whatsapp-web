# Release checklist

PAM WhatsApp Web lives in its own repository, `push-in/pam-whatsapp-web`, and
is published to Packagist as `pushinbr/pam-whatsapp-web` from its version tags.
It targets PHP 8.5+ and the immutable `whatsapp-web.js` 1.34.7 commit recorded
in `api-matrix.json`.

## Before tagging

1. Any `pushinbr/pam-browser` version that `composer.json` requires must already
   be installable from Packagist.
2. Use PHP 8.5, Chrome or Chromium, PAM, and a dedicated WhatsApp test account.
   Enroll its isolated profile before certification:

   ```bash
   PAM_WWEB_AUTH_PATH=/secure/pam-whatsapp-profile \
     pam tests/integration/enroll.php
   ```
3. Generate deterministic evidence:

   ```bash
   PAM_WWEB_CONTRACT_CERTIFICATION_REPORT=/secure/reports/contracts.json \
     pam tests/integration/contracts.php
   ```

4. Run the authenticated suite with every applicable fixture and explicit
   mutation guard documented in `CERTIFICATION.md`:

   ```bash
   PAM_WWEB_CERTIFICATION_REPORT=/secure/reports/authenticated.json \
     pam tests/integration/authenticated.php
   ```

5. Inspect both reports. No required check may be failed or skipped. Promote
   their evidence and require strict 751/751 parity:

   ```bash
   php bin/parity certify /secure/reports/contracts.json
   php bin/parity certify /secure/reports/authenticated.json
   composer parity:gate
   ```

6. Run the complete package gates from a clean commit:

   ```bash
   composer validate --strict
   composer analyse
   composer test
   composer test:legacy
   php tests/integration/contracts.php
   composer test:integration
   ```

A patch release that changes neither `api-matrix.json` nor
`supported-features.json` may skip steps 2 to 5 when no dedicated test account
is available. Its changelog entry must say so and keep the parity of the last
certified version; the QR flow and the contract suite still have to pass.

## Publish

1. Move the `Unreleased` entries of `CHANGELOG.md` under a dated
   `## X.Y.Z - YYYY-MM-DD` heading and merge that commit into `main` through a
   pull request with green CI.
2. Tag that exact commit with an annotated tag and publish the GitHub release
   with the changelog section as its notes:

   ```bash
   git tag -a vX.Y.Z -m "PAM WhatsApp Web vX.Y.Z" <commit>
   git push origin vX.Y.Z
   gh release create vX.Y.Z -R push-in/pam-whatsapp-web \
     --title "PAM WhatsApp Web vX.Y.Z" --notes-file <changelog section>
   ```
3. Confirm the version at
   `https://repo.packagist.org/p2/pushinbr/pam-whatsapp-web.json`, then install
   it in an empty directory (`composer require pushinbr/pam-whatsapp-web:X.Y.Z`).
   Tags are immutable: never move or reuse one; fix a bad release with a new
   patch version.
