# Security hardening: tokens, cookies, consent
Branch: staging. Delivery: local only, no commit, no deploy. Tests: `php artisan test <paths>` (container agro365_mariadb_test, never two runs at once).

## Specs
- S1: changing or resetting a password from any web screen revokes Sanctum tokens, other database sessions and the remember token; the current browser session stays signed in when the user changes their own password.
- S2: linking Google or Apple (web and API) to an existing account whose email is not verified replaces the old password, revokes access and marks the email verified. Verified accounts keep their password.
- S3: Google Tag Manager loads only after the visitor accepts, never on pages whose URL carries a token or email (reset password, account claim, login with email, email verification, disease-alert links). Refusing is as easy as accepting. The cookie policy states the real cookies and durations.
- S4: `/app/open` never redirects or links outside the app host (including backslash and control-character tricks).
- S5: invitation emails link straight to the claim page, so the token never travels in the query string.
- S6: disease alerts that were unsubscribed need a new confirmation; confirming needs a POST; confirmation links expire after 7 days. No migration.
- S7: replacing the signature password requires the login password (or the current signature password), sends an email and is rate limited; report signing is rate limited.
- S8: reset-password and forgot-password screens do not reveal whether an email is registered.

## Tasks
- T1 (S1, S2, S4, S5, S7, S8): delegated writer A (parallel units, context backstop). done, not committed
- T2 (S3, S6): delegated writer B (parallel units, context backstop). done, not committed
- T3: parent merges translations, checks surfaces, runs the combined tests, independent verifier. done, not committed

## Log
- L1: "corrije todo" (2026-12-21), answering the listed serious and medium security findings.
- Decision (parent): S3 uses a consent banner instead of removing analytics.
- 2026-12-21 evidence: independent verifier found no blocker; its API change-password gap was fixed with a test. Open low items: remember-me cookie after self-change, email marked verified on forced-password screens (pre-existing), reset-mail timing.
