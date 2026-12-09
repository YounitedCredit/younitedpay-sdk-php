# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

## What this is

`202ecommerce/younitedpay-sdk`: a dependency-free PHP SDK (only `ext-curl` and `ext-json`) for the Younited Pay API. The Younited Pay PrestaShop and Magento modules consume it; https://github.com/YounitedCredit/younitedpay-module-prestashop is the reference consumer. The README holds end-to-end usage examples for every endpoint.

**Runtime compatibility:** v3.x must run on **PHP 5.6 through 8.x**. CI lints `src/` with PHP 5.6, 7.4 and 8.1. In `src/`, do not use scalar or return type declarations, nullable types, `??`, `<=>`, typed properties, arrow functions or any other syntax newer than 5.6. Types belong in PHPDoc instead, because PHPStan runs at `level: max`. Use `#[\ReturnTypeWillChange]` on `jsonSerialize()`. Tests are excluded from the 5.6 lint.

## Commands

```bash
composer update --ignore-platform-reqs     # install dev deps (no composer.lock committed; vendor/ is gitignored)
./vendor/bin/phpunit -c .202/phpunit.xml        # full test suite (CI runs it on PHP 7.4)
./vendor/bin/phpunit -c .202/phpunit.xml --filter testName     # single test
./vendor/bin/phpunit -c .202/phpunit.xml .202/tests/Model/BestPriceTest.php
phpcs -q src                               # coding standard (CI)
./vendor/bin/phpstan analyse -c .202/phpstan.neon.dist src                  # static analysis, level max (CI)
php -l path/to/File.php                    # syntax check; use a PHP 5.6 binary to check 5.6 compatibility
```

Autoloading uses a **classmap** (`classmap-authoritative: true`). After adding or renaming a class, run `composer dump-autoload`, or the new class will not be found.

## Architecture

The design is a hand-rolled PSR-7-style HTTP layer with no external HTTP library.

- **`Client`** (`src/Client.php`): `setCredential($id, $secret)->sendRequest($request)`. It gets an Azure AD OAuth token (client-credentials flow against `login.microsoftonline.com/<tenantId>`) and caches it in the process-global `Cache\Registry` singleton under the key `'token'`. It then executes the request with raw cURL and streams the headers and body into a `ResponseBuilder`. The class also contains webhook HMAC verification: `retrieveCallbackResponse($isLegacy)` reads `$_SERVER` and `php://input`.
- **Requests** (`src/Request/`, `src/Request/NewAPI/`): each request is a small subclass of `AbstractRequest` and only sets protected properties:
  - `$requestTarget` (path), `$method`, `$response` (the response class FQCN to hydrate), and `$apiVersion`.
  - **`$apiVersion` selects the API generation.** `'2024-01-01'` (the default) means the legacy API, which uses `Uri\ProductionUri` / `Uri\SandboxUri`. Any other value (for example `'2025-01-01'` on the `NewAPI` requests) switches to `Uri\NewAPI\*` (`api.younited.com/pay`, `sandbox-api.younited.com/pay`). The value is also sent as the `x-api-version` header.
  - `enableSandbox()` and `setModel()` are **immutable-style**: they return a clone, so callers must reassign. `enableSandbox()` also swaps `tenantId` to the sandbox tenant.
  - Typed requests override `setModel()` to reject the wrong model class.
- **Models** (`src/Model/`, `src/Model/NewAPI/`, `src/Model/NewAPI/Request/`): getter/setter POJOs extending `AbstractModel`. Serialization is reflective. `jsonSerialize()` emits every `getXxx()` as key `xxx`, except names listed in `$ignoredProperties`. `hydrate(array)` calls every `setXxx()` whose key is present. Adding a getter therefore changes the JSON payload sent to the API.
- **Responses** (`src/Response/`, `src/Response/NewAPI/`): `DefaultResponse::getInstance($class)` instantiates the class named by the request's `$response`. Each response maps the JSON body to models through `getModel()`. `ErrorResponse` is returned (not thrown) on token failure. Network-level cURL errors throw `Exception\RequestException`.
- **Adapters** (`src/Adapter/`): these are not used inside `src/`. They are a public migration bridge for consumers: they convert a legacy request/model (`InitializeContractRequest`, `BestPriceRequest`) into its new-API equivalent (`CreatePaymentRequest`/`PostPaymentsRequest`, `GetOffersRequest`). They use a property-mapping table (`getModelMapping()`) and `completeDataModel()`. The adapters must carry the sandbox flag over to the new request.
- **Webhooks** (`src/Webhook/Webhook.php`): this is the new-API webhook entry point. It wraps `Client::retrieveCallbackResponse(false)`, verifying the `X-YOUNITED-HMACSHA256-SIGNATURE` header over `url|payload|datetime`, and then hydrates `Model\Webhook\EventNotification`.

## SDK Invariants

`.202/ai/docs/INVARIANTS.md` is the reference for the rules the SDK must always respect (business and functional logic whose violation leads to logic flaws or vulnerabilities): rules `SDK-SEC-01`…`SDK-SEC-25` and a pre-commit checklist. Follow it when writing code. After every change and before every commit, run the `sdk-invariants-precommit` skill (`.claude/skills/sdk-invariants-precommit/`), which applies those rules to the diff.
