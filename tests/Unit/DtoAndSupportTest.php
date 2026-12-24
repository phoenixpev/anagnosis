<?php

declare(strict_types=1);

use Phoenixpev\Anagnosis\Data\BoundingBox;
use Phoenixpev\Anagnosis\Data\OcrResult;
use Phoenixpev\Anagnosis\Data\OcrWord;
use Phoenixpev\Anagnosis\Data\PrivacyProfile;
use Phoenixpev\Anagnosis\Enums\DataLocality;
use Phoenixpev\Anagnosis\Support\ConsentPolicyHasher;
use Phoenixpev\Anagnosis\Support\LogRedactor;
use Phoenixpev\Anagnosis\Support\PiiDetector;

it('orders DataLocality trust ranks strictly and derives default consent rules', function (): void {
    expect(DataLocality::Browser->trustRank())->toBe(0);
    expect(DataLocality::LocalServer->trustRank())->toBe(1);
    expect(DataLocality::SelfHosted->trustRank())->toBe(2);
    expect(DataLocality::External->trustRank())->toBe(3);

    expect(DataLocality::Browser->defaultRequiresConsent())->toBeFalse();
    expect(DataLocality::LocalServer->defaultRequiresConsent())->toBeFalse();
    expect(DataLocality::SelfHosted->defaultRequiresConsent())->toBeFalse();
    expect(DataLocality::External->defaultRequiresConsent())->toBeTrue();
});

it('prevents PrivacyProfile fallback from weakening trust rank or introducing consent', function (): void {
    $browser = PrivacyProfile::browser();
    $local = PrivacyProfile::localServer();
    $selfHosted = new PrivacyProfile('Ollama', DataLocality::SelfHosted, false, 'Local VPC');
    $selfHostedConsent = new PrivacyProfile('Guarded VPC', DataLocality::SelfHosted, true, 'EU VPC');
    $external = new PrivacyProfile('Cloud AI', DataLocality::External, true, 'US');

    expect($local->canFallbackTo($browser))->toBeTrue();
    expect($selfHosted->canFallbackTo($local))->toBeTrue();
    expect($external->canFallbackTo($selfHosted))->toBeTrue();
    expect($external->canFallbackTo($external))->toBeTrue();

    expect($browser->canFallbackTo($local))->toBeFalse();
    expect($local->canFallbackTo($selfHosted))->toBeFalse();
    expect($selfHosted->canFallbackTo($external))->toBeFalse();
    expect($selfHosted->canFallbackTo($selfHostedConsent))->toBeFalse();

    $roundTripped = PrivacyProfile::fromArray($external->toArray());
    expect($roundTripped->toArray())->toBe($external->toArray());
});

it('performs normalized geometry operations and pixel conversions on BoundingBox', function (): void {
    $a = new BoundingBox(0.10, 0.20, 0.40, 0.30);
    $b = new BoundingBox(0.30, 0.30, 0.40, 0.30);

    expect($a->right())->toEqualWithDelta(0.50, 0.0001);
    expect($a->bottom())->toEqualWithDelta(0.50, 0.0001);
    expect($a->centerX())->toEqualWithDelta(0.30, 0.0001);
    expect($a->centerY())->toEqualWithDelta(0.35, 0.0001);
    expect($a->area())->toEqualWithDelta(0.12, 0.0001);
    expect($a->isNormalized())->toBeTrue();
    expect($a->containsPoint(0.25, 0.35))->toBeTrue();
    expect($a->containsPoint(0.90, 0.90))->toBeFalse();

    expect($a->intersects($b))->toBeTrue();
    expect($a->intersectionArea($b))->toEqualWithDelta(0.04, 0.0001);
    expect($a->iou($b))->toEqualWithDelta(0.04 / 0.20, 0.0001);

    $union = $a->union($b);
    expect($union->x)->toEqualWithDelta(0.10, 0.0001);
    expect($union->y)->toEqualWithDelta(0.20, 0.0001);
    expect($union->right())->toEqualWithDelta(0.70, 0.0001);
    expect($union->bottom())->toEqualWithDelta(0.60, 0.0001);

    $clamped = (new BoundingBox(-0.2, 0.9, 1.5, 0.5))->clamp();
    expect($clamped->isNormalized())->toBeTrue();
    expect($clamped->x)->toBe(0.0);
    expect($clamped->right())->toBe(1.0);
    expect($clamped->bottom())->toBe(1.0);

    $shifted = (new BoundingBox(0.1, 0.1, 0.2, 0.1))->shift(0.05, -0.02, 1.0, 1.0);
    expect($shifted->x)->toEqualWithDelta(0.15, 0.0001);
    expect($shifted->y)->toEqualWithDelta(0.08, 0.0001);

    $pixels = $a->toPixels(1000, 2000);
    expect($pixels)->toBe(['x' => 100, 'y' => 400, 'w' => 400, 'h' => 600]);

    $normalizedBack = BoundingBox::fromPixels(100, 400, 400, 600, 1000, 2000);
    expect($normalizedBack->toArray())->toBe($a->toArray());

    expect(static fn (): BoundingBox => new BoundingBox(0.0, 0.0, 0.0, 0.0))
        ->not->toThrow(InvalidArgumentException::class);
    expect(static fn (): BoundingBox => BoundingBox::fromPixels(0, 0, 10, 10, 0, 100))
        ->toThrow(InvalidArgumentException::class);
    expect((new BoundingBox(0.8, 0.2, 0.5, 0.1))->isNormalized())->toBeFalse();
});

