<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Console\Commands;

use Illuminate\Console\Command;
use Phoenixpev\Anagnosis\Contracts\TemplateStore;
use Phoenixpev\Anagnosis\Data\OcrDocumentInput;
use Phoenixpev\Anagnosis\Data\TemplateMatchResult;
use Phoenixpev\Anagnosis\Enums\ExportFormat;
use Phoenixpev\Anagnosis\Enums\OcrProfile;
use Phoenixpev\Anagnosis\Exceptions\OcrException;
use Phoenixpev\Anagnosis\Exporters\ExporterRegistry;
use Phoenixpev\Anagnosis\OcrManager;
use Phoenixpev\Anagnosis\Storage\FileSecurityValidator;
use Phoenixpev\Anagnosis\Templates\TemplateExtractor;
use Phoenixpev\Anagnosis\Templates\TemplateMatcher;

/**
 * Runs a local OCR scan from the CLI and exports the result in any registered format.
 */
final class ScanCommand extends Command
{
    protected $signature = 'ocr:scan
        {path : Path to the image or PDF document}
        {--driver= : OCR driver name (defaults to configured ocr.default)}
        {--profile= : OCR profile (fast_draft|balanced|mobile_photo|thermal_receipt|book_page|screenshot|archival_high_accuracy)}
        {--format=txt : Output format (txt|md|json|csv|tsv|pdf)}
        {--output= : Destination file path (writes to stdout when omitted)}
        {--template= : Optional template ID or slug to apply}';

    protected $description = 'Scan a local image or PDF document via Anagnosis OCR.';

    public function handle(
        OcrManager $ocrManager,
        FileSecurityValidator $securityValidator,
        ExporterRegistry $exporterRegistry,
        TemplateStore $templateStore,
        TemplateMatcher $templateMatcher,
        TemplateExtractor $templateExtractor,
    ): int {
        $pathArg = $this->argument('path');
        $path = is_string($pathArg) ? trim($pathArg) : '';

        if ($path === '' || str_contains($path, "\0") || ! is_file($path)) {
            $this->components->error("Document file not found: {$path}");

            return self::FAILURE;
        }

        $formatOption = $this->option('format');
        $formatValue = is_string($formatOption) && trim($formatOption) !== '' ? strtolower(trim($formatOption)) : 'txt';
        $format = ExportFormat::tryFrom($formatValue);
        if ($format === null) {
            $this->components->error("Unsupported export format: {$formatValue}");

            return self::FAILURE;
        }

        $driverOption = $this->option('driver');
        $driverName = is_string($driverOption) && trim($driverOption) !== '' ? trim($driverOption) : null;

        $profileOption = $this->option('profile');
        $profile = is_string($profileOption) && trim($profileOption) !== ''
            ? OcrProfile::tryFrom(trim($profileOption))
            : $ocrManager->defaultProfile();
        if ($profile === null) {
            $this->components->error('Invalid OCR profile: '.(is_string($profileOption) ? $profileOption : ''));

            return self::FAILURE;
        }

        try {
            $input = OcrDocumentInput::fromPath($path, basename($path));
            $securityValidator->validate($input);

            $result = $ocrManager->driver($driverName)
                ->usingProfile($profile)
                ->scan($input);

            $templateOption = $this->option('template');
            if (is_string($templateOption) && trim($templateOption) !== '') {
                $template = $templateStore->find(trim($templateOption));
                if ($template === null) {
                    $this->components->error("Template '{$templateOption}' was not found.");

                    return self::FAILURE;
                }

                $shift = $templateMatcher->shiftForTemplate($result, $template);
                $extracted = $templateExtractor->extract($result, $template, $shift);
                $result = $result->withTemplateMatch(
                    match: new TemplateMatchResult(
                        decision: 'manual',
                        appliedTemplateId: $template->id ?? $template->slug,
                        appliedTemplateName: $template->name,
                        score: 1.0,
                        shift: $shift,
                    ),
                    extractedFields: $extracted['fields'],
                );
            }

            $artifact = $exporterRegistry->getOrFail($format)->export($result);
        } catch (OcrException|\InvalidArgumentException $e) {
            $this->components->error($e->getMessage());

            return self::FAILURE;
        }

        $outputOption = $this->option('output');
        if (is_string($outputOption) && trim($outputOption) !== '') {
            $targetPath = trim($outputOption);
            $dir = dirname($targetPath);
            if (! is_dir($dir) && ! @mkdir($dir, 0755, true) && ! is_dir($dir)) {
                $this->components->error("Unable to create output directory: {$dir}");

                return self::FAILURE;
            }

            if (@file_put_contents($targetPath, $artifact->contents, LOCK_EX) === false) {
                $this->components->error("Failed to write output file: {$targetPath}");

                return self::FAILURE;
            }

            $this->components->info("Scan output written to {$targetPath}.");

            return self::SUCCESS;
        }

        $this->output->write($artifact->contents);

        return self::SUCCESS;
    }
}
