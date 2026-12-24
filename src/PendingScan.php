<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis;

use Illuminate\Http\UploadedFile;
use Phoenixpev\Anagnosis\Contracts\OcrDriver;
use Phoenixpev\Anagnosis\Data\BoundingBox;
use Phoenixpev\Anagnosis\Data\OcrDocumentInput;
use Phoenixpev\Anagnosis\Data\OcrOptions;
use Phoenixpev\Anagnosis\Data\OcrPageResult;
use Phoenixpev\Anagnosis\Data\OcrResult;
use Phoenixpev\Anagnosis\Enums\OcrProfile;
use Phoenixpev\Anagnosis\Enums\PdfTextLayerMode;
use Phoenixpev\Anagnosis\Exceptions\SecurityViolationException;
use Phoenixpev\Anagnosis\Storage\FileSecurityValidator;
use Phoenixpev\Anagnosis\Support\LogRedactor;

/**
 * Immutable fluent scan builder returned by OcrManager::driver().
 * Safe across Laravel Octane workers because every chained call returns a new instance.
 *
 * @api
 */
final readonly class PendingScan
{
    public function __construct(
        private OcrDriver $driver,
        private OcrOptions $options = new OcrOptions,
        private ?string $pdfPassword = null,
        private ?FileSecurityValidator $securityValidator = null,
    ) {}

    public function usingProfile(OcrProfile|string $profile): self
    {
        $resolved = $profile instanceof OcrProfile ? $profile : OcrProfile::from($profile);

        return $this->withOptions(new OcrOptions(
            profile: $resolved,
            languages: $this->options->languages,
            pdfTextLayerMode: $this->options->pdfTextLayerMode,
            fixtureKey: $this->options->fixtureKey,
            maxPages: $this->options->maxPages,
            maxMegapixels: $this->options->maxMegapixels,
            dpi: $this->options->dpi,
            oem: $this->options->oem,
            psm: $this->options->psm,
            useCache: $this->options->useCache,
            deferred: $this->options->deferred,
            targetKey: $this->options->targetKey,
            templateId: $this->options->templateId,
            pageNumbers: $this->options->pageNumbers,
            region: $this->options->region,
            preprocessOverrides: $this->options->preprocessOverrides,
            userWordsPath: $this->options->userWordsPath,
            userPatternsPath: $this->options->userPatternsPath,
            customOptions: $this->options->customOptions,
        ));
    }

    /**
     * @param  list<string>  $languages
     */
    public function languages(array $languages): self
    {
        return $this->withOptions(new OcrOptions(
            profile: $this->options->profile,
            languages: array_values($languages),
            pdfTextLayerMode: $this->options->pdfTextLayerMode,
            fixtureKey: $this->options->fixtureKey,
            maxPages: $this->options->maxPages,
            maxMegapixels: $this->options->maxMegapixels,
            dpi: $this->options->dpi,
            oem: $this->options->oem,
            psm: $this->options->psm,
            useCache: $this->options->useCache,
            deferred: $this->options->deferred,
            targetKey: $this->options->targetKey,
            templateId: $this->options->templateId,
            pageNumbers: $this->options->pageNumbers,
            region: $this->options->region,
            preprocessOverrides: $this->options->preprocessOverrides,
            userWordsPath: $this->options->userWordsPath,
            userPatternsPath: $this->options->userPatternsPath,
            customOptions: $this->options->customOptions,
        ));
    }

    public function pdfTextLayerMode(PdfTextLayerMode|string $mode): self
    {
        $resolved = $mode instanceof PdfTextLayerMode ? $mode : PdfTextLayerMode::from($mode);

        return $this->withOptions(new OcrOptions(
            profile: $this->options->profile,
            languages: $this->options->languages,
            pdfTextLayerMode: $resolved,
            fixtureKey: $this->options->fixtureKey,
            maxPages: $this->options->maxPages,
            maxMegapixels: $this->options->maxMegapixels,
            dpi: $this->options->dpi,
            oem: $this->options->oem,
            psm: $this->options->psm,
            useCache: $this->options->useCache,
            deferred: $this->options->deferred,
            targetKey: $this->options->targetKey,
            templateId: $this->options->templateId,
            pageNumbers: $this->options->pageNumbers,
            region: $this->options->region,
            preprocessOverrides: $this->options->preprocessOverrides,
            userWordsPath: $this->options->userWordsPath,
            userPatternsPath: $this->options->userPatternsPath,
            customOptions: $this->options->customOptions,
        ));
    }

    public function withPassword(?string $password): self
    {
        return new self(
            driver: $this->driver,
            options: $this->options,
            pdfPassword: $password,
            securityValidator: $this->securityValidator,
        );
    }

    public function withFixtureKey(?string $fixtureKey): self
    {
        return $this->withOptions(new OcrOptions(
            profile: $this->options->profile,
            languages: $this->options->languages,
            pdfTextLayerMode: $this->options->pdfTextLayerMode,
            fixtureKey: $fixtureKey,
            maxPages: $this->options->maxPages,
            maxMegapixels: $this->options->maxMegapixels,
            dpi: $this->options->dpi,
            oem: $this->options->oem,
            psm: $this->options->psm,
            useCache: $this->options->useCache,
            deferred: $this->options->deferred,
            targetKey: $this->options->targetKey,
            templateId: $this->options->templateId,
            pageNumbers: $this->options->pageNumbers,
            region: $this->options->region,
            preprocessOverrides: $this->options->preprocessOverrides,
            userWordsPath: $this->options->userWordsPath,
            userPatternsPath: $this->options->userPatternsPath,
            customOptions: $this->options->customOptions,
        ));
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    public function withPreprocessOverrides(array $overrides): self
    {
        return $this->withOptions(new OcrOptions(
            profile: $this->options->profile,
            languages: $this->options->languages,
            pdfTextLayerMode: $this->options->pdfTextLayerMode,
            fixtureKey: $this->options->fixtureKey,
            maxPages: $this->options->maxPages,
            maxMegapixels: $this->options->maxMegapixels,
            dpi: $this->options->dpi,
            oem: $this->options->oem,
            psm: $this->options->psm,
            useCache: $this->options->useCache,
            deferred: $this->options->deferred,
            targetKey: $this->options->targetKey,
            templateId: $this->options->templateId,
            pageNumbers: $this->options->pageNumbers,
            region: $this->options->region,
            preprocessOverrides: [...$this->options->preprocessOverrides, ...$overrides],
            userWordsPath: $this->options->userWordsPath,
            userPatternsPath: $this->options->userPatternsPath,
            customOptions: $this->options->customOptions,
        ));
    }

    public function withTemplate(?string $templateId): self
    {
        return $this->withOptions(new OcrOptions(
            profile: $this->options->profile,
            languages: $this->options->languages,
            pdfTextLayerMode: $this->options->pdfTextLayerMode,
            fixtureKey: $this->options->fixtureKey,
            maxPages: $this->options->maxPages,
            maxMegapixels: $this->options->maxMegapixels,
            dpi: $this->options->dpi,
            oem: $this->options->oem,
            psm: $this->options->psm,
            useCache: $this->options->useCache,
            deferred: $this->options->deferred,
            targetKey: $this->options->targetKey,
            templateId: $templateId,
            pageNumbers: $this->options->pageNumbers,
            region: $this->options->region,
            preprocessOverrides: $this->options->preprocessOverrides,
            userWordsPath: $this->options->userWordsPath,
            userPatternsPath: $this->options->userPatternsPath,
            customOptions: $this->options->customOptions,
        ));
    }

    public function withTarget(?string $targetKey): self
    {
        return $this->withOptions(new OcrOptions(
            profile: $this->options->profile,
            languages: $this->options->languages,
            pdfTextLayerMode: $this->options->pdfTextLayerMode,
            fixtureKey: $this->options->fixtureKey,
            maxPages: $this->options->maxPages,
            maxMegapixels: $this->options->maxMegapixels,
            dpi: $this->options->dpi,
            oem: $this->options->oem,
            psm: $this->options->psm,
            useCache: $this->options->useCache,
            deferred: $this->options->deferred,
            targetKey: $targetKey,
            templateId: $this->options->templateId,
            pageNumbers: $this->options->pageNumbers,
            region: $this->options->region,
            preprocessOverrides: $this->options->preprocessOverrides,
            userWordsPath: $this->options->userWordsPath,
            userPatternsPath: $this->options->userPatternsPath,
            customOptions: $this->options->customOptions,
        ));
    }

    public function withRegion(?BoundingBox $region): self
    {
        return $this->withOptions(new OcrOptions(
            profile: $this->options->profile,
            languages: $this->options->languages,
            pdfTextLayerMode: $this->options->pdfTextLayerMode,
            fixtureKey: $this->options->fixtureKey,
            maxPages: $this->options->maxPages,
            maxMegapixels: $this->options->maxMegapixels,
            dpi: $this->options->dpi,
            oem: $this->options->oem,
            psm: $this->options->psm,
            useCache: $this->options->useCache,
            deferred: $this->options->deferred,
            targetKey: $this->options->targetKey,
            templateId: $this->options->templateId,
            pageNumbers: $this->options->pageNumbers,
            region: $region,
            preprocessOverrides: $this->options->preprocessOverrides,
            userWordsPath: $this->options->userWordsPath,
            userPatternsPath: $this->options->userPatternsPath,
            customOptions: $this->options->customOptions,
        ));
    }

    public function withDpi(?int $dpi): self
    {
        return $this->withOptions(new OcrOptions(
            profile: $this->options->profile,
            languages: $this->options->languages,
            pdfTextLayerMode: $this->options->pdfTextLayerMode,
            fixtureKey: $this->options->fixtureKey,
            maxPages: $this->options->maxPages,
            maxMegapixels: $this->options->maxMegapixels,
            dpi: $dpi,
            oem: $this->options->oem,
            psm: $this->options->psm,
            useCache: $this->options->useCache,
            deferred: $this->options->deferred,
            targetKey: $this->options->targetKey,
            templateId: $this->options->templateId,
            pageNumbers: $this->options->pageNumbers,
            region: $this->options->region,
            preprocessOverrides: $this->options->preprocessOverrides,
            userWordsPath: $this->options->userWordsPath,
            userPatternsPath: $this->options->userPatternsPath,
            customOptions: $this->options->customOptions,
        ));
    }

    /**
     * @param  list<int>  $pageNumbers
     */
    public function pages(array $pageNumbers): self
    {
        return $this->withOptions(new OcrOptions(
            profile: $this->options->profile,
            languages: $this->options->languages,
            pdfTextLayerMode: $this->options->pdfTextLayerMode,
            fixtureKey: $this->options->fixtureKey,
            maxPages: $this->options->maxPages,
            maxMegapixels: $this->options->maxMegapixels,
            dpi: $this->options->dpi,
            oem: $this->options->oem,
            psm: $this->options->psm,
            useCache: $this->options->useCache,
            deferred: $this->options->deferred,
            targetKey: $this->options->targetKey,
            templateId: $this->options->templateId,
            pageNumbers: array_values($pageNumbers),
            region: $this->options->region,
            preprocessOverrides: $this->options->preprocessOverrides,
            userWordsPath: $this->options->userWordsPath,
            userPatternsPath: $this->options->userPatternsPath,
            customOptions: $this->options->customOptions,
        ));
    }

    public function withoutCache(): self
    {
        return $this->withOptions(new OcrOptions(
            profile: $this->options->profile,
            languages: $this->options->languages,
            pdfTextLayerMode: $this->options->pdfTextLayerMode,
            fixtureKey: $this->options->fixtureKey,
            maxPages: $this->options->maxPages,
            maxMegapixels: $this->options->maxMegapixels,
            dpi: $this->options->dpi,
            oem: $this->options->oem,
            psm: $this->options->psm,
            useCache: false,
            deferred: $this->options->deferred,
            targetKey: $this->options->targetKey,
            templateId: $this->options->templateId,
            pageNumbers: $this->options->pageNumbers,
            region: $this->options->region,
            preprocessOverrides: $this->options->preprocessOverrides,
            userWordsPath: $this->options->userWordsPath,
            userPatternsPath: $this->options->userPatternsPath,
            customOptions: $this->options->customOptions,
        ));
    }

    /**
     * @param  array<string, mixed>  $customOptions
     */
    public function withCustomOptions(array $customOptions): self
    {
        return $this->withOptions(new OcrOptions(
            profile: $this->options->profile,
            languages: $this->options->languages,
            pdfTextLayerMode: $this->options->pdfTextLayerMode,
            fixtureKey: $this->options->fixtureKey,
            maxPages: $this->options->maxPages,
            maxMegapixels: $this->options->maxMegapixels,
            dpi: $this->options->dpi,
            oem: $this->options->oem,
            psm: $this->options->psm,
            useCache: $this->options->useCache,
            deferred: $this->options->deferred,
            targetKey: $this->options->targetKey,
            templateId: $this->options->templateId,
            pageNumbers: $this->options->pageNumbers,
            region: $this->options->region,
            preprocessOverrides: $this->options->preprocessOverrides,
            userWordsPath: $this->options->userWordsPath,
            userPatternsPath: $this->options->userPatternsPath,
            customOptions: [...$this->options->customOptions, ...$customOptions],
        ));
    }

    public function driver(): OcrDriver
    {
        return $this->driver;
    }

    public function options(): OcrOptions
    {
        return $this->options;
    }

    public function scan(OcrDocumentInput|UploadedFile|string $input): OcrResult
    {
        $documentInput = $this->prepareDocumentInput($input);

        return $this->driver->scan($documentInput, $this->options);
    }

    /**
     * Stream individual OCR pages sequentially to keep memory bounded on large documents.
     *
     * @return \Generator<int, OcrPageResult>
     */
    public function scanPages(OcrDocumentInput|UploadedFile|string $input): \Generator
    {
        $documentInput = $this->prepareDocumentInput($input);

        foreach ($this->driver->scanPages($documentInput, $this->options) as $index => $page) {
            yield $index => $page;
        }
    }

    /**
     * Ensure transient PDF passwords never appear in debug dumps.
     *
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        return [
            'driver' => $this->driver->name(),
            'options' => $this->options->toArray(),
            'pdfPassword' => $this->pdfPassword !== null ? LogRedactor::REDACTED : null,
        ];
    }

    private function withOptions(OcrOptions $options): self
    {
        return new self(
            driver: $this->driver,
            options: $options,
            pdfPassword: $this->pdfPassword,
            securityValidator: $this->securityValidator,
        );
    }

    private function prepareDocumentInput(OcrDocumentInput|UploadedFile|string $input): OcrDocumentInput
    {
        if ($input instanceof UploadedFile) {
            $realPath = $input->getRealPath();
            if (! is_string($realPath) || $realPath === '') {
                throw new SecurityViolationException('Uploaded file could not be resolved to a local path.', 'upload_path_invalid');
            }

            $document = OcrDocumentInput::fromPath(
                path: $realPath,
                originalFilename: $input->getClientOriginalName(),
                pdfPassword: $this->pdfPassword,
            );
        } elseif (is_string($input)) {
            $document = OcrDocumentInput::fromPath(
                path: $input,
                pdfPassword: $this->pdfPassword,
            );
        } else {
            $password = $this->pdfPassword ?? $input->pdfPassword;
            $document = $password !== $input->pdfPassword
                ? new OcrDocumentInput(
                    path: $input->path,
                    originalFilename: $input->originalFilename,
                    mimeType: $input->mimeType,
                    fileHash: $input->fileHash,
                    sizeBytes: $input->sizeBytes,
                    disk: $input->disk,
                    storagePath: $input->storagePath,
                    pdfPassword: $password,
                    metadata: $input->metadata,
                )
                : $input;
        }

        // Pre-extracted browser_wasm payloads carry no server image to validate when already extracted client-side.
        $hasPreExtractedBrowserPayload = $this->driver->name() === 'browser_wasm'
            && (
                array_key_exists('browser_result', $this->options->customOptions)
                || array_key_exists('browser_result', $document->metadata)
            );

        if ($hasPreExtractedBrowserPayload || $this->securityValidator === null) {
            return $document;
        }

        $verifiedMime = $this->securityValidator->validate($document, $this->options);

        if ($verifiedMime === $document->mimeType) {
            return $document;
        }

        return new OcrDocumentInput(
            path: $document->path,
            originalFilename: $document->originalFilename,
            mimeType: $verifiedMime,
            fileHash: $document->fileHash,
            sizeBytes: $document->sizeBytes,
            disk: $document->disk,
            storagePath: $document->storagePath,
            pdfPassword: $document->pdfPassword,
            metadata: $document->metadata,
        );
    }
}