it('round-trips OcrResult::mock() through toArray() and fromArray()', function (): void {
    $word = new OcrWord(
        text: 'HEADER',
        confidence: 0.94,
        bbox: new BoundingBox(0.05, 0.06, 0.20, 0.03),
        isBoldEstimate: true,
        fontSizeEstimate: 18.0,
    );

    $original = OcrResult::mock(
        text: 'HEADER LINE',
        confidence: 0.94,
        words: [$word],
        id: 'scan-roundtrip-1',
        driver: 'fixture',
        locality: DataLocality::LocalServer,
        markdown: "# HEADER\nLINE",
        extractedFields: ['reference' => 'REF-001'],
    );

    $serialized = $original->toArray();
    $restored = OcrResult::fromArray($serialized);

    expect($restored->toArray())->toBe($serialized);
    expect($restored->id)->toBe('scan-roundtrip-1');
    expect($restored->allWords())->toHaveCount(1);
    expect($restored->page(1))->not->toBeNull();
    expect($restored->page(99))->toBeNull();

    // Flat fixture word coordinates (x, y, w, h) must also deserialize properly.
    $flatWord = OcrWord::fromArray([
        'text' => 'FLAT',
        'confidence' => 0.88,
        'x' => 0.1,
        'y' => 0.2,
        'w' => 0.3,
        'h' => 0.04,
    ]);
    expect($flatWord->bbox->toArray())->toBe(['x' => 0.1, 'y' => 0.2, 'w' => 0.3, 'h' => 0.04]);
});

