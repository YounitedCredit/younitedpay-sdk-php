# SDK Invariants — Younited Pay PHP SDK

Rules that must hold for every change, to check **after every change and before every commit**. They
describe the behaviour the SDK (`202ecommerce/younitedpay-sdk`) guarantees to its consumers: business and
functional logic first. Breaking one leads to a logic flaw, and often to a vulnerability. This file is
self-contained: it is the only reference for these rules. Each rule says what must stay true and, in the
*Why* column, what goes wrong when it does not.

A rule is phrased as an invariant: if a change breaks it, the change is not ready to commit. When a rule
cannot be respected (backward compatibility for consumers, for example), write the reason in the commit
message and get a second review.

Rule IDs (`SDK-SEC-xx`) are stable: reference them in commit messages and reviews. The `SEC` prefix is
historical and kept on purpose; it does not limit a rule to security or logical weaknesses. To
change a rule, edit this file in the same commit as the code that needs it.

The SDK is a library: it has no endpoint of its own, but every consumer (PrestaShop, Magento modules)
inherits its defaults. **A safe default in the SDK protects every merchant; an unsafe one exposes all of
them.** Prefer failing closed over staying permissive for backward compatibility.

---

## 1. Webhook verification

`Client::retrieveCallbackResponse()` and `Webhook\Webhook` read attacker-controlled input
(`$_SERVER`, headers, `php://input`). Everything there is untrusted until the signature is verified.

| ID | Rule | Why |
| --- | --- | --- |
| SDK-SEC-01 | **Fail closed on a missing secret.** A secret that is not a non-empty string (`''`, `false`, `null`, non-string) returns 401 before any `hash_hmac`. Never coerce it to `''`. | An HMAC computed with an empty key can be computed by anyone: every forged webhook passes. |
| SDK-SEC-02 | **Compare signatures with `hash_equals()`** on normalised values (`strtolower`, `(string)`), never `==`, `===`, `!==` or `strcmp`. | Non-constant-time comparison leaks the expected signature through timing; `==` adds type juggling. |
| SDK-SEC-03 | **Reject stale webhooks.** The datetime header is checked against a freshness window (default 300 s, `setWebhookMaxAge()`); an unparsable date is rejected. Disabling the check (`0`) is an explicit consumer choice, never the default. Expose the notification id so consumers can de-duplicate. | A captured valid webhook could otherwise be replayed indefinitely (cancel, refund, order events). |
| SDK-SEC-04 | **The signed URL comes from configuration, not from the request.** Use the URL given by the integrator (`setWebhookUrl()` / `Webhook` constructor). Rebuilding it from `$_SERVER['HTTP_HOST']`/`HTTPS` is a deprecated fallback only; no new code path may rely on it. | `HTTP_HOST` is client-controlled and the scheme is wrong behind a TLS-terminating proxy. |
| SDK-SEC-05 | **No payload processing before authentication.** Decoding, hydrating or returning anything derived from the body happens only after the signature and freshness checks succeed; failure responses carry a generic reason, never the payload. | Work or distinct answers before authentication give an oracle and an attack surface to anonymous callers. |

## 2. Credentials and tokens

| ID | Rule | Why |
| --- | --- | --- |
| SDK-SEC-06 | **A token is bound to the credentials and environment it was issued for.** Cache keys include tenant, client id and host (hashed); the per-instance token is tried first. No new code reads or writes a constant shared slot. The legacy `Registry` `'token'` slot stays write-only for backward compatibility and is never read by the SDK. | A shared slot serves merchant A's token to merchant B, or a sandbox token to production, in the same PHP process. |
| SDK-SEC-07 | **Token lifecycle is strict.** Reject a token response without `access_token`, `expires_in` or with a `token_type` other than `Bearer`; apply an expiry skew; drop the cached token on any 401; close the cURL handle on every path; set connect and total timeouts. | A token used past expiry or kept after a 401 fails every call; a leaked handle or missing timeout exhausts workers. |
| SDK-SEC-08 | **The caller's objects are never mutated by the transport.** `sendRequest()` adds headers on a copy (`withHeader()`), never with `setHeaders()` on the caller's request. Re-sending the same object yields exactly one `Authorization` header. | Otherwise the Bearer token stays on the caller's object (logged, serialised, re-sent elsewhere) and headers duplicate on reuse. |
| SDK-SEC-09 | **Secrets never leave through serialisation or debug.** `jsonSerialize()` excludes `headers`/`headerNames`; `__debugInfo()` redacts the token and client secret on `Client` and requests. Any new property holding a secret is added to both. | `json_encode`, `var_dump`, `print_r` and exception traces end up in logs and support tickets. |
| SDK-SEC-10 | **Credentials are sent only to allowlisted `https` hosts.** Before attaching the Bearer token, the target must be `https` and its host in the SDK's allowlist (`api.younited.com`, `sandbox-api.younited.com`, legacy hosts during the retirement window, `login.microsoftonline.com` for the token). Never build a host from consumer input. | A mis-set URI or a typo would ship the merchant's token to an arbitrary host. |
| SDK-SEC-11 | **No real secret in the repository.** Tests, README and examples use placeholders; scratch scripts (`test-*.php`, `*.local.php`, `.env*`) stay ignored; `.gitleaks.toml` and the `secrets.yml` workflow stay active. A committed secret is rotated first, cleaned second. | A secret in a public package is public forever (tags, Packagist archives, forks). |

