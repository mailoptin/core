# Roadmap

Planned work for after the integration branch (PR #179) and Premium's (mailoptin/libsodium #40) are merged.

## Developer tooling

- [ ] Upgrade the build tooling that has major-version updates waiting:
  - `@wordpress/scripts` 24 to 37, in `src/BlockEditor/package.json` (the block editor build)
  - `mjml` 4.15.3 to 5, in `bin/email-blocks/package.json` (the email blocks build)

  Both are dev-only dependencies, and these upgrades clear the remaining Dependabot alerts. Rebuild the bundled assets after each upgrade, and check that the editor and the email output are unchanged.

## Performance

- [x] Split the front-end script `src/assets/js/mailoptin.min.js`, which `RegisterScripts.php` loads wherever an optin can show, so that the spin-to-win wheel, countdown and two-step code load only on pages that use them. Done: `mailoptin-wheel.min.js`, `mailoptin-countdown.min.js` and `mailoptin-twostep.min.js` load only where a campaign uses them.