it('computes deterministic SHA-256 consent policy hashes and verifies via hash_equals', function (): void {
    $profile = new PrivacyProfile(
        providerName: 'Mock External AI (Sandbox)',
        locality: DataLocality::External,
        requiresConsent: true,
        endpointRegion: 'Local Mock Sandbox',
        privacyPolicyUrl: 'https://example.test/privacy',
    );

    $expectedPayload = [
        'schema_version' => 1,
        'provider' => 'fake',
        'provider_name' => 'Mock External AI (Sandbox)',
        'locality' => 'external',
        'requires_consent' => true,
        'endpoint_region' => 'Local Mock Sandbox',
        'privacy_policy_url' => 'https://example.test/privacy',
        'disclosure_version' => '2026-01',
    ];
    $expectedHash = hash(
        'sha256',
        json_encode($expectedPayload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
    );

    $actualHash = ConsentPolicyHasher::forProvider('fake', $profile, null, '2026-01');

    expect($actualHash)->toBe($expectedHash);
    expect(strlen($actualHash))->toBe(64);
    expect(ConsentPolicyHasher::verify('fake', $profile, $actualHash, null, '2026-01'))->toBeTrue();
    expect(ConsentPolicyHasher::verify('fake', $profile, '', null, '2026-01'))->toBeFalse();
    expect(ConsentPolicyHasher::verify('fake', $profile, str_repeat('a', 64), null, '2026-01'))->toBeFalse();
    // Changing disclosure version must invalidate old hash.
    expect(ConsentPolicyHasher::verify('fake', $profile, $actualHash, null, '2026-02'))->toBeFalse();
});

it('detects IBAN, Luhn cards, email, SSN, NINO, and phone numbers while ignoring dates and masking output', function (): void {
    $detector = new PiiDetector;

    expect(PiiDetector::isValidIban('DE89 3704 0044 0532 0130 00'))->toBeTrue();
    expect(PiiDetector::isValidIban('GB29 NWBK 6016 1331 9268 19'))->toBeTrue();
    expect(PiiDetector::isValidIban('DE00 3704 0044 0532 0130 00'))->toBeFalse();
    expect(PiiDetector::isValidIban('GB00EXMP00000000001234'))->toBeFalse();

    expect(PiiDetector::isValidLuhn('4532 0151 1283 0366'))->toBeTrue();
    expect(PiiDetector::isValidLuhn('4532 0151 1283 0367'))->toBeFalse();
    expect(PiiDetector::isValidLuhn('0000000000000000'))->toBeFalse();

    $sampleText = implode("\n", [
        'IBAN: DE89 3704 0044 0532 0130 00',
        'Card: 4532 0151 1283 0366',
        'Email: jordan.taylor@example.test',
        'SSN: 123-45-6789',
        'Invalid SSN: 000-45-6789',
        'Invalid SSN 2: 666-45-6789',
        'NINO: AB 12 34 56 C',
        'Invalid NINO: GB 12 34 56 C',
        'Phone: +44 20 7946 0958',
        'Local Phone: (555) 234-5678',
        'Date ISO: 2026-12-24',
        'Date EU: 24-12-2026',
        'Date Dot: 24.12.2026',
    ]);

    $findings = $detector->detect($sampleText, 2);
    $types = array_map(static fn ($f): string => $f->type, $findings);

    expect($types)->toContain('iban', 'payment_card', 'email', 'national_id', 'phone');
    expect($findings)->toHaveCount(7);
    expect($findings[0]->page)->toBe(2);

    $previews = implode(' ', array_map(static fn ($f): string => $f->matchPreview, $findings));
    expect($previews)
        ->not->toContain('3704004405320130')
        ->not->toContain('4532 0151 1283')
        ->not->toContain('jordan.taylor@example.test')
        ->not->toContain('123-45-6789')
        ->not->toContain('AB123456C')
        ->not->toContain('20 7946 0958');

    // Pure dates must yield zero PII findings.
    expect($detector->detect('Issued 2026-12-24, Due 24-12-2026, Alt 24.12.2026'))->toBe([]);
    expect($detector->detect(''))->toBe([]);
});

it('redacts sensitive keys, secrets, base64 payloads, and inline PII in LogRedactor', function (): void {
    $redactor = new LogRedactor;

    $raw = [
        'scan_id' => 'scan-1',
        'pdf_password' => 'super-secret-pwd',
        'api_key' => 'sk-1234567890abcdefghijklmnop',
        'Authorization' => 'Bearer eyJhbGciOiJIUzI1NiJ9.payload',
        'ocr_text' => 'Full raw extracted document text',
        'nested' => [
            'prompt' => 'Summarize this',
            'x-api-key' => 'header-secret',
            'note' => 'Contact alice@example.test with Bearer my-token-value and data:image/png;base64,iVBORw0KGgoAAA==',
            'google_key' => 'AIzaSyA1234567890abcdefghij',
            'openai_key' => 'sk-ant-api03-1234567890abcdef',
        ],
    ];

    $sanitized = $redactor->redact($raw);

    expect($sanitized['scan_id'])->toBe('scan-1');
    expect($sanitized['pdf_password'])->toBe(LogRedactor::REDACTED);
    expect($sanitized['api_key'])->toBe(LogRedactor::REDACTED);
    expect($sanitized['Authorization'])->toBe(LogRedactor::REDACTED);
    expect($sanitized['ocr_text'])->toBe(LogRedactor::REDACTED);
    expect($sanitized['nested']['prompt'])->toBe(LogRedactor::REDACTED);
    expect($sanitized['nested']['x-api-key'])->toBe(LogRedactor::REDACTED);
    expect($sanitized['nested']['note'])
        ->toContain('[REDACTED_EMAIL]')
        ->toContain('Bearer '.LogRedactor::REDACTED)
        ->toContain('[REDACTED_BASE64]')
        ->not->toContain('alice@example.test')
        ->not->toContain('my-token-value')
        ->not->toContain('iVBORw0KGgoAAA==');
    expect($sanitized['nested']['google_key'])->toBe(LogRedactor::REDACTED);
    expect($sanitized['nested']['openai_key'])->toBe(LogRedactor::REDACTED);
});