## 3. Requests, models and environments

| ID | Rule | Why |
| --- | --- | --- |
| SDK-SEC-12 | **Immutable-style methods clone first, then change only the clone.** `setModel()`, `enableSandbox()`, `with*()` never modify `$this`; path templates (`{id}`) are constants, filled on the clone with `rawurlencode()`. An empty id throws. A request never mutates the caller's model (use a clone, e.g. for `setIgnoredProperties`). | Mutating before cloning makes the next call on a reused object target the wrong payment. |
| SDK-SEC-13 | **The return value of a clone-returning method is always used.** `$r = $r->enableSandbox();`, never a bare `$r->enableSandbox();`. Converters (adapters) carry the environment (sandbox flag, tenant, host) over to the new request. | A dropped clone silently sends a sandbox flow to production with production credentials. |
| SDK-SEC-14 | **The environment is explicit.** No new code path may default to production silently; a new request type or adapter must resolve to the same environment as its source / client. | Production-by-default turns a forgotten flag into real credit applications. |
| SDK-SEC-15 | **Hydration assigns business fields only.** `hydrate()` never calls framework setters (`setIgnoredProperties`, anything changing serialisation or routing). Prefer a per-model allowlist. A new setter on a model is a new input accepted from API responses and webhooks: check it is safe to hydrate. | Mass assignment from a webhook or response body can change what the SDK serialises or sends. |
| SDK-SEC-16 | **Remember the reflective serialisation.** Every `getXxx()` on a model is sent to the API as `xxx` unless listed in `$ignoredProperties`. A new getter must be intended as payload; helper getters go in `$ignoredProperties`. | A helper getter silently adds a field, possibly PII or an internal value, to every request. |
| SDK-SEC-17 | **Money and identifiers are validated, not cast.** Amounts: `is_numeric` + decimal regex, bounded, stored as a normalised 2-decimal string (`number_format($v, 2, '.', '')`); the check and the error message agree on the bounds. Ids: non-empty strings. `paymentType`/`installmentCount` validated. Refunds carry an idempotency key (required or generated). | `(float) "12abc"` is `12`; a retried refund without an idempotency key is applied twice. |

## 4. Errors and personal data

| ID | Rule | Why |
| --- | --- | --- |
| SDK-SEC-18 | **No input value or raw body in exception messages or `Error` models.** Messages name the field and the expected format only. The raw body is available only through an explicit accessor (`getRawBody()`) that integrators opt into. Guard `get_class()` against scalars. | Exceptions and error models are logged by consumers; credit applications carry name, birth date, address, phone, email. |
| SDK-SEC-19 | **Branch on the HTTP status before reading the body.** A non-2xx response always yields an `Error` (or an exception), never a success-shaped empty model; only a genuine 2xx empty body (204) is an empty result. Token failures surface their cause (`error`/`error_description`, cURL error) without any secret. | An empty 401/404/500 read as "no offers" or "no payment" hides failures and drives wrong business decisions. |
| SDK-SEC-20 | **Transport errors are typed and secret-free.** Network failures throw `RequestException` with the cURL reason; nothing in the exception (message, attached request) exposes the token or the client secret. | Exceptions travel to logs, monitoring and error pages. |

## 5. Compatibility, dependencies and CI

