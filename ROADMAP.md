# Roadmap

Planned work for after the integration branch (PR #179) and Premium's (mailoptin/libsodium #40) are merged.

## Developer tooling

- [x] Upgrade the build tooling that has major-version updates waiting:
  - `@wordpress/scripts` 24 to 37, in `src/BlockEditor/package.json` (the block editor build)
  - `mjml` 4.15.3 to 5, in `bin/email-blocks/package.json` (the email blocks build)

  Both are dev-only dependencies, and these upgrades clear the remaining Dependabot alerts. Rebuild the bundled assets after each upgrade, and check that the editor and the email output are unchanged.

  Done: `@wordpress/scripts` 37.3.0 and `mjml` 5.4.1. `src/BlockEditor/babel.config.js` keeps JSX compiled to `createElement` from `react`, so the block still loads on WordPress before 6.6. MJML 5 rounds the columns' Outlook cell widths to whole pixels, and `Columns.php` fills them in the same way, except where rounding would make them wider than the section (three columns in 530px would be 3 x 177): then they are rounded down. Everything else in the emails is unchanged.

## Performance

- [x] Split the front-end script `src/assets/js/mailoptin.min.js`, which `RegisterScripts.php` loads wherever an optin can show, so that the spin-to-win wheel, countdown and two-step code load only on pages that use them. Done: `mailoptin-wheel.min.js`, `mailoptin-countdown.min.js` and `mailoptin-twostep.min.js` load only where a campaign uses them.
