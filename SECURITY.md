# Security Policy

## Supported versions

Security fixes are provided for the following release lines of `phoenixpev/anagnosis` and `@phoenixpev/anagnosis`:

| Version | Supported |
| :--- | :--- |
| `2.0.x` | Yes |
| `1.1.x` | Security fixes only |
| `1.0.x` | Security fixes only |
| `< 1.0` | No |

## Reporting a vulnerability

Do not open public GitHub issues for suspected security vulnerabilities.

Instead, report vulnerabilities privately through **GitHub Security Advisories** ("Report a vulnerability" in the repository's **Security** tab).

Please include:

- Affected package (`phoenixpev/anagnosis` or `@phoenixpev/anagnosis`) and version
- Environment details (PHP version, Laravel version, active OCR driver, AI provider configuration, multi-tenant setting)
- Clear reproduction steps or a minimal proof of concept
- Expected impact and any suggested remediation

### Response timeline

- **Acknowledgement:** within 3 business days
- **Initial triage and severity assessment:** within 7 business days
- **Fix and coordinated disclosure:** prioritized by severity, with credit given to the reporter unless anonymity is requested

## Security architecture summary

Anagnosis enforces defense-in-depth defaults across OCR processing, redaction, optional AI assistance, and webhooks:

- **Zero silent egress:** `ocr.ai.default` is `null` by default, so no AI routes or outbound AI calls execute unless explicitly enabled.
- **Server-side AI consent (`HTTP 428`):** external AI providers require a matching SHA-256 consent policy hash (`AiConsentValidator` + `ConsentPolicyHasher`) and block locality downgrades on fallback (`HTTP 403`).
- **Pre-egress data protection:** `->sensitive()` and `->pii()` target fields, redaction zones, and reserved metadata keys are stripped before external AI calls; external vision requests fail closed (`HTTP 422`) unless a matching flattened redacted preview exists.
- **Verified burned-in PDF redaction:** `PdfRedactor` strips overlapping text-stream operators, Form XObject glyphs, annotations, and metadata, then verifies zero surviving glyphs before writing the final output file.
- **Upload, container, and SSRF hardening:** `FileSecurityValidator` enforces magic-byte MIME verification, file-size, megapixel, PDF page limits, and optional `AntivirusScanner` hooks. `DispatchOcrWebhook` enforces HTTPS, DNS-pinned `CURLOPT_RESOLVE`, private/reserved/NAT64 IP rejection, redirect blocking, and HMAC-SHA256 replay-window signing.
- **Fail-closed review and audit gates:** `viewOcrAuditLogs` and `reviewOcrExtractions` fail closed outside `local` and `testing` (and in `multi_tenant` mode) unless defined explicitly by the host application. Four-eyes dual control strictly forbids self-approval (`HTTP 403`).

For full implementation details, threat boundaries, and production configuration checklists, read [docs/security-and-privacy.md](docs/security-and-privacy.md).