| ID | Rule | Why |
| --- | --- | --- |
| SDK-SEC-21 | **`src/` runs on PHP 5.6 → 8.x.** No scalar/return types, nullable types, `??`, `<=>`, typed properties, arrow functions, `match`, `private const` (7.1), `[$a, $b] =` destructuring, etc. Types go in PHPDoc (PHPStan level max). `php -l` passes under 5.6, 7.4 and 8.1. | A syntax error at load time takes down every consumer's checkout. |
| SDK-SEC-22 | **Public API changes stay backward compatible or are documented.** A security fix that changes behaviour (fail closed, new exception) is listed in the README/changelog with the consumer action needed; deprecated fallbacks are marked `@deprecated`. | Consumers upgrade through Composer without reading the diff; a silent behaviour change breaks payment flows. |
| SDK-SEC-23 | **No new runtime dependency.** The SDK depends only on `ext-curl` and `ext-json`; `composer validate` stays clean; dev dependencies have explicit constraints. | Every dependency is shipped into every merchant shop and widens the supply-chain surface. |
| SDK-SEC-24 | **CI stays meaningful.** Lint 5.6/7.4/8.1, phpcs, PHPStan, PHPUnit and gitleaks keep running on push; actions are pinned to a commit SHA; no step is weakened to get green. | A green CI that checks nothing gives false assurance; mutable tags let the build change under you. |
| SDK-SEC-25 | **Security fixes ship with a test that fails before the fix** (empty secret, forged/stale signature, token isolation, header immutability, path reuse, error without PII, sandbox carried over, amount validation…). After adding a class, run `composer dump-autoload` (classmap-authoritative). | Without a test, the next refactor reintroduces the bug. |

---

## Pre-commit checklist

Run this on the staged diff (`git diff --cached`). Each item maps to the rules above.

**Automated:**
- [ ] `php -l` passes on every changed file in `src/` with PHP 5.6, 7.4 and 8.1 (`php5.6`, `php7.4`, `php8.1`) — SDK-SEC-21
- [ ] `phpcs -q src` is clean (when available) — SDK-SEC-24
- [ ] `./vendor/bin/phpstan analyse -c .202/phpstan.neon.dist src` is clean at level max (the version pinned in `composer.json`, as in CI) — SDK-SEC-21, SDK-SEC-24
- [ ] `./vendor/bin/phpunit -c .202/phpunit.xml` passes; a new class ⇒ `composer dump-autoload` — SDK-SEC-25
- [ ] `composer validate --no-check-publish` if `composer.json` changed — SDK-SEC-23
- [ ] `gitleaks` on the diff (when available) — SDK-SEC-11

**Review the diff for:**
- [ ] Webhook code → empty secret rejected before `hash_hmac`, `hash_equals`, freshness, configured URL, nothing processed before verification — SDK-SEC-01…05
- [ ] Token / cache code → key bound to tenant + client + host, no read of the legacy `'token'` slot, 401 invalidates, response fields validated — SDK-SEC-06, 07
- [ ] `sendRequest()` / header code → caller's request untouched, `withHeader()` only — SDK-SEC-08
- [ ] New property holding a secret → excluded from `jsonSerialize()`, redacted in `__debugInfo()` — SDK-SEC-09
- [ ] New URI / host / request type → `https`, allowlisted host, environment resolved explicitly — SDK-SEC-10, 14
- [ ] `setModel()` / `enableSandbox()` / `with*()` → clone first, return value used everywhere, `rawurlencode` on ids, empty id throws — SDK-SEC-12, 13
- [ ] New setter or getter on a model → safe to hydrate from untrusted input; getter intended as payload or listed in `$ignoredProperties` — SDK-SEC-15, 16
- [ ] Amount / id setter → validated and normalised, message matches bounds; refund idempotency — SDK-SEC-17
- [ ] Any `throw new …Exception(` or `Error` hydration → no `. $value`, no raw body, no secret — SDK-SEC-18, 20
- [ ] Response parsing → status checked before body — SDK-SEC-19
- [ ] PHP syntax ≤ 5.6 in `src/` — SDK-SEC-21
- [ ] Behaviour change visible to consumers → README / changelog updated, `@deprecated` on fallbacks — SDK-SEC-22
- [ ] No real secret, credential, customer data or non-placeholder host in the diff (tests and README included) — SDK-SEC-11
- [ ] No security data is staged: pentest findings, PoC scripts, reproduction steps (`docs/`). `CLAUDE.md`, `.202/` and `.claude/` may be committed

**Commit:**
- [ ] The message references the rules (`SDK-SEC-xx`) the change touches
