# Security and Privacy

Anagnosis is built for environments handling sensitive personal, legal, or financial documents. Every outbound network path, file parser, redaction pipeline, and review action fails closed by default.

## Zero silent egress

- `ocr.ai.default` defaults to `null`. When `null`, Anagnosis instantiates zero AI HTTP clients and makes zero outbound AI network requests.
- `ocr.routes.ai_enabled` defaults to `null` (auto): AI HTTP routes are not even registered unless `ocr.ai.default !== null` or `ocr.routes.ai_enabled === true`.
- `EnsureAiProviderActive` (`ocr.ai.active` middleware) blocks runtime AI requests with `HTTP 404 ai_disabled` when no provider is active, and locks the HTTP `provider` parameter strictly to `ocr.ai.default` unless explicitly allowlisted in `ocr.ai.allowed_providers` (otherwise `HTTP 403 ai_provider_not_allowed`).
- Disable freeform user prompts with `ocr.ai.allow_freeform_prompts => false` (`HTTP 403 ai_freeform_disabled`), restricting users to registered `AiActionRegistry` actions.

## Server-side AI consent (`HTTP 428`)

Every AI provider exposing `requiresConsent: true` (the default for `DataLocality::External`) passes through `AiConsentValidator` before any upstream call or SSE stream begins:

1. `ConsentPolicyHasher::forProvider()` computes a deterministic SHA-256 hash over `schema_version`, `provider`, `provider_name`, `locality`, `requires_consent`, `endpoint_region`, `privacy_policy_url`, and `ocr.ai.consent_disclosure_version` (default `'2026-01'`).
2. `GET /ocr/capabilities` exposes `ai.consent_policy_hash` and `ai.privacy_profile` so `<OcrAiConsentModal>` can show the exact disclosure details.
3. Any request to `POST /ocr/scans/{scan}/ai/assist` (or `POST /ocr/scans/{scan}/ai/compare`) missing `ai_consent_confirmed: true`, a matching `ai_consent_provider`, or a matching `ai_consent_policy_hash` is rejected with `HTTP 428 Precondition Required` (`code: ai_consent_required`, returning `required_provider` and `consent_policy_hash`).
4. Changing `ocr.ai.consent_disclosure_version`, `privacy_policy_url`, or endpoint region rotates the hash immediately, requiring fresh user consent.

## Locality fallback boundary wall

`DataLocality` assigns each trust zone a rank:

- `browser` = `0`
- `local_server` = `1`
- `self_hosted` = `2`
- `external` = `3`

`OcrAiManager::assertFallbackAllowed()` enforces `fallback.trustRank() <= primary.trustRank()`. Configuring `ocr.ai.fallback` to a less private boundary (for example, failing over from `ollama` (`self_hosted`) to `openai` (`external`)) throws `PrivacyBoundaryEscalationException` (`HTTP 403 privacy_boundary_escalation`).

## Pre-egress stripping, PII pseudonymization, and vision redaction gate

Before an outbound request leaves the trust boundary:

1. **Sensitive field and redaction-zone stripping (`SensitivePayloadStripper`):** values extracted into `OcrField::make(...)->sensitive()` or `->pii()` fields, words intersecting active redaction zones, and reserved metadata keys (`sensitive_values`, `redaction_zones`, `pii`, `sensitive`, `pdf_password`, `password`, `api_key`, `token`, `secret`) are deterministically replaced with `[REDACTED]`.
2. **Reversible PII pseudonymization (`PiiPseudonymizer`):** when `pseudonymize_pii: true` (or `ocr.ai.pseudonymize_pii_default = true`), detected personal data spans are replaced consistently across document text and prompt with typed placeholders (`[EMAIL_1]`, `[PHONE_1]`, `[IBAN_1]`, `[CARD_1]`, `[NATIONAL_ID_1]`), sent to the model, and restored in a single `strtr()` pass (including buffered SSE delta restoration). Sensitive/redacted spans are stripped *before* pseudonymization so redacted secrets never enter the restore map.
3. **External vision redaction gate:** `ocr.ai.allow_image_context` defaults to `false`. When enabled and `scope: image_and_text` targets an external or consent-requiring provider on a page with redaction zones, `RunAiAssistAction` checks that a flattened redacted preview exists whose zone hash matches the active redaction zones. Otherwise it fails closed with `HTTP 422 redaction_preview_required`.

## True burned-in PDF redaction (`PdfRedactor`)

Drawing a black box on top of a PDF leaves underlying text selectable in the content stream. `PdfRedactor::redact()` performs destructive redaction and verifies zero leakage before writing the output file:

1. Strips overlapping glyph operators (`Tj`, `TJ`, `'`, `"`) inside page `/Contents` streams and referenced `/Subtype /Form` XObjects (rejecting non-zero `/Rotate` pages or unsupported compressed cross-reference streams rather than silently producing an unsafe file).
2. Appends opaque filled rectangles over redacted regions.
3. Removes PDF annotations whose `/Rect` intersects any redaction box.
4. Scrubs `/Info` and XMP `/Metadata` via `MetadataStripper`.
5. Verifies zero surviving glyphs in an isolated temporary candidate file via three passes: geometric content-stream re-parsing, `PurePhpPdfInspector` token checks, and Poppler `pdftotext -bbox-layout` cross-verification when installed (with strict XML `LIBXML_NONET` and DTD/ENTITY rejection).

If any glyph or annotation survives, `RedactionVerificationFailedException` (`HTTP 500`) is thrown and the output file is withheld.

## Envelope encryption at rest (`EncryptedDiskWrapper`)

`Phoenixpev\Anagnosis\Storage\EncryptedDiskWrapper` wraps any Laravel Flysystem `Filesystem` disk with AES-256-GCM envelope encryption:

- Generates a random 256-bit per-file DEK and 96-bit nonce per `put()`.
- Wraps the DEK with either an injected secret (derived via HKDF-SHA256 `anagnosis-envelope-kek-v1`) or Laravel's `Encrypter` / `app.key`.
- Prepends an `ANAG1` envelope header and binds the normalized storage path as Authenticated Associated Data (AAD) so ciphertext cannot be swapped across paths without failing authentication.
- Wipes key material from memory using `sodium_memzero()` when `ext-sodium` is loaded.

Enable disk encryption configuration via `OCR_ENCRYPT_FILES=true` (`ocr.storage.encrypt_files`), or wrap any disk directly:

```php
use Illuminate\Support\Facades\Storage;
use Phoenixpev\Anagnosis\Storage\EncryptedDiskWrapper;

$encryptedDisk = new EncryptedDiskWrapper(Storage::disk('local'));
$encryptedDisk->put('scans/doc-1.pdf', $pdfBytes);
$decrypted = $encryptedDisk->get('scans/doc-1.pdf');
```

## Upload validation and container extraction

### `FileSecurityValidator`

Runs before any binary, decoder, or OCR driver touches a file:

- Rejects empty files and files exceeding `ocr.limits.max_file_size_kb` (`25600` KB default).
- Verifies true magic bytes via `ext-fileinfo` against `ocr.security.allowed_mime_types` (ignores client extensions and `Content-Type` headers).
- Inspects image dimensions via header-only `getimagesize()` against `ocr.limits.max_image_megapixels` (`50` MP default) without allocating pixel buffers.
- Inspects PDF page count via `PurePhpPdfInspector` against `ocr.limits.max_pdf_pages` (`50` pages default).
- Calls the optional `ocr.security.antivirus_hook` (`Phoenixpev\Anagnosis\Contracts\AntivirusScanner`).

### `ContainerExtractor` (standalone programmatic API)

`Phoenixpev\Anagnosis\Storage\ContainerExtractor` extracts `.zip`, `.eml` (`message/rfc822`), and `.docx` (`word/media/*`, `word/embeddings/*`) containers safely:

- Enforces `ocr.limits.max_container_files` (`25`), `max_container_nesting_depth` (`2`), and `max_container_uncompressed_kb` (`51200`).
- Stream-counts actual decompressed bytes (including skipped `.docx` XML plumbing) and blocks zip bombs exceeding a `100:1` compression ratio or declaring zero compressed size with non-trivial payloads.
- Rejects POSIX symlinks, encrypted archive members, path traversal (`..`, absolute paths, drive letters, control characters), executable/HTML/SVG extensions, excessive MIME part counts, and disallowed magic-byte member MIME types.
- Cleans up extracted temporary files automatically via `withExtracted()` or on any failure.

Note: `CreateScanAction` does not auto-extract uploaded archives; `ocr.security.allow_container_uploads` (`false` by default, also mirrored by `PennantFeatures::CONTAINER_UPLOADS`) acts as your application policy toggle before calling `ContainerExtractor` programmatically.

## Outbound webhook SSRF and signature defenses

`DispatchOcrWebhook` protects outbound webhook delivery with multiple network and cryptographic controls:

- **HTTPS required:** rejects plain `http://` outside `local`/`testing`, embedded credentials (`user:pass@`), backslashes, control characters, and trailing-dot or numeric shorthand IPv4 hostnames.
- **Blocked hosts and IPs:** blocks `localhost`, `.localhost`, `.local`, `.internal`, `metadata`, `metadata.google.internal`, all IPv4/IPv6 private, loopback, link-local, multicast, CGNAT, documentation, benchmarking, discard, Teredo, 6to4, IPv4-mapped/translated, NAT64 well-known (`64:ff9b::/96`), and NAT64 local-use (`64:ff9b:1::/48`) ranges.
- **DNS pinning (`CURLOPT_RESOLVE`):** resolves A/AAAA records once, validates every resolved IP, and pins the validated IP list directly into cURL via `CURLOPT_RESOLVE` to prevent DNS rebinding.
- **No redirects & bounded reads:** disables redirects (`withoutRedirecting()`; HTTP 3xx fails permanently with `webhook_redirect_blocked`), caps response bodies at 4 KB via `CURLOPT_WRITEFUNCTION`, and encrypts per-endpoint secrets before queue serialization (`DispatchOcrWebhook::forEndpoint()`).
- **HMAC-SHA256 signing (`WebhookSigner`):** signs `"{$timestamp}.{$rawBody}"` into `X-Anagnosis-Signature: t=<unix_ts>,v1=<hex_hmac>` alongside `X-Anagnosis-Event` and `X-Anagnosis-Delivery`. Verify incoming webhooks using `WebhookSigner::verify()`, which uses `hash_equals()` and enforces a 300-second replay window by default.

## Access control, four-eyes review, and GDPR

- **IDOR protection (`VerifyScanOwnership`):** every `/scans/{scan}*` route verifies ownership against the authenticated user, resolved `owner_resolver` tenant model, or Tier 1 guest session ID. Signed preview/figure URLs (`signed` middleware) additionally enforce `VerifyScanOwnership`.
- **Fail-closed authorization gates:** `OcrServiceProvider` registers default `viewOcrAuditLogs` and `reviewOcrExtractions` gates that return `false` in `multi_tenant` mode and outside `local`/`testing`. Define explicit gates in your `AppServiceProvider` before deploying Tier 4 or four-eyes review to production:

```php
use Illuminate\Support\Facades\Gate;

Gate::define('viewOcrAuditLogs', fn ($user): bool => $user->hasRole('compliance_auditor'));
Gate::define('reviewOcrExtractions', fn ($user, $extraction): bool => $user->hasRole('ocr_reviewer'));
```

- **Four-eyes dual control (`FourEyesApprovalService` & `FourEyesAction`):** requires a distinct reviewer (`HTTP 403 four_eyes_self_approval_forbidden` / `four_eyes_self_review_forbidden`), checks `reviewOcrExtractions` and the target's `create` authorization, isolates reviewers to the same tenant in `multi_tenant` mode, requires `version_lock` (`HTTP 409 optimistic_lock_conflict`), and blocks bypassing `pending_approval` via `PATCH /extractions/{extraction}` or `POST /extractions/{extraction}/approve` (`HTTP 409 four_eyes_approval_required`).
- **Append-only audit trail (`OcrAuditLog`):** hashes client IP addresses via HMAC-SHA256 (`app.key`), redacts metadata via `LogRedactor`, and throws `\LogicException` on direct `update()` or `delete()`. Only explicit GDPR methods (`anonymizeForGdpr()`, `forceDeleteForGdpr()`) invoked by `GdprManager` can alter rows.
- **GDPR export & erasure (`GdprManager`):** `GET /ocr/gdpr/export` and `POST /ocr/gdpr/erase` cover all installed Tier 2–4 tables, force-delete soft-deleted templates, unlink user references on other tenants' extractions, delete stored files only after DB commit, and anonymize audit logs by default.
- **Zero-server-image mode:** with `driver: 'browser_wasm'` and `ocr.drivers.browser_wasm.allow_zero_server_image_mode = true`, `useOcr` runs `tesseract.js` + `pdfjs-dist` in a Web Worker so raw document images never leave the browser. Setting `syncToServer: true` sends only the extracted `OcrResult` JSON.
- **Debug-only pipeline inspector:** `<OcrPipelineInspector/>` renders nothing unless `:debug-enabled="true"` is explicitly passed alongside a `trace` object, preventing internal engine metadata and stage previews from appearing in production UIs.
- **Log redaction (`LogRedactor`):** scrubs emails, IBANs, payment cards, phone numbers, national IDs, PDF passwords, API keys, and webhook secrets from package logs when `ocr.security.redact_logs` is `true` (default).
