<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Testing;

use Closure;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Str;
use Phoenixpev\Anagnosis\Contracts\OcrDriver;
use Phoenixpev\Anagnosis\Data\DriverCapabilities;
use Phoenixpev\Anagnosis\Data\OcrDocumentInput;
use Phoenixpev\Anagnosis\Data\OcrOptions;
use Phoenixpev\Anagnosis\Data\OcrPageResult;
use Phoenixpev\Anagnosis\Data\OcrResult;
use Phoenixpev\Anagnosis\Data\PrivacyProfile;
use Phoenixpev\Anagnosis\Enums\DataLocality;
use Phoenixpev\Anagnosis\OcrManager;
use PHPUnit\Framework\Assert;

/**
 * Deterministic in-memory OCR driver fake with assertion helpers.
 *
 * @api
 */
final class OcrFake implements OcrDriver
{
    /** @var list<array{path: string, filename: string, driver: string, profile: string, options: OcrOptions, result: OcrResult, template_id: ?string}> */
    private array $recorded = [];

    /** @var list<string> */
    private array $matchedTemplates = [];

    /** @var array<string, OcrResult> */
    private array $keyedResponses = [];

    private ?OcrResult $defaultResponse = null;

    /** @var (Closure(OcrDocumentInput, OcrOptions): OcrResult)|null */
    private ?Closure $callback = null;

    /**
     * @param  OcrResult|array<string, OcrResult>|Closure(OcrDocumentInput, OcrOptions): OcrResult|null  $responses
     */
    public function __construct(OcrResult|array|Closure|null $responses = null)
    {
        if ($responses instanceof OcrResult) {
            $this->defaultResponse = $responses;
        } elseif ($responses instanceof Closure) {
            $this->callback = $responses;
        } elseif (is_array($responses)) {
            $this->keyedResponses = $responses;
        }
    }

    /**
     * Instantiate and install this fake on the active OcrManager.
     *
     * @param  OcrResult|array<string, OcrResult>|Closure(OcrDocumentInput, OcrOptions): OcrResult|null  $responses
     */
    public static function fake(OcrResult|array|Closure|null $responses = null, ?OcrManager $manager = null): self
    {
        $fake = new self($responses);

        if ($manager !== null) {
            $manager->fake($fake);

            return $fake;
        }

        $app = Facade::getFacadeApplication();
        if ($app !== null && $app->bound(OcrManager::class)) {
            $resolved = $app->make(OcrManager::class);
            if ($resolved instanceof OcrManager) {
                $resolved->fake($fake);
            }
        }

        return $fake;
    }

    public function name(): string
    {
        return 'fake';
    }

    public function privacyProfile(): PrivacyProfile
    {
        return PrivacyProfile::localServer('Fake OCR Driver');
    }

    public function capabilities(): DriverCapabilities
    {
        return new DriverCapabilities(
            available: true,
            locality: DataLocality::LocalServer,
            requiresConsent: false,
            unavailableReason: null,
            supportedMimeTypes: [
                'image/png',
                'image/jpeg',
                'image/webp',
                'image/bmp',
                'image/gif',
                'application/pdf',
            ],
            installedLanguages: ['eng'],
            supportsStreaming: true,
            supportsRegions: true,
        );
    }

    /**
     * @return \Generator<int, OcrPageResult>
     */
    public function scanPages(OcrDocumentInput $input, OcrOptions $options): \Generator
    {
        $result = $this->scan($input, $options);

        foreach ($result->pages as $index => $page) {
            yield $index => $page;
        }
    }

    public function scan(OcrDocumentInput $input, OcrOptions $options): OcrResult
    {
        $result = $this->resolveResult($input, $options);

        $this->recorded[] = [
            'path' => $input->path,
            'filename' => $input->originalFilename,
            'driver' => $result->trace->driver !== 'unknown' ? $result->trace->driver : $this->name(),
            'profile' => $options->profile->value,
            'options' => $options,
            'result' => $result,
            'template_id' => $result->templateMatch?->appliedTemplateId ?? $options->templateId,
        ];

        if ($result->templateMatch?->appliedTemplateId !== null) {
            $this->matchedTemplates[] = $result->templateMatch->appliedTemplateId;
        }

        return $result;
    }

    public function recordTemplateMatch(string $templateIdOrSlug): self
    {
        $this->matchedTemplates[] = $templateIdOrSlug;

        return $this;
    }

    /**
     * @return list<array{path: string, filename: string, driver: string, profile: string, options: OcrOptions, result: OcrResult, template_id: ?string}>
     */
    public function recorded(): array
    {
        return $this->recorded;
    }

    /**
     * @param  string|Closure(array{path: string, filename: string, driver: string, profile: string, options: OcrOptions, result: OcrResult, template_id: ?string}): bool|null  $matcher
     */
    public function assertScanned(string|Closure|null $matcher = null): self
    {
        if ($matcher === null) {
            Assert::assertNotEmpty($this->recorded, 'Expected at least one OCR scan, but none were recorded.');

            return $this;
        }

        if (is_string($matcher)) {
            $found = array_filter(
                $this->recorded,
                static fn (array $entry): bool => $entry['filename'] === $matcher
                    || $entry['path'] === $matcher
                    || basename($entry['path']) === $matcher,
            );

            Assert::assertNotEmpty($found, "Expected OCR scan matching [{$matcher}], but none were recorded.");

            return $this;
        }

        $found = array_filter($this->recorded, $matcher);
        Assert::assertNotEmpty($found, 'Expected at least one OCR scan matching the provided predicate.');

        return $this;
    }

    public function assertNothingScanned(): self
    {
        Assert::assertEmpty($this->recorded, 'Expected no OCR scans to be recorded, but '.count($this->recorded).' occurred.');

        return $this;
    }

    public function assertScannedTimes(int $expected): self
    {
        Assert::assertCount($expected, $this->recorded, "Expected {$expected} OCR scan(s), but ".count($this->recorded).' occurred.');

        return $this;
    }

    public function assertDriverUsed(string $driver): self
    {
        $found = array_filter(
            $this->recorded,
            static fn (array $entry): bool => $entry['driver'] === $driver,
        );

        Assert::assertNotEmpty($found, "Expected OCR driver [{$driver}] to be used, but it was not recorded.");

        return $this;
    }

    public function assertTemplateMatched(string $templateIdOrSlug): self
    {
        Assert::assertContains(
            $templateIdOrSlug,
            $this->matchedTemplates,
            "Expected template [{$templateIdOrSlug}] to be matched, but it was not.",
        );

        return $this;
    }

    private function resolveResult(OcrDocumentInput $input, OcrOptions $options): OcrResult
    {
        if ($this->callback !== null) {
            return ($this->callback)($input, $options);
        }

        $lookupKeys = array_filter([
            $options->fixtureKey,
            $input->originalFilename,
            Str::slug(pathinfo($input->originalFilename, PATHINFO_FILENAME)),
            $input->fileHash !== '' ? $input->fileHash : null,
            '_default',
            '*',
        ], static fn (?string $key): bool => $key !== null && $key !== '');

        foreach ($lookupKeys as $key) {
            if (isset($this->keyedResponses[$key])) {
                return $this->keyedResponses[$key];
            }
        }

        return $this->defaultResponse ?? OcrResult::mock(
            text: 'FAKE OCR RESULT',
            driver: $this->name(),
            fileHash: $input->fileHash,
        );
    }
}
