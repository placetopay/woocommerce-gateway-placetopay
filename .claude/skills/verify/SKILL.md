---
name: verify
description: Verify the plugin end to end in the developer's local WordPress + WooCommerce store against the payment service test environment (approved, rejected, pending, partial, cancelled payments, notifications, cron, stock). Use before committing changes to the payment flow, order statuses, stock or checkout, or when asked to verify, test or check that the payment works.
---

# Verify

The verification map is `VERIFICATION.md`: scenarios, expected results and what the run does to the store.
Read it before running.

## Run

1. Find the local store: use `E2E_WP_PATH` if set, otherwise ask the developer for the WordPress path
   (it must contain `wp-load.php` and have the gateway configured with test credentials).
2. Run, with a timeout of 10 minutes:
   ```bash
   tests/e2e/verify.sh --wp-path=<path>
   ```
   Add `--skip-install` only when the working tree did not change since the last install, and
   `--only=<scenario,...>` to repeat failing scenarios.
3. Read the output and `tests/e2e/.state/report.json`.

## When a check fails

- Open the screenshot of the scenario in `tests/e2e/.state/screenshots/` and the plugin log
  (`wp-content/uploads/wc-logs/` of the store) to find what happened.
- Decide if it is the plugin or the verification (page of the service changed, store configuration).
  Fix the plugin; fix the verification only when it is wrong, and say why.
- Never change an expected result in `VERIFICATION.md` or `tests/e2e/runner/Scenarios.php` to make a
  check pass without the developer agreeing that the new behavior is the correct one.
- Never retry a check until it passes. If it still fails after three rounds of fixes, stop and report
  to the developer with the evidence.

## Report

Tell the developer: store, WordPress, WooCommerce and HPOS of the run, passed/failed/skipped checks, each
failure with its cause and evidence (screenshot path, order id, log line), and what is not covered
(see the last section of `VERIFICATION.md`) that the change touches.
