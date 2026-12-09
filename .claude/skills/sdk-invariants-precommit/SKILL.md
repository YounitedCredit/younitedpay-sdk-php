---
name: sdk-invariants-precommit
description: Check the current change in the Younited Pay PHP SDK (202ecommerce/younitedpay-sdk) against its invariants (.202/ai/docs/INVARIANTS.md, rules SDK-SEC-01…SDK-SEC-25) before committing, or the unpushed commits / a given commit range when nothing is pending. Use after finishing a development in the SDK, before any git commit in the SDK, or when asked to "check invariants", "check security", "pre-commit check" or "vérifier avant commit" on the SDK.
---

# SDK invariants pre-commit check

The rules live in `.202/ai/docs/INVARIANTS.md` (rules `SDK-SEC-01`…`SDK-SEC-25` and a
checklist). This skill applies them to the pending change. Do not restate or reinvent the
rules: read that file first. All paths below are relative to the SDK root
(`vendor/202ecommerce/younitedpay-sdk/`, its own git repository).

## Steps

1. **Read** `.202/ai/docs/INVARIANTS.md` in full.

2. **Scope the change.** Run git from the SDK root. Use `git diff --cached` if something is staged,
   otherwise `git diff` plus untracked files from `git status --porcelain`. List the changed files.
   Ignore `vendor/`, `.202/`, `.claude/` and `CLAUDE.md` for the code review (they may be committed). Flag as
   **blocking** any staged security data: pentest findings, PoC scripts or reproduction steps (`docs/`).

   **Explicit target.** If the user names a commit, a range or a branch (`HEAD`, `HEAD~3..HEAD`,
   `develop..HEAD`, a SHA), review that instead: `git log --oneline <range>` and `git diff <range>`
   (`git show <sha>` for a single commit). Read files at that revision with `git show <rev>:<path>` when
   the working tree differs.

   **Nothing pending.** If there is no staged or unstaged change outside the ignored paths and no target
   was given, do not stop with an empty report. Say so in one line, then review the commits not yet
   merged into the main branch: `develop..HEAD` (fall back to `HEAD~1..HEAD`, the last commit, when that
   range is empty or `develop` does not exist). State the reviewed range at the top of the report. The
   verdict then reads `OK TO PUSH` / `NOT READY` instead of `READY TO COMMIT`, and the commit-message
   hint becomes a suggestion for amending or for the PR description.

3. **Run the automated checks** (report failures with their output; do not "fix" by weakening checks;
   say "not available" when a tool is missing instead of skipping silently):
   - `php5.6 -l`, `php7.4 -l`, `php8.1 -l` on every changed `.php` file in `src/` (tests: 7.4 and 8.1 only)
   - `phpcs -q src` if installed (`command -v`, or `vendor/bin/`), and `./vendor/bin/phpstan analyse -c .202/phpstan.neon.dist src` (the pinned version CI runs)
   - `./vendor/bin/phpunit -c .202/phpunit.xml` if `vendor/bin/phpunit` exists; otherwise say that
     `composer update --ignore-platform-reqs` is needed and whether the change needs a test run (SDK-SEC-25)
   - if a class was added or renamed: check it is in `vendor/composer/autoload_classmap.php`
     (else `composer dump-autoload`)
   - if `composer.json` changed: `composer validate --no-check-publish`
   - `gitleaks protect --staged` (or `gitleaks detect --no-git` on the changed files) if installed

4. **Grep the added lines** (`+` lines of the diff) for these signals, then read the surrounding code to
   decide whether the rule is actually broken (a hit is a lead, not a verdict):

   | Signal in added lines | Rules |
   | --- | --- |
   | `clientSecret`, `hash_hmac`, `retrieveCallbackResponse`, `Webhook(`, `SIGNATURE`, `DATETIME` | SDK-SEC-01, 02, 03, 05 |
   | `==`, `===`, `!==`, `strcmp` near a signature, secret or token | SDK-SEC-02 |
   | `$_SERVER`, `HTTP_HOST`, `REQUEST_URI`, `HTTPS`, `php://input`, `getallheaders` | SDK-SEC-04, 05 |
   | `Registry::getInstance()`, `'token'`, `getItem(`, `setTokenCache`, `expires_in`, `access_token` | SDK-SEC-06, 07 |
   | `curl_init`, `curl_close`, `CURLOPT_`, missing timeout | SDK-SEC-07, 10 |
   | `setHeaders(`, `$request->` mutated inside `Client`, `Authorization` | SDK-SEC-08 |
   | new private/protected property holding a secret/token, `jsonSerialize`, `__debugInfo`, `get_object_vars` | SDK-SEC-09 |
   | `http://`, new host string, `Uri` classes, `CURLOPT_URL` | SDK-SEC-10, 14 |
   | anything that looks like a real secret, token, `Q~`, JWT `eyJ`, email, phone, IBAN, non-placeholder host | SDK-SEC-11 |
   | `function setModel`, `requestTarget`, `{id}`, `urlencode(`, `$this->` assignment in a `with*`/`set*` that should clone | SDK-SEC-12 |
   | a bare `->enableSandbox();` / `->setModel(…);` / `->with…(…);` statement whose result is not assigned; `Adapter/` changes | SDK-SEC-13, 14 |
   | `function hydrate`, new `public function set…` on a model | SDK-SEC-15 |
   | new `public function get…` on a model, `ignoredProperties` | SDK-SEC-16 |
   | `(float)`, `(int)` on amounts, `Amount`, `Price`, `idempotency`, `paymentId`, `installmentCount` | SDK-SEC-17 |
   | `throw new` with `.` concatenation of a variable, `get_class(`, `getMessage()`, `Error())->hydrate` | SDK-SEC-18, 20 |
   | `getModel(`, `json_decode(` in `Response/`, `getStatusCode` | SDK-SEC-19 |
   | `??`, `<=>`, `fn(`, `?string`, `: void`, `: string`, typed properties, scalar type hints, `match(`, `private const`, `...` spread on string keys | SDK-SEC-21 |
   | public method signature changed or removed, behaviour now fails closed | SDK-SEC-22 |
   | `require` in `composer.json` | SDK-SEC-23 |
   | `.github/workflows/`, `.gitleaks.toml`, `.202/phpstan.neon.dist`, `.202/phpunit.xml` changes | SDK-SEC-24 |

5. **Walk the "Review the diff for" checklist** in the invariants and mark each item as OK, N/A, or
   VIOLATION with `file:line`. A violation in code the diff does not touch or worsen is **pre-existing**
   (report it, not blocking).

6. **Report**, in the user's language:
   - **Blocking:** confirmed violations introduced or worsened by the diff, each with the rule ID,
     `file:line`, why it breaks the rule and the minimal fix (PHP 5.6-compatible).
   - **Pre-existing:** violations near the diff that it does not introduce or worsen, with the rule ID.
   - **To verify:** leads you could not settle from the code alone (needs a test, runtime or consumer check).
   - **Automated checks:** pass / fail / not available per command.
   - **Commit message hint:** the `SDK-SEC-xx` rules the change touches.
   - Verdict: `READY TO COMMIT` (pending change) or `OK TO PUSH` (reviewed commits), or `NOT READY`
     (any blocking item ⇒ not ready).

## Constraints

- Read-only: do not edit code, stage, or commit unless the user asks you to fix what you found.
- If a rule seems wrong for the change, say so and propose an update to
  `.202/ai/docs/INVARIANTS.md` rather than silently skipping it.
