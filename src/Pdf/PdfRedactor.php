<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Pdf;

use Phoenixpev\Anagnosis\Data\BoundingBox;
use Phoenixpev\Anagnosis\Exceptions\BinaryNotFoundException;
use Phoenixpev\Anagnosis\Exceptions\OcrException;
use Phoenixpev\Anagnosis\Exceptions\PdfPasswordRequiredException;
use Phoenixpev\Anagnosis\Exceptions\RedactionVerificationFailedException;
use Phoenixpev\Anagnosis\Exceptions\SecurityViolationException;
use Phoenixpev\Anagnosis\Storage\BinaryLocator;
use Phoenixpev\Anagnosis\Storage\ScratchFileManager;
use Phoenixpev\Anagnosis\Support\LogRedactor;
use Symfony\Component\Process\Exception\ProcessFailedException;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;

/**
 * True burned-in PDF redactor: removes overlapping text-stream glyph operators (Tj/TJ/'/"),
 * draws opaque filled rectangles over redacted regions, removes matching annotations and
 * PDF metadata (/Info + XMP /Metadata), and verifies via PurePhpPdfInspector (plus pdftotext
 * when available) that zero non-whitespace text survives inside each redacted rectangle.
 *
 * @api
 */
final class PdfRedactor
{
    private const int MAX_PDF_BYTES = 52_428_800;

    private const int MAX_STREAM_BYTES = 16_777_216;

    /**
     * Approximate Helvetica glyph widths (1/1000 em) for printable ASCII 32..126.
     *
     * @var array<int, int>
     */
    private const array HELVETICA_WIDTHS = [
        32 => 278, 33 => 278, 34 => 355, 35 => 556, 36 => 556, 37 => 889, 38 => 667, 39 => 191,
        40 => 333, 41 => 333, 42 => 389, 43 => 584, 44 => 278, 45 => 333, 46 => 278, 47 => 278,
        48 => 556, 49 => 556, 50 => 556, 51 => 556, 52 => 556, 53 => 556, 54 => 556, 55 => 556,
        56 => 556, 57 => 556, 58 => 278, 59 => 278, 60 => 584, 61 => 584, 62 => 584, 63 => 556,
        64 => 1015, 65 => 667, 66 => 667, 67 => 722, 68 => 722, 69 => 667, 70 => 611, 71 => 778,
        72 => 722, 73 => 278, 74 => 500, 75 => 667, 76 => 556, 77 => 833, 78 => 722, 79 => 778,
        80 => 667, 81 => 778, 82 => 722, 83 => 667, 84 => 611, 85 => 722, 86 => 667, 87 => 944,
        88 => 667, 89 => 667, 90 => 611, 91 => 278, 92 => 278, 93 => 278, 94 => 469, 95 => 556,
        96 => 333, 97 => 556, 98 => 556, 99 => 500, 100 => 556, 101 => 556, 102 => 278, 103 => 556,
        104 => 556, 105 => 222, 106 => 222, 107 => 500, 108 => 222, 109 => 833, 110 => 556, 111 => 556,
        112 => 556, 113 => 556, 114 => 333, 115 => 500, 116 => 278, 117 => 556, 118 => 500, 119 => 722,
        120 => 500, 121 => 500, 122 => 500, 123 => 334, 124 => 260, 125 => 334, 126 => 584,
    ];

    public function __construct(
        private readonly PurePhpPdfInspector $inspector = new PurePhpPdfInspector,
        private readonly MetadataStripper $metadataStripper = new MetadataStripper,
        private readonly BinaryLocator $binaryLocator = new BinaryLocator,
        private readonly ScratchFileManager $scratchFiles = new ScratchFileManager,
    ) {}

    /**
     * Permanently redact PDF content streams, annotations, and metadata, then verify zero leakage.
     *
     * @param  list<array{bbox: BoundingBox, page?: int|null, fill_color?: string}>  $boxes
     * @return array{
     *     output_path: string,
     *     verified: bool,
     *     redacted_box_count: int,
     *     stripped_operator_count: int,
     *     removed_annotation_count: int,
     *     remaining_glyph_count: int
     * }
     *
     * @throws RedactionVerificationFailedException
     */
    public function redact(
        string $inputPath,
        string $outputPath,
        array $boxes,
        #[\SensitiveParameter] ?string $pdfPassword = null,
    ): array {
        $this->assertReadableInput($inputPath);
        if ($outputPath === '' || str_contains($outputPath, "\0")) {
            throw new SecurityViolationException('Invalid output path for PDF redaction.', 'invalid_output_path');
        }

        if ($this->inspector->isEncrypted($inputPath)) {
            if ($pdfPassword === null || $pdfPassword === '') {
                throw new PdfPasswordRequiredException;
            }

            return $this->scratchFiles->withWorkspace(
                function (string $dir) use ($inputPath, $outputPath, $boxes, $pdfPassword): array {
                    $decrypted = $this->decryptToScratch($inputPath, $dir.DIRECTORY_SEPARATOR.'decrypted.pdf', $pdfPassword);

                    return $this->redactUnencrypted($decrypted, $outputPath, $boxes);
                },
            );
        }

        return $this->redactUnencrypted($inputPath, $outputPath, $boxes);
    }

    /**
     * @param  list<array{bbox: BoundingBox, page?: int|null, fill_color?: string}>  $boxes
     * @return array{
     *     output_path: string,
     *     verified: bool,
     *     redacted_box_count: int,
     *     stripped_operator_count: int,
     *     removed_annotation_count: int,
     *     remaining_glyph_count: int
     * }
     */
    private function redactUnencrypted(string $inputPath, string $outputPath, array $boxes): array
    {
        $rawBytes = $this->readBoundedPdf($inputPath);
        $parsed = $this->parseClassicPdf($rawBytes);

        if ($parsed === null) {
            throw new RedactionVerificationFailedException(
                remainingGlyphCount: 0,
                message: 'PDF uses compressed cross-reference streams that cannot be safely redacted and verified in pure PHP.',
            );
        }

        $objects = $parsed['objects'];
        $pageIds = $this->findPageIds($objects);
        $boxesByPage = $this->groupBoxesByPage($boxes, count($pageIds));

        $strippedOperatorCount = 0;
        $removedAnnotationCount = 0;
        $redactedBoxCount = 0;

        /** @var array<int, list<array{x1: float, y1: float, x2: float, y2: float, rgb: array{float, float, float}}>> $userRectsByPage */
        $userRectsByPage = [];
        /** @var array<int, list<string>> $removedTextsByPage */
        $removedTextsByPage = [];
        /** @var array<int, list<string>> $keptTextsByPage */
        $keptTextsByPage = [];
        /** @var array<int, array{0: float, 1: float, 2: float, 3: float}> $pageBoxes */
        $pageBoxes = [];

        foreach ($pageIds as $index => $pageObjId) {
            $pageNumber = $index + 1;
            $pageBoxes[$pageNumber] = $this->resolvePageBox($objects[$pageObjId]['dictionary'], $objects);

            $pageRedactions = $boxesByPage[$pageNumber] ?? [];
            if ($pageRedactions === []) {
                continue;
            }

            $rotate = $this->resolvePageRotate($objects[$pageObjId]['dictionary'], $objects);
            if ($rotate !== 0) {
                throw new RedactionVerificationFailedException(
                    remainingGlyphCount: 0,
                    message: "Page {$pageNumber} has non-zero /Rotate ({$rotate}) and cannot be safely redacted.",
                );
            }

            $userRects = [];
            foreach ($pageRedactions as $entry) {
                $userRect = $this->normalizedToUserRect($entry['bbox'], $pageBoxes[$pageNumber]);
                $userRect['rgb'] = $this->parseHexRgb($entry['fill_color']);
                $userRects[] = $userRect;
                $redactedBoxCount++;
            }
            $userRectsByPage[$pageNumber] = $userRects;

            $removedTextsByPage[$pageNumber] = [];
            $keptTextsByPage[$pageNumber] = [];

            // 1. Strip overlapping text operators inside page /Contents streams.
            $contentIds = $this->extractContentObjectIds($objects[$pageObjId]['dictionary']);
            $lastContentId = $contentIds !== [] ? $contentIds[count($contentIds) - 1] : null;
            $rectCommands = $this->buildOpaqueRectCommands($userRects);

            foreach ($contentIds as $contentId) {
                if (! isset($objects[$contentId])) {
                    continue;
                }

                $decoded = $this->decodeStream($objects[$contentId]);
                if ($decoded === null) {
                    throw new RedactionVerificationFailedException(
                        remainingGlyphCount: 0,
                        message: "Unable to decode content stream on page {$pageNumber} for safe redaction.",
                    );
                }

                $rewritten = $this->stripOverlappingTextFromStream(
                    $decoded,
                    $userRects,
                    $strippedOperatorCount,
                    $removedTextsByPage[$pageNumber],
                    $keptTextsByPage[$pageNumber],
                );

                // Append opaque filled rectangles to the last content stream on this page.
                if ($contentId === $lastContentId) {
                    $rewritten .= "\n".$rectCommands."\n";
                }

                $objects[$contentId] = $this->encodeStreamObject($objects[$contentId]['dictionary'], $rewritten);
            }

            // If a page had no content stream, attach a new stream containing the opaque rectangles.
            if ($contentIds === []) {
                $objectIds = array_keys($objects);
                $newContentId = ($objectIds !== [] ? max($objectIds) : 0) + 1;
                $objects[$newContentId] = $this->encodeStreamObject('<< >>', $rectCommands."\n");
                $objects[$pageObjId] = [
                    'dictionary' => (string) preg_replace(
                        '/>>\s*$/',
                        " /Contents {$newContentId} 0 R >>",
                        $objects[$pageObjId]['dictionary'],
                    ),
                    'stream' => $objects[$pageObjId]['stream'],
                ];
            }

            // 2. Also redact any /Subtype /Form XObjects referenced by this page.
            $formIds = $this->extractFormXObjectIds($objects[$pageObjId]['dictionary'], $objects);
            foreach ($formIds as $formId) {
                if (! isset($objects[$formId])) {
                    continue;
                }

                $this->assertSafeFormXObjectMatrix($objects[$formId]['dictionary'], $pageNumber, $formId);

                $decodedForm = $this->decodeStream($objects[$formId]);
                if ($decodedForm === null) {
                    throw new RedactionVerificationFailedException(
                        remainingGlyphCount: 0,
                        message: "Unable to decode Form XObject stream {$formId} on page {$pageNumber} for safe redaction.",
                    );
                }

                $rewrittenForm = $this->stripOverlappingTextFromStream(
                    $decodedForm,
                    $userRects,
                    $strippedOperatorCount,
                    $removedTextsByPage[$pageNumber],
                    $keptTextsByPage[$pageNumber],
                );
                $objects[$formId] = $this->encodeStreamObject($objects[$formId]['dictionary'], $rewrittenForm);
            }

            // 3. Remove annotations whose /Rect intersects any redaction rectangle.
            $objects[$pageObjId] = [
                'dictionary' => $this->stripOverlappingAnnotations(
                    $objects[$pageObjId]['dictionary'],
                    $objects,
                    $userRects,
                    $removedAnnotationCount,
                ),
                'stream' => $objects[$pageObjId]['stream'],
            ];
        }

        // 4. Rebuild PDF and scrub /Info + XMP /Metadata so redacted content cannot leak via metadata.
        $candidatePdf = $this->assemblePdf($objects, $parsed['root_id'], $parsed['info_id'], $parsed['version']);
        $scrubbedPdf = $this->metadataStripper->scrubPdfBytes($candidatePdf);

        // 5. Write candidate into an isolated temp file and verify BEFORE exposing $outputPath.
        return $this->scratchFiles->withWorkspace(
            function (string $dir) use (
                $scrubbedPdf,
                $outputPath,
                $userRectsByPage,
                $pageBoxes,
                $removedTextsByPage,
                $keptTextsByPage,
                $redactedBoxCount,
                $strippedOperatorCount,
                $removedAnnotationCount,
            ): array {
                $tempPdf = $dir.DIRECTORY_SEPARATOR.'redacted-candidate.pdf';
                if (@file_put_contents($tempPdf, $scrubbedPdf, LOCK_EX) === false) {
                    throw new OcrException('Failed to write candidate redacted PDF.', 'pdf_redaction_write_failed', 500);
                }

                $remainingGlyphs = $this->verifyZeroSurvivingText(
                    $tempPdf,
                    $userRectsByPage,
                    $pageBoxes,
                    $removedTextsByPage,
                    $keptTextsByPage,
                );

                if ($remainingGlyphs > 0) {
                    throw new RedactionVerificationFailedException(
                        remainingGlyphCount: $remainingGlyphs,
                        message: "Redaction verification failed: {$remainingGlyphs} glyph(s) or text token(s) survived inside redacted regions.",
                    );
                }

                $this->writeAtomic($outputPath, $scrubbedPdf);

                return [
                    'output_path' => $outputPath,
                    'verified' => true,
                    'redacted_box_count' => $redactedBoxCount,
                    'stripped_operator_count' => $strippedOperatorCount,
                    'removed_annotation_count' => $removedAnnotationCount,
                    'remaining_glyph_count' => 0,
                ];
            },
        );
    }

    /**
     * @param  array<int, list<array{x1: float, y1: float, x2: float, y2: float, rgb: array{float, float, float}}>>  $userRectsByPage
     * @param  array<int, array{0: float, 1: float, 2: float, 3: float}>  $pageBoxes
     * @param  array<int, list<string>>  $removedTextsByPage
     * @param  array<int, list<string>>  $keptTextsByPage
     */
    private function verifyZeroSurvivingText(
        string $candidatePdfPath,
        array $userRectsByPage,
        array $pageBoxes,
        array $removedTextsByPage,
        array $keptTextsByPage,
    ): int {
        if ($userRectsByPage === []) {
            return 0;
        }

        $remaining = 0;
        $bytes = $this->readBoundedPdf($candidatePdfPath);
        $parsed = $this->parseClassicPdf($bytes);

        if ($parsed === null) {
            return 1;
        }

        $objects = $parsed['objects'];
        $pageIds = $this->findPageIds($objects);

        // Verification 1: Re-parse every modified page stream & form XObject geometrically.
        foreach ($userRectsByPage as $pageNumber => $rects) {
            $pageObjId = $pageIds[$pageNumber - 1] ?? null;
            if ($pageObjId === null) {
                continue;
            }

            foreach ($this->extractContentObjectIds($objects[$pageObjId]['dictionary']) as $contentId) {
                if (! isset($objects[$contentId])) {
                    continue;
                }
                $decoded = $this->decodeStream($objects[$contentId]);
                if ($decoded === null) {
                    $remaining++;

                    continue;
                }
                $remaining += $this->countOverlappingGlyphsInStream($decoded, $rects);
            }

            foreach ($this->extractFormXObjectIds($objects[$pageObjId]['dictionary'], $objects) as $formId) {
                if (! isset($objects[$formId])) {
                    continue;
                }
                $this->assertSafeFormXObjectMatrix($objects[$formId]['dictionary'], $pageNumber, $formId);
                $decodedForm = $this->decodeStream($objects[$formId]);
                if ($decodedForm === null) {
                    throw new RedactionVerificationFailedException(
                        remainingGlyphCount: 1,
                        message: "Unable to decode Form XObject stream {$formId} on page {$pageNumber} during redaction verification.",
                    );
                }
                $remaining += $this->countOverlappingGlyphsInStream($decodedForm, $rects);
            }

            // Confirm no intersecting annotations remain.
            $remaining += $this->countOverlappingAnnotations($objects[$pageObjId]['dictionary'], $objects, $rects);
        }

        // Verification 2: Always run PurePhpPdfInspector to confirm exclusively-redacted tokens do not survive.
        $inspectedPages = $this->inspector->extractPages($candidatePdfPath);
        $inspectedTextByPage = [];
        foreach ($inspectedPages as $inspectedPage) {
            $inspectedTextByPage[$inspectedPage['page_number']] = $inspectedPage['text'];
        }

        foreach ($removedTextsByPage as $pageNumber => $removedList) {
            $pageText = $inspectedTextByPage[$pageNumber] ?? '';
            if (trim($pageText) === '') {
                continue;
            }

            $keptJoined = implode(' ', $keptTextsByPage[$pageNumber] ?? []);
            foreach ($removedList as $removedFragment) {
                $tokens = preg_split('/\s+/', trim($removedFragment)) ?: [];
                foreach ($tokens as $token) {
                    if (mb_strlen($token, 'UTF-8') < 3) {
                        continue;
                    }
                    // Skip tokens that legitimately also appear outside redacted regions.
                    if ($keptJoined !== '' && str_contains($keptJoined, $token)) {
                        continue;
                    }
                    if (str_contains($pageText, $token)) {
                        $remaining++;
                    }
                }
            }
        }

        // Verification 3: Cross-check with Poppler pdftotext -bbox-layout when installed.
        $pdftotext = $this->binaryLocator->locate('pdftotext', $this->stringConfig('ocr.drivers.pdf_native.pdftotext_binary'));
        if ($pdftotext !== null) {
            foreach ($userRectsByPage as $pageNumber => $rects) {
                $remaining += $this->verifyWithPdftotextBbox(
                    $pdftotext,
                    $candidatePdfPath,
                    $pageNumber,
                    $rects,
                    $pageBoxes[$pageNumber] ?? [0.0, 0.0, 612.0, 792.0],
                );
            }
        }

        return $remaining;
    }

    /**
     * @param  list<array{x1: float, y1: float, x2: float, y2: float, rgb: array{float, float, float}}>  $rects
     * @param  array{0: float, 1: float, 2: float, 3: float}  $pageBox
     */
    private function verifyWithPdftotextBbox(
        string $pdftotext,
        string $pdfPath,
        int $pageNumber,
        array $rects,
        array $pageBox,
    ): int {
        $process = new Process([
            $pdftotext,
            '-bbox-layout',
            '-enc', 'UTF-8',
            '-f', (string) $pageNumber,
            '-l', (string) $pageNumber,
            $pdfPath,
            '-',
        ]);
        $process->setTimeout((float) $this->timeoutSeconds());

        try {
            $process->mustRun();
        } catch (ProcessTimedOutException|ProcessFailedException $e) {
            throw new RedactionVerificationFailedException(
                remainingGlyphCount: 1,
                message: "External pdftotext verification failed on page {$pageNumber}.",
                previous: $e,
            );
        }

        $xml = $process->getOutput();
        if (trim($xml) === '') {
            throw new RedactionVerificationFailedException(
                remainingGlyphCount: 1,
                message: "External pdftotext verification returned empty output on page {$pageNumber}.",
            );
        }

        if (preg_match('/<!ENTITY\b/i', $xml) === 1 || preg_match('/<!DOCTYPE\b[^>]*\[/i', $xml) === 1) {
            throw new RedactionVerificationFailedException(
                remainingGlyphCount: 1,
                message: "External pdftotext verification returned disallowed XML DTD/ENTITY syntax on page {$pageNumber}.",
            );
        }

        $sanitizedXml = preg_replace(
            '/^(<\?xml\b[^?]*\?>\s*)?<!DOCTYPE\s+html\s+PUBLIC\s+"-\/\/W3C\/\/DTD\s+XHTML\s+1\.0\s+Transitional\/\/EN"\s+"http:\/\/www\.w3\.org\/TR\/xhtml1\/DTD\/xhtml1-transitional\.dtd">\s*/i',
            '$1',
            ltrim($xml),
            1,
        );

        if (! is_string($sanitizedXml) || preg_match('/<!(?:DOCTYPE|ENTITY)\b/i', $sanitizedXml) === 1) {
            throw new RedactionVerificationFailedException(
                remainingGlyphCount: 1,
                message: "External pdftotext verification returned an unexpected XML DOCTYPE declaration on page {$pageNumber}.",
            );
        }

        $doc = new \DOMDocument;
        $prev = libxml_use_internal_errors(true);
        try {
            $loaded = $doc->loadXML($sanitizedXml, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($prev);
        }

        if (! $loaded) {
            throw new RedactionVerificationFailedException(
                remainingGlyphCount: 1,
                message: "External pdftotext verification returned invalid XML on page {$pageNumber}.",
            );
        }

        $xpath = new \DOMXPath($doc);
        $xpath->registerNamespace('x', 'http://www.w3.org/1999/xhtml');
        $words = $xpath->query('//x:word | //word');
        if ($words === false) {
            throw new RedactionVerificationFailedException(
                remainingGlyphCount: 1,
                message: "External pdftotext verification XPath query failed on page {$pageNumber}.",
            );
        }

        $ury = $pageBox[3];
        $llx = $pageBox[0];
        $survivors = 0;

        foreach ($words as $wordNode) {
            if (! $wordNode instanceof \DOMElement) {
                continue;
            }
            $text = trim($wordNode->textContent);
            if ($text === '') {
                continue;
            }

            // pdftotext emits top-left coordinates relative to page box.
            $wx1 = $llx + (float) $wordNode->getAttribute('xMin');
            $wx2 = $llx + (float) $wordNode->getAttribute('xMax');
            $wy1 = $ury - (float) $wordNode->getAttribute('yMax');
            $wy2 = $ury - (float) $wordNode->getAttribute('yMin');

            foreach ($rects as $rect) {
                if ($this->rectsOverlap($wx1, $wy1, $wx2, $wy2, $rect['x1'], $rect['y1'], $rect['x2'], $rect['y2'])) {
                    $survivors += max(1, mb_strlen((string) preg_replace('/\s+/', '', $text), 'UTF-8'));
                    break;
                }
            }
        }

        return $survivors;
    }

    /**
     * Parse PDF content stream, tracking graphics & text matrices, and remove overlapping text glyphs.
     *
     * @param  list<array{x1: float, y1: float, x2: float, y2: float, rgb: array{float, float, float}}>  $rects
     * @param  list<string>  $removedTexts
     * @param  list<string>  $keptTexts
     */
    private function stripOverlappingTextFromStream(
        string $stream,
        array $rects,
        int &$strippedOperatorCount,
        array &$removedTexts,
        array &$keptTexts,
    ): string {
        $tokens = $this->tokenizeContentStream($stream);
        $output = [];
        $operands = [];

        $ctm = [1.0, 0.0, 0.0, 1.0, 0.0, 0.0];
        $graphicsStack = [];
        $textMatrix = [1.0, 0.0, 0.0, 1.0, 0.0, 0.0];
        $lineMatrix = [1.0, 0.0, 0.0, 1.0, 0.0, 0.0];
        $fontSize = 12.0;
        $horizScale = 1.0;
        $leading = 0.0;
        $charSpace = 0.0;
        $wordSpace = 0.0;

        foreach ($tokens as $tok) {
            if ($tok['kind'] !== 'op') {
                $operands[] = $tok;

                continue;
            }

            $op = $tok['raw'];

            if ($op === 'q') {
                $graphicsStack[] = [$ctm, $fontSize, $horizScale, $leading, $charSpace, $wordSpace];
                $output[] = 'q';
                $operands = [];

                continue;
            }

            if ($op === 'Q') {
                if ($graphicsStack !== []) {
                    [$ctm, $fontSize, $horizScale, $leading, $charSpace, $wordSpace] = array_pop($graphicsStack);
                }
                $output[] = 'Q';
                $operands = [];

                continue;
            }

            if ($op === 'cm' && count($operands) >= 6) {
                $m = $this->extractMatrixOperands($operands);
                if ($m !== null) {
                    $ctm = $this->multiplyMatrices($m, $ctm);
                }
                $output[] = $this->renderOperation($operands, $op);
                $operands = [];

                continue;
            }

            if ($op === 'BT') {
                $textMatrix = [1.0, 0.0, 0.0, 1.0, 0.0, 0.0];
                $lineMatrix = [1.0, 0.0, 0.0, 1.0, 0.0, 0.0];
                $output[] = 'BT';
                $operands = [];

                continue;
            }

            if ($op === 'Tf' && count($operands) >= 2) {
                $size = $this->asFloat($operands[count($operands) - 1]);
                if ($size !== null && abs($size) > 0.01) {
                    $fontSize = abs($size);
                }
                $output[] = $this->renderOperation($operands, $op);
                $operands = [];

                continue;
            }

            if ($op === 'Tz' && count($operands) >= 1) {
                $scale = $this->asFloat($operands[count($operands) - 1]);
                if ($scale !== null && abs($scale) > 0.01) {
                    $horizScale = $scale / 100.0;
                }
                $output[] = $this->renderOperation($operands, $op);
                $operands = [];

                continue;
            }

            if ($op === 'TL' && count($operands) >= 1) {
                $tl = $this->asFloat($operands[count($operands) - 1]);
                if ($tl !== null) {
                    $leading = $tl;
                }
                $output[] = $this->renderOperation($operands, $op);
                $operands = [];

                continue;
            }

            if ($op === 'Tc' && count($operands) >= 1) {
                $tc = $this->asFloat($operands[count($operands) - 1]);
                if ($tc !== null) {
                    $charSpace = $tc;
                }
                $output[] = $this->renderOperation($operands, $op);
                $operands = [];

                continue;
            }

            if ($op === 'Tw' && count($operands) >= 1) {
                $tw = $this->asFloat($operands[count($operands) - 1]);
                if ($tw !== null) {
                    $wordSpace = $tw;
                }
                $output[] = $this->renderOperation($operands, $op);
                $operands = [];

                continue;
            }

            if ($op === 'Tm' && count($operands) >= 6) {
                $m = $this->extractMatrixOperands($operands);
                if ($m !== null) {
                    $textMatrix = $m;
                    $lineMatrix = $m;
                }
                $output[] = $this->renderOperation($operands, $op);
                $operands = [];

                continue;
            }

            if (($op === 'Td' || $op === 'TD') && count($operands) >= 2) {
                $tx = $this->asFloat($operands[count($operands) - 2]) ?? 0.0;
                $ty = $this->asFloat($operands[count($operands) - 1]) ?? 0.0;
                if ($op === 'TD') {
                    $leading = -$ty;
                }
                $lineMatrix = $this->multiplyMatrices([1.0, 0.0, 0.0, 1.0, $tx, $ty], $lineMatrix);
                $textMatrix = $lineMatrix;
                $output[] = $this->renderOperation($operands, $op);
                $operands = [];

                continue;
            }

            if ($op === 'T*') {
                $lineMatrix = $this->multiplyMatrices([1.0, 0.0, 0.0, 1.0, 0.0, -$leading], $lineMatrix);
                $textMatrix = $lineMatrix;
                $output[] = 'T*';
                $operands = [];

                continue;
            }

            if ($op === 'Tj' && count($operands) >= 1) {
                $last = $operands[count($operands) - 1];
                $textBytes = $last['decoded'] ?? '';
                $filtered = $this->filterStringAgainstRects(
                    $textBytes,
                    $textMatrix,
                    $ctm,
                    $fontSize,
                    $horizScale,
                    $charSpace,
                    $wordSpace,
                    $rects,
                    $strippedOperatorCount,
                    $removedTexts,
                    $keptTexts,
                );

                if ($filtered === null) {
                    $output[] = $this->renderOperation($operands, $op);
                } elseif ($filtered !== '') {
                    $output[] = $filtered;
                }

                $advance = $this->measureAdvance($textBytes, $fontSize, $horizScale, $charSpace, $wordSpace);
                $textMatrix[4] += $advance * $textMatrix[0];
                $textMatrix[5] += $advance * $textMatrix[1];
                $operands = [];

                continue;
            }

            if (($op === "'" || $op === '"') && count($operands) >= 1) {
                if ($op === '"' && count($operands) >= 3) {
                    $wordSpace = $this->asFloat($operands[count($operands) - 3]) ?? $wordSpace;
                    $charSpace = $this->asFloat($operands[count($operands) - 2]) ?? $charSpace;
                    $output[] = sprintf('%.3F Tw %.3F Tc', $wordSpace, $charSpace);
                }
                $lineMatrix = $this->multiplyMatrices([1.0, 0.0, 0.0, 1.0, 0.0, -$leading], $lineMatrix);
                $textMatrix = $lineMatrix;

                $last = $operands[count($operands) - 1];
                $textBytes = $last['decoded'] ?? '';
                $filtered = $this->filterStringAgainstRects(
                    $textBytes,
                    $textMatrix,
                    $ctm,
                    $fontSize,
                    $horizScale,
                    $charSpace,
                    $wordSpace,
                    $rects,
                    $strippedOperatorCount,
                    $removedTexts,
                    $keptTexts,
                );

                if ($filtered === null) {
                    $output[] = "T*\n".$last['raw'].' Tj';
                } elseif ($filtered !== '') {
                    $output[] = "T*\n".$filtered;
                } else {
                    $output[] = 'T*';
                }

                $advance = $this->measureAdvance($textBytes, $fontSize, $horizScale, $charSpace, $wordSpace);
                $textMatrix[4] += $advance * $textMatrix[0];
                $textMatrix[5] += $advance * $textMatrix[1];
                $operands = [];

                continue;
            }

            if ($op === 'TJ' && count($operands) >= 1) {
                $last = $operands[count($operands) - 1];
                if ($last['kind'] === 'array') {
                    $rebuiltArray = $this->filterTextArrayAgainstRects(
                        $last['raw'],
                        $textMatrix,
                        $ctm,
                        $fontSize,
                        $horizScale,
                        $charSpace,
                        $wordSpace,
                        $rects,
                        $strippedOperatorCount,
                        $removedTexts,
                        $keptTexts,
                    );
                    if ($rebuiltArray !== null) {
                        $output[] = $rebuiltArray.' TJ';
                    }
                } else {
                    $output[] = $this->renderOperation($operands, $op);
                }
                $operands = [];

                continue;
            }

            $output[] = $this->renderOperation($operands, $op);
            $operands = [];
        }

        return implode("\n", $output);
    }

    /**
     * @param  list<array{x1: float, y1: float, x2: float, y2: float, rgb: array{float, float, float}}>  $rects
     */
    private function countOverlappingGlyphsInStream(string $stream, array $rects): int
    {
        $tokens = $this->tokenizeContentStream($stream);
        $operands = [];
        $survivors = 0;

        $ctm = [1.0, 0.0, 0.0, 1.0, 0.0, 0.0];
        $graphicsStack = [];
        $textMatrix = [1.0, 0.0, 0.0, 1.0, 0.0, 0.0];
        $lineMatrix = [1.0, 0.0, 0.0, 1.0, 0.0, 0.0];
        $fontSize = 12.0;
        $horizScale = 1.0;
        $leading = 0.0;
        $charSpace = 0.0;
        $wordSpace = 0.0;

        foreach ($tokens as $tok) {
            if ($tok['kind'] !== 'op') {
                $operands[] = $tok;

                continue;
            }

            $op = $tok['raw'];
            if ($op === 'q') {
                $graphicsStack[] = [$ctm, $fontSize, $horizScale, $leading, $charSpace, $wordSpace];
            } elseif ($op === 'Q' && $graphicsStack !== []) {
                [$ctm, $fontSize, $horizScale, $leading, $charSpace, $wordSpace] = array_pop($graphicsStack);
            } elseif ($op === 'cm' && count($operands) >= 6) {
                $m = $this->extractMatrixOperands($operands);
                if ($m !== null) {
                    $ctm = $this->multiplyMatrices($m, $ctm);
                }
            } elseif ($op === 'BT') {
                $textMatrix = [1.0, 0.0, 0.0, 1.0, 0.0, 0.0];
                $lineMatrix = [1.0, 0.0, 0.0, 1.0, 0.0, 0.0];
            } elseif ($op === 'Tf' && count($operands) >= 2) {
                $s = $this->asFloat($operands[count($operands) - 1]);
                if ($s !== null && abs($s) > 0.01) {
                    $fontSize = abs($s);
                }
            } elseif ($op === 'Tz' && count($operands) >= 1) {
                $s = $this->asFloat($operands[count($operands) - 1]);
                if ($s !== null && abs($s) > 0.01) {
                    $horizScale = $s / 100.0;
                }
            } elseif ($op === 'TL' && count($operands) >= 1) {
                $leading = $this->asFloat($operands[count($operands) - 1]) ?? $leading;
            } elseif ($op === 'Tc' && count($operands) >= 1) {
                $charSpace = $this->asFloat($operands[count($operands) - 1]) ?? $charSpace;
            } elseif ($op === 'Tw' && count($operands) >= 1) {
                $wordSpace = $this->asFloat($operands[count($operands) - 1]) ?? $wordSpace;
            } elseif ($op === 'Tm' && count($operands) >= 6) {
                $m = $this->extractMatrixOperands($operands);
                if ($m !== null) {
                    $textMatrix = $m;
                    $lineMatrix = $m;
                }
            } elseif (($op === 'Td' || $op === 'TD') && count($operands) >= 2) {
                $tx = $this->asFloat($operands[count($operands) - 2]) ?? 0.0;
                $ty = $this->asFloat($operands[count($operands) - 1]) ?? 0.0;
                if ($op === 'TD') {
                    $leading = -$ty;
                }
                $lineMatrix = $this->multiplyMatrices([1.0, 0.0, 0.0, 1.0, $tx, $ty], $lineMatrix);
                $textMatrix = $lineMatrix;
            } elseif ($op === 'T*') {
                $lineMatrix = $this->multiplyMatrices([1.0, 0.0, 0.0, 1.0, 0.0, -$leading], $lineMatrix);
                $textMatrix = $lineMatrix;
            } elseif (in_array($op, ['Tj', "'", '"'], true) && count($operands) >= 1) {
                if ($op === "'" || $op === '"') {
                    $lineMatrix = $this->multiplyMatrices([1.0, 0.0, 0.0, 1.0, 0.0, -$leading], $lineMatrix);
                    $textMatrix = $lineMatrix;
                }
                $bytes = $operands[count($operands) - 1]['decoded'] ?? '';
                $survivors += $this->countOverlappingChars($bytes, $textMatrix, $ctm, $fontSize, $horizScale, $charSpace, $wordSpace, $rects);
                $adv = $this->measureAdvance($bytes, $fontSize, $horizScale, $charSpace, $wordSpace);
                $textMatrix[4] += $adv * $textMatrix[0];
                $textMatrix[5] += $adv * $textMatrix[1];
            } elseif ($op === 'TJ' && count($operands) >= 1 && $operands[count($operands) - 1]['kind'] === 'array') {
                foreach ($this->parseTjArrayItems($operands[count($operands) - 1]['raw']) as $item) {
                    if ($item['kind'] === 'num') {
                        $shift = (-((float) $item['raw']) / 1000.0) * $fontSize * $horizScale;
                        $textMatrix[4] += $shift * $textMatrix[0];
                        $textMatrix[5] += $shift * $textMatrix[1];
                    } else {
                        $survivors += $this->countOverlappingChars($item['decoded'], $textMatrix, $ctm, $fontSize, $horizScale, $charSpace, $wordSpace, $rects);
                        $adv = $this->measureAdvance($item['decoded'], $fontSize, $horizScale, $charSpace, $wordSpace);
                        $textMatrix[4] += $adv * $textMatrix[0];
                        $textMatrix[5] += $adv * $textMatrix[1];
                    }
                }
            }

            $operands = [];
        }

        return $survivors;
    }

    /**
     * Returns null if string is completely untouched, '' if completely stripped, or a replacement TJ command string.
     *
     * @param  array{0: float, 1: float, 2: float, 3: float, 4: float, 5: float}  $textMatrix
     * @param  array{0: float, 1: float, 2: float, 3: float, 4: float, 5: float}  $ctm
     * @param  list<array{x1: float, y1: float, x2: float, y2: float, rgb: array{float, float, float}}>  $rects
     * @param  list<string>  $removedTexts
     * @param  list<string>  $keptTexts
     */
    private function filterStringAgainstRects(
        string $textBytes,
        array $textMatrix,
        array $ctm,
        float $fontSize,
        float $horizScale,
        float $charSpace,
        float $wordSpace,
        array $rects,
        int &$strippedOperatorCount,
        array &$removedTexts,
        array &$keptTexts,
    ): ?string {
        if ($textBytes === '') {
            return null;
        }

        $len = strlen($textBytes);
        $cursorX = 0.0;
        $anyRemoved = false;
        $anyKept = false;
        $removedBuf = '';
        $keptBuf = '';
        $tjParts = [];
        $gapAccum = 0.0;

        for ($i = 0; $i < $len; $i++) {
            $ch = $textBytes[$i];
            $w = $this->measureCharAdvance($ch, $fontSize, $horizScale, $charSpace, $wordSpace);
            $bbox = $this->glyphUserBox($cursorX, $w, $textMatrix, $ctm, $fontSize);

            $hits = false;
            foreach ($rects as $rect) {
                if ($this->rectsOverlap($bbox[0], $bbox[1], $bbox[2], $bbox[3], $rect['x1'], $rect['y1'], $rect['x2'], $rect['y2'])) {
                    $hits = true;
                    break;
                }
            }

            if ($hits && ! ctype_space($ch)) {
                $anyRemoved = true;
                $removedBuf .= $ch;
                if ($keptBuf !== '') {
                    $tjParts[] = '('.$this->escapePdfLiteral($keptBuf).')';
                    $keptTexts[] = $keptBuf;
                    $keptBuf = '';
                }
                $gapAccum += $w;
            } else {
                if (! $hits && ! ctype_space($ch)) {
                    $anyKept = true;
                }
                if ($gapAccum > 0.001 && ! ctype_space($ch)) {
                    $tjUnits = -$gapAccum / max(0.01, $fontSize * $horizScale) * 1000.0;
                    $tjParts[] = sprintf('%.1F', $tjUnits);
                    $gapAccum = 0.0;
                }
                if ($gapAccum > 0.001 && ctype_space($ch)) {
                    $gapAccum += $w;
                } else {
                    $keptBuf .= $ch;
                }
            }

            $cursorX += $w;
        }

        if (! $anyRemoved) {
            if (trim($textBytes) !== '') {
                $keptTexts[] = $textBytes;
            }

            return null;
        }

        $strippedOperatorCount++;
        if (trim($removedBuf) !== '') {
            $removedTexts[] = $removedBuf;
        }

        if (! $anyKept) {
            return '';
        }

        if ($keptBuf !== '') {
            $tjParts[] = '('.$this->escapePdfLiteral($keptBuf).')';
            $keptTexts[] = $keptBuf;
        }

        if ($gapAccum > 0.001) {
            $tjUnits = -$gapAccum / max(0.01, $fontSize * $horizScale) * 1000.0;
            $tjParts[] = sprintf('%.1F', $tjUnits);
        }

        return '['.implode(' ', $tjParts).'] TJ';
    }

    /**
     * @param  array{0: float, 1: float, 2: float, 3: float, 4: float, 5: float}  $textMatrix
     * @param  array{0: float, 1: float, 2: float, 3: float, 4: float, 5: float}  $ctm
     * @param  list<array{x1: float, y1: float, x2: float, y2: float, rgb: array{float, float, float}}>  $rects
     * @param  list<string>  $removedTexts
     * @param  list<string>  $keptTexts
     */
    private function filterTextArrayAgainstRects(
        string $arrayRaw,
        array &$textMatrix,
        array $ctm,
        float $fontSize,
        float $horizScale,
        float $charSpace,
        float $wordSpace,
        array $rects,
        int &$strippedOperatorCount,
        array &$removedTexts,
        array &$keptTexts,
    ): ?string {
        $items = $this->parseTjArrayItems($arrayRaw);
        $outParts = [];
        $hasText = false;

        foreach ($items as $item) {
            if ($item['kind'] === 'num') {
                $shift = (-((float) $item['raw']) / 1000.0) * $fontSize * $horizScale;
                $textMatrix[4] += $shift * $textMatrix[0];
                $textMatrix[5] += $shift * $textMatrix[1];
                $outParts[] = $item['raw'];

                continue;
            }

            $bytes = $item['decoded'];
            $adv = $this->measureAdvance($bytes, $fontSize, $horizScale, $charSpace, $wordSpace);
            $filtered = $this->filterStringAgainstRects(
                $bytes,
                $textMatrix,
                $ctm,
                $fontSize,
                $horizScale,
                $charSpace,
                $wordSpace,
                $rects,
                $strippedOperatorCount,
                $removedTexts,
                $keptTexts,
            );

            if ($filtered === null) {
                $outParts[] = $item['raw'];
                if (trim($bytes) !== '') {
                    $hasText = true;
                }
            } elseif ($filtered === '') {
                $tjUnits = -$adv / max(0.01, $fontSize * $horizScale) * 1000.0;
                $outParts[] = sprintf('%.1F', $tjUnits);
            } else {
                // Extract inner items from "[...] TJ".
                $inner = trim(substr($filtered, 1, -4));
                $outParts[] = $inner;
                $hasText = true;
            }

            $textMatrix[4] += $adv * $textMatrix[0];
            $textMatrix[5] += $adv * $textMatrix[1];
        }

        return $hasText ? '['.implode(' ', $outParts).']' : null;
    }

    /**
     * @param  array{0: float, 1: float, 2: float, 3: float, 4: float, 5: float}  $textMatrix
     * @param  array{0: float, 1: float, 2: float, 3: float, 4: float, 5: float}  $ctm
     * @param  list<array{x1: float, y1: float, x2: float, y2: float, rgb: array{float, float, float}}>  $rects
     */
    private function countOverlappingChars(
        string $bytes,
        array $textMatrix,
        array $ctm,
        float $fontSize,
        float $horizScale,
        float $charSpace,
        float $wordSpace,
        array $rects,
    ): int {
        $count = 0;
        $cursorX = 0.0;
        $len = strlen($bytes);

        for ($i = 0; $i < $len; $i++) {
            $ch = $bytes[$i];
            $w = $this->measureCharAdvance($ch, $fontSize, $horizScale, $charSpace, $wordSpace);
            if (ctype_space($ch)) {
                $cursorX += $w;

                continue;
            }

            $bbox = $this->glyphUserBox($cursorX, $w, $textMatrix, $ctm, $fontSize);
            foreach ($rects as $rect) {
                if ($this->rectsOverlap($bbox[0], $bbox[1], $bbox[2], $bbox[3], $rect['x1'], $rect['y1'], $rect['x2'], $rect['y2'])) {
                    $count++;
                    break;
                }
            }

            $cursorX += $w;
        }

        return $count;
    }

    /**
     * @param  array{0: float, 1: float, 2: float, 3: float, 4: float, 5: float}  $textMatrix
     * @param  array{0: float, 1: float, 2: float, 3: float, 4: float, 5: float}  $ctm
     * @return array{0: float, 1: float, 2: float, 3: float}
     */
    private function glyphUserBox(float $localX, float $localWidth, array $textMatrix, array $ctm, float $fontSize): array
    {
        $combined = $this->multiplyMatrices($textMatrix, $ctm);
        $padY = $fontSize * 0.25;
        $topY = $fontSize * 1.05;

        $corners = [
            $this->transformPoint($localX, -$padY, $combined),
            $this->transformPoint($localX + $localWidth, -$padY, $combined),
            $this->transformPoint($localX, $topY, $combined),
            $this->transformPoint($localX + $localWidth, $topY, $combined),
        ];

        $xs = array_column($corners, 0);
        $ys = array_column($corners, 1);

        return [min($xs), min($ys), max($xs), max($ys)];
    }

    /**
     * @param  list<array{x1: float, y1: float, x2: float, y2: float, rgb: array{float, float, float}}>  $rects
     */
    private function buildOpaqueRectCommands(array $rects): string
    {
        $cmds = [];
        foreach ($rects as $rect) {
            [$r, $g, $b] = $rect['rgb'];
            $cmds[] = sprintf(
                'q %.3F %.3F %.3F rg %.2F %.2F %.2F %.2F re f Q',
                $r,
                $g,
                $b,
                $rect['x1'],
                $rect['y1'],
                max(0.1, $rect['x2'] - $rect['x1']),
                max(0.1, $rect['y2'] - $rect['y1']),
            );
        }

        return implode("\n", $cmds);
    }

    /**
     * @param  array<int, array{dictionary: string, stream: ?string}>  $objects
     * @param  list<array{x1: float, y1: float, x2: float, y2: float, rgb: array{float, float, float}}>  $rects
     */
    private function stripOverlappingAnnotations(string $pageDict, array &$objects, array $rects, int &$removedCount): string
    {
        $annotsObjId = null;
        $annotsBody = null;

        if (preg_match('/\/Annots\s+(\d+)\s+\d+\s+R(?![A-Za-z0-9])/', $pageDict, $indirectMatch) === 1) {
            $annotsObjId = (int) $indirectMatch[1];
            if (! isset($objects[$annotsObjId]) || preg_match('/\[([^\]]*)\]/s', $objects[$annotsObjId]['dictionary'], $arrMatch) !== 1) {
                throw new RedactionVerificationFailedException(
                    remainingGlyphCount: 0,
                    message: "Unable to resolve indirect /Annots object {$annotsObjId} for safe redaction.",
                );
            }
            $annotsBody = $arrMatch[1];
        } elseif (preg_match('/\/Annots\s*\[([^\]]*)\]/s', $pageDict, $match) === 1) {
            $annotsBody = $match[1];
        } else {
            return $pageDict;
        }

        $keptRefs = [];
        if (preg_match_all('/(\d+)\s+(\d+)\s+R/', $annotsBody, $refs) > 0) {
            foreach ($refs[1] as $idx => $idStr) {
                $annotId = (int) $idStr;
                $gen = $refs[2][$idx];
                if (! isset($objects[$annotId])) {
                    continue;
                }

                $annotRect = $this->parseBoxArray($objects[$annotId]['dictionary'], 'Rect');
                $overlaps = false;
                if ($annotRect !== null) {
                    $ax1 = min($annotRect[0], $annotRect[2]);
                    $ay1 = min($annotRect[1], $annotRect[3]);
                    $ax2 = max($annotRect[0], $annotRect[2]);
                    $ay2 = max($annotRect[1], $annotRect[3]);
                    foreach ($rects as $rect) {
                        if ($this->rectsOverlap($ax1, $ay1, $ax2, $ay2, $rect['x1'], $rect['y1'], $rect['x2'], $rect['y2'])) {
                            $overlaps = true;
                            break;
                        }
                    }
                }

                if ($overlaps) {
                    unset($objects[$annotId]);
                    $removedCount++;
                } else {
                    $keptRefs[] = "{$annotId} {$gen} R";
                }
            }
        }

        if ($annotsObjId !== null) {
            if ($keptRefs === []) {
                $objects[$annotsObjId] = [
                    'dictionary' => '[]',
                    'stream' => $objects[$annotsObjId]['stream'],
                ];

                return (string) preg_replace('/\/Annots\s+\d+\s+\d+\s+R(?![A-Za-z0-9])/', '', $pageDict);
            }

            $objects[$annotsObjId] = [
                'dictionary' => '['.implode(' ', $keptRefs).']',
                'stream' => $objects[$annotsObjId]['stream'],
            ];

            return $pageDict;
        }

        if ($keptRefs === []) {
            return (string) preg_replace('/\/Annots\s*\[[^\]]*\]/s', '', $pageDict);
        }

        return (string) preg_replace('/\/Annots\s*\[[^\]]*\]/s', '/Annots ['.implode(' ', $keptRefs).']', $pageDict);
    }

    /**
     * @param  array<int, array{dictionary: string, stream: ?string}>  $objects
     * @param  list<array{x1: float, y1: float, x2: float, y2: float, rgb: array{float, float, float}}>  $rects
     */
    private function countOverlappingAnnotations(string $pageDict, array $objects, array $rects): int
    {
        $annotsBody = null;

        if (preg_match('/\/Annots\s+(\d+)\s+\d+\s+R(?![A-Za-z0-9])/', $pageDict, $indirectMatch) === 1) {
            $annotsObjId = (int) $indirectMatch[1];
            if (! isset($objects[$annotsObjId]) || preg_match('/\[([^\]]*)\]/s', $objects[$annotsObjId]['dictionary'], $arrMatch) !== 1) {
                throw new RedactionVerificationFailedException(
                    remainingGlyphCount: 1,
                    message: "Unable to resolve indirect /Annots object {$annotsObjId} during redaction verification.",
                );
            }
            $annotsBody = $arrMatch[1];
        } elseif (preg_match('/\/Annots\s*\[([^\]]*)\]/s', $pageDict, $match) === 1) {
            $annotsBody = $match[1];
        } else {
            return 0;
        }

        $count = 0;
        if (preg_match_all('/(\d+)\s+\d+\s+R/', $annotsBody, $refs) > 0) {
            foreach ($refs[1] as $idStr) {
                $annotId = (int) $idStr;
                if (! isset($objects[$annotId])) {
                    continue;
                }
                $annotRect = $this->parseBoxArray($objects[$annotId]['dictionary'], 'Rect');
                if ($annotRect === null) {
                    continue;
                }
                $ax1 = min($annotRect[0], $annotRect[2]);
                $ay1 = min($annotRect[1], $annotRect[3]);
                $ax2 = max($annotRect[0], $annotRect[2]);
                $ay2 = max($annotRect[1], $annotRect[3]);
                foreach ($rects as $rect) {
                    if ($this->rectsOverlap($ax1, $ay1, $ax2, $ay2, $rect['x1'], $rect['y1'], $rect['x2'], $rect['y2'])) {
                        $count++;
                        break;
                    }
                }
            }
        }

        return $count;
    }

    /**
     * @return list<array{kind: 'op'|'num'|'str'|'hex'|'array'|'name', raw: string, decoded?: string}>
     */
    private function tokenizeContentStream(string $stream): array
    {
        $tokens = [];
        $len = strlen($stream);
        $i = 0;

        while ($i < $len) {
            $ch = $stream[$i];

            if (str_contains("\x00\t\n\x0C\r ", $ch)) {
                $i++;

                continue;
            }

            if ($ch === '%') {
                $i += strcspn($stream, "\r\n", $i);

                continue;
            }

            if ($ch === '(') {
                [$raw, $decoded, $i] = $this->readLiteralToken($stream, $i);
                $tokens[] = ['kind' => 'str', 'raw' => $raw, 'decoded' => $decoded];

                continue;
            }

            if ($ch === '<') {
                if ($i + 1 < $len && $stream[$i + 1] === '<') {
                    $end = strpos($stream, '>>', $i + 2);
                    $next = $end === false ? $len : $end + 2;
                    $tokens[] = ['kind' => 'name', 'raw' => substr($stream, $i, $next - $i)];
                    $i = $next;

                    continue;
                }
                $end = strpos($stream, '>', $i + 1);
                $next = $end === false ? $len : $end + 1;
                $raw = substr($stream, $i, $next - $i);
                $tokens[] = ['kind' => 'hex', 'raw' => $raw, 'decoded' => $this->decodeHexToken(substr($raw, 1, -1))];
                $i = $next;

                continue;
            }

            if ($ch === '[') {
                $start = $i;
                $depth = 1;
                $i++;
                while ($i < $len && $depth > 0) {
                    if ($stream[$i] === '(') {
                        [, , $i] = $this->readLiteralToken($stream, $i);

                        continue;
                    }
                    if ($stream[$i] === '[') {
                        $depth++;
                    } elseif ($stream[$i] === ']') {
                        $depth--;
                    }
                    $i++;
                }
                $tokens[] = ['kind' => 'array', 'raw' => substr($stream, $start, $i - $start)];

                continue;
            }

            if ($ch === '/') {
                $start = $i++;
                while ($i < $len && ! str_contains("\x00\t\n\x0C\r ()<>[]{}/%", $stream[$i])) {
                    $i++;
                }
                $tokens[] = ['kind' => 'name', 'raw' => substr($stream, $start, $i - $start)];

                continue;
            }

            $start = $i;
            while ($i < $len && ! str_contains("\x00\t\n\x0C\r ()<>[]{}/%", $stream[$i])) {
                $i++;
            }
            $word = substr($stream, $start, $i - $start);
            if ($word === '') {
                $i++;

                continue;
            }

            $tokens[] = is_numeric($word)
                ? ['kind' => 'num', 'raw' => $word]
                : ['kind' => 'op', 'raw' => $word];
        }

        return $tokens;
    }

    /**
     * @return list<array{kind: 'num'|'str'|'hex', raw: string, decoded: string}>
     */
    private function parseTjArrayItems(string $arrayRaw): array
    {
        $inner = substr($arrayRaw, 1, -1);
        $len = strlen($inner);
        $i = 0;
        $items = [];

        while ($i < $len) {
            $ch = $inner[$i];
            if (ctype_space($ch)) {
                $i++;

                continue;
            }

            if ($ch === '(') {
                [$raw, $decoded, $i] = $this->readLiteralToken($inner, $i);
                $items[] = ['kind' => 'str', 'raw' => $raw, 'decoded' => $decoded];

                continue;
            }

            if ($ch === '<') {
                $end = strpos($inner, '>', $i + 1);
                $next = $end === false ? $len : $end + 1;
                $raw = substr($inner, $i, $next - $i);
                $items[] = ['kind' => 'hex', 'raw' => $raw, 'decoded' => $this->decodeHexToken(substr($raw, 1, -1))];
                $i = $next;

                continue;
            }

            $start = $i;
            while ($i < $len && ! ctype_space($inner[$i]) && ! str_contains('()<>[]', $inner[$i])) {
                $i++;
            }
            $raw = substr($inner, $start, $i - $start);
            if ($raw !== '' && is_numeric($raw)) {
                $items[] = ['kind' => 'num', 'raw' => $raw, 'decoded' => ''];
            }
        }

        return $items;
    }

    /**
     * @return array{0: string, 1: string, 2: int}
     */
    private function readLiteralToken(string $src, int $start): array
    {
        $len = strlen($src);
        $i = $start + 1;
        $depth = 1;
        $decoded = '';

        while ($i < $len && $depth > 0) {
            $ch = $src[$i];
            if ($ch === '\\' && $i + 1 < $len) {
                $next = $src[$i + 1];
                $i += 2;
                if ($next >= '0' && $next <= '7') {
                    $octal = $next;
                    for ($k = 0; $k < 2 && $i < $len && $src[$i] >= '0' && $src[$i] <= '7'; $k++) {
                        $octal .= $src[$i++];
                    }
                    $decoded .= chr((int) octdec($octal) & 0xFF);

                    continue;
                }
                $decoded .= match ($next) {
                    'n' => "\n",
                    'r' => "\r",
                    't' => "\t",
                    'b' => "\x08",
                    'f' => "\f",
                    default => $next,
                };

                continue;
            }
            if ($ch === '(') {
                $depth++;
                $decoded .= $ch;
                $i++;

                continue;
            }
            if ($ch === ')') {
                $depth--;
                $i++;
                if ($depth > 0) {
                    $decoded .= $ch;
                }

                continue;
            }
            $decoded .= $ch;
            $i++;
        }

        return [substr($src, $start, $i - $start), $decoded, $i];
    }

    private function decodeHexToken(string $hex): string
    {
        $clean = (string) preg_replace('/\s+/', '', $hex);
        if ($clean === '' || preg_match('/^[0-9A-Fa-f]+$/', $clean) !== 1) {
            return '';
        }
        if (strlen($clean) % 2 === 1) {
            $clean .= '0';
        }
        $bin = hex2bin($clean);

        return is_string($bin) ? $bin : '';
    }

    private function escapePdfLiteral(string $value): string
    {
        return str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $value);
    }

    private function measureAdvance(string $bytes, float $fontSize, float $horizScale, float $charSpace, float $wordSpace): float
    {
        $sum = 0.0;
        $len = strlen($bytes);
        for ($i = 0; $i < $len; $i++) {
            $sum += $this->measureCharAdvance($bytes[$i], $fontSize, $horizScale, $charSpace, $wordSpace);
        }

        return $sum;
    }

    private function measureCharAdvance(string $ch, float $fontSize, float $horizScale, float $charSpace, float $wordSpace): float
    {
        $ord = ord($ch);
        $units = self::HELVETICA_WIDTHS[$ord] ?? 556;
        $extra = $charSpace + ($ord === 32 ? $wordSpace : 0.0);

        return (($units / 1000.0) * $fontSize + $extra) * $horizScale;
    }

    /**
     * @param  list<array{kind: string, raw: string, decoded?: string}>  $operands
     * @return array{0: float, 1: float, 2: float, 3: float, 4: float, 5: float}|null
     */
    private function extractMatrixOperands(array $operands): ?array
    {
        $slice = array_slice($operands, -6);
        if (count($slice) !== 6) {
            return null;
        }
        $nums = [];
        foreach ($slice as $item) {
            $f = $this->asFloat($item);
            if ($f === null) {
                return null;
            }
            $nums[] = $f;
        }

        return [$nums[0], $nums[1], $nums[2], $nums[3], $nums[4], $nums[5]];
    }

    /**
     * @param  array{kind: string, raw: string, decoded?: string}  $token
     */
    private function asFloat(array $token): ?float
    {
        return $token['kind'] === 'num' && is_numeric($token['raw']) ? (float) $token['raw'] : null;
    }

    /**
     * @param  array{0: float, 1: float, 2: float, 3: float, 4: float, 5: float}  $a
     * @param  array{0: float, 1: float, 2: float, 3: float, 4: float, 5: float}  $b
     * @return array{0: float, 1: float, 2: float, 3: float, 4: float, 5: float}
     */
    private function multiplyMatrices(array $a, array $b): array
    {
        return [
            ($a[0] * $b[0]) + ($a[1] * $b[2]),
            ($a[0] * $b[1]) + ($a[1] * $b[3]),
            ($a[2] * $b[0]) + ($a[3] * $b[2]),
            ($a[2] * $b[1]) + ($a[3] * $b[3]),
            ($a[4] * $b[0]) + ($a[5] * $b[2]) + $b[4],
            ($a[4] * $b[1]) + ($a[5] * $b[3]) + $b[5],
        ];
    }

    /**
     * @param  array{0: float, 1: float, 2: float, 3: float, 4: float, 5: float}  $m
     * @return array{0: float, 1: float}
     */
    private function transformPoint(float $x, float $y, array $m): array
    {
        return [
            ($x * $m[0]) + ($y * $m[2]) + $m[4],
            ($x * $m[1]) + ($y * $m[3]) + $m[5],
        ];
    }

    /**
     * @param  list<array{kind: string, raw: string, decoded?: string}>  $operands
     */
    private function renderOperation(array $operands, string $op): string
    {
        if ($operands === []) {
            return $op;
        }

        return implode(' ', array_map(static fn (array $t): string => $t['raw'], $operands)).' '.$op;
    }

    private function rectsOverlap(float $ax1, float $ay1, float $ax2, float $ay2, float $bx1, float $by1, float $bx2, float $by2): bool
    {
        return $ax1 < $bx2 && $ax2 > $bx1 && $ay1 < $by2 && $ay2 > $by1;
    }

    /**
     * @param  list<array{bbox: BoundingBox, page?: int|null, fill_color?: string}>  $boxes
     * @return array<int, list<array{bbox: BoundingBox, fill_color: string}>>
     */
    private function groupBoxesByPage(array $boxes, int $pageCount): array
    {
        $grouped = [];
        foreach ($boxes as $entry) {
            $bbox = $entry['bbox']->clamp();
            if ($bbox->w <= 0.0 || $bbox->h <= 0.0) {
                continue;
            }
            $fillColor = $entry['fill_color'] ?? '#000000';
            $page = $entry['page'] ?? null;

            if ($page === null) {
                for ($p = 1; $p <= max(1, $pageCount); $p++) {
                    $grouped[$p][] = ['bbox' => $bbox, 'fill_color' => $fillColor];
                }
            } elseif ($page >= 1 && $page <= max(1, $pageCount)) {
                $grouped[$page][] = ['bbox' => $bbox, 'fill_color' => $fillColor];
            }
        }

        return $grouped;
    }

    /**
     * @param  array{0: float, 1: float, 2: float, 3: float}  $pageBox
     * @return array{x1: float, y1: float, x2: float, y2: float, rgb: array{float, float, float}}
     */
    private function normalizedToUserRect(BoundingBox $box, array $pageBox): array
    {
        [$llx, $lly, $urx, $ury] = $pageBox;
        $w = max(1.0, $urx - $llx);
        $h = max(1.0, $ury - $lly);

        return [
            'x1' => $llx + ($box->x * $w),
            'x2' => $llx + ($box->right() * $w),
            'y1' => $ury - ($box->bottom() * $h),
            'y2' => $ury - ($box->y * $h),
            'rgb' => [0.0, 0.0, 0.0],
        ];
    }

    /**
     * @return array{float, float, float}
     */
    private function parseHexRgb(string $hex): array
    {
        if (preg_match('/^#?([0-9a-fA-F]{6})$/', trim($hex), $m) === 1) {
            return [
                round(hexdec(substr($m[1], 0, 2)) / 255.0, 3),
                round(hexdec(substr($m[1], 2, 2)) / 255.0, 3),
                round(hexdec(substr($m[1], 4, 2)) / 255.0, 3),
            ];
        }

        return [0.0, 0.0, 0.0];
    }

    /**
     * @return array{objects: array<int, array{dictionary: string, stream: ?string}>, root_id: int, info_id: ?int, version: string}|null
     */
    private function parseClassicPdf(string $bytes): ?array
    {
        if (preg_match('/%PDF-(\d+\.\d+)/', substr($bytes, 0, 1024), $verMatch) !== 1) {
            return null;
        }
        if (preg_match('/\/Type\s*\/XRef(?![A-Za-z])/', $bytes) === 1) {
            return null;
        }

        $rootId = 1;
        $infoId = null;
        if (preg_match_all('/trailer\s*<<(.+?)>>/s', $bytes, $trailers) > 0) {
            $last = end($trailers[1]);
            if (is_string($last)) {
                if (preg_match('/\/Root\s+(\d+)\s+\d+\s+R/', $last, $rm) === 1) {
                    $rootId = (int) $rm[1];
                }
                if (preg_match('/\/Info\s+(\d+)\s+\d+\s+R/', $last, $im) === 1) {
                    $infoId = (int) $im[1];
                }
            }
        }

        $objects = [];
        $len = strlen($bytes);
        $cursor = 0;

        while ($cursor < $len) {
            if (preg_match('/(\d+)\s+\d+\s+obj\b/', $bytes, $m, PREG_OFFSET_CAPTURE, $cursor) !== 1) {
                break;
            }
            $objId = (int) $m[1][0];
            $headerEnd = $m[0][1] + strlen($m[0][0]);
            $endObjPos = strpos($bytes, 'endobj', $headerEnd);
            if ($endObjPos === false) {
                break;
            }

            $streamPos = false;
            $dataStart = 0;
            $search = $headerEnd;
            while ($search < $endObjPos) {
                $cand = strpos($bytes, 'stream', $search);
                if ($cand === false || $cand >= $endObjPos) {
                    break;
                }
                $prev = $cand > 0 ? $bytes[$cand - 1] : "\n";
                $after = $cand + 6;
                if ($prev !== '/' && str_contains("\x00\t\n\x0C\r ()<>[]{}/%", $prev) && $after < $len) {
                    if ($bytes[$after] === "\r" && $after + 1 < $len && $bytes[$after + 1] === "\n") {
                        $streamPos = $cand;
                        $dataStart = $after + 2;
                        break;
                    }
                    if ($bytes[$after] === "\n" || $bytes[$after] === "\r") {
                        $streamPos = $cand;
                        $dataStart = $after + 1;
                        break;
                    }
                }
                $search = $after;
            }

            if ($streamPos !== false) {
                $dict = substr($bytes, $headerEnd, $streamPos - $headerEnd);
                $streamData = null;
                if (preg_match('/\/Length\s+(\d+)(?!\s+\d+\s+R)/', $dict, $lm) === 1) {
                    $decl = (int) $lm[1];
                    if ($decl >= 0 && $decl <= self::MAX_PDF_BYTES && ($dataStart + $decl) <= $len) {
                        $streamData = substr($bytes, $dataStart, $decl);
                        $afterEnd = strpos($bytes, 'endobj', $dataStart + $decl);
                        $cursor = $afterEnd !== false ? $afterEnd + 6 : $endObjPos + 6;
                        $objects[$objId] = ['dictionary' => trim($dict), 'stream' => $streamData];

                        continue;
                    }
                }
                $endStreamPos = strpos($bytes, 'endstream', $dataStart);
                if ($endStreamPos !== false) {
                    $streamData = rtrim(substr($bytes, $dataStart, $endStreamPos - $dataStart), "\r\n");
                    $afterEnd = strpos($bytes, 'endobj', $endStreamPos + 9);
                    $cursor = $afterEnd !== false ? $afterEnd + 6 : $endStreamPos + 9;
                } else {
                    $cursor = $endObjPos + 6;
                }
                $objects[$objId] = ['dictionary' => trim($dict), 'stream' => $streamData];
            } else {
                $objects[$objId] = ['dictionary' => trim(substr($bytes, $headerEnd, $endObjPos - $headerEnd)), 'stream' => null];
                $cursor = $endObjPos + 6;
            }
        }

        return $objects !== [] ? ['objects' => $objects, 'root_id' => $rootId, 'info_id' => $infoId, 'version' => $verMatch[1]] : null;
    }

    /**
     * @param  array<int, array{dictionary: string, stream: ?string}>  $objects
     * @return list<int>
     */
    private function findPageIds(array $objects): array
    {
        $ids = [];
        foreach ($objects as $objId => $obj) {
            if (preg_match('/\/Type\s*\/Page(?![A-Za-z])/', $obj['dictionary']) === 1) {
                $ids[] = $objId;
            }
        }

        return $ids;
    }

    /**
     * @param  array<int, array{dictionary: string, stream: ?string}>  $objects
     */
    private function resolvePageRotate(string $pageDict, array $objects): int
    {
        $currentDict = $pageDict;
        $visited = [];

        for ($depth = 0; $depth < 32; $depth++) {
            if (preg_match('/\/Rotate\s+(\d+)\s+\d+\s+R(?![A-Za-z0-9])/', $currentDict, $rm) === 1) {
                $rotObjId = (int) $rm[1];
                if (isset($objects[$rotObjId]) && preg_match('/^\s*(-?\d+)\s*$/', $objects[$rotObjId]['dictionary'], $val) === 1) {
                    return (((int) $val[1] % 360) + 360) % 360;
                }

                throw new RedactionVerificationFailedException(
                    remainingGlyphCount: 0,
                    message: 'Unable to resolve indirect page /Rotate entry for safe redaction.',
                );
            }

            if (preg_match('/\/Rotate\s+(-?\d+)(?![A-Za-z0-9.])/', $currentDict, $m) === 1) {
                return (((int) $m[1] % 360) + 360) % 360;
            }

            if (preg_match('/\/Rotate\b/', $currentDict) === 1) {
                throw new RedactionVerificationFailedException(
                    remainingGlyphCount: 0,
                    message: 'Unsupported page /Rotate entry cannot be safely redacted.',
                );
            }

            if (preg_match('/\/Parent\s+(\d+)\s+\d+\s+R/', $currentDict, $pm) !== 1) {
                break;
            }

            $parentId = (int) $pm[1];
            if (isset($visited[$parentId]) || ! isset($objects[$parentId])) {
                break;
            }
            $visited[$parentId] = true;
            $currentDict = $objects[$parentId]['dictionary'];
        }

        return 0;
    }

    private function assertSafeFormXObjectMatrix(string $formDict, int $pageNumber, int $formId): void
    {
        if (preg_match('/\/Matrix\b/', $formDict) !== 1) {
            return;
        }

        $pattern = '/\/Matrix\s*\[\s*(-?\d+(?:\.\d+)?)\s+(-?\d+(?:\.\d+)?)\s+(-?\d+(?:\.\d+)?)\s+(-?\d+(?:\.\d+)?)\s+(-?\d+(?:\.\d+)?)\s+(-?\d+(?:\.\d+)?)\s*\]/';
        if (preg_match($pattern, $formDict, $m) !== 1) {
            throw new RedactionVerificationFailedException(
                remainingGlyphCount: 0,
                message: "Form XObject {$formId} on page {$pageNumber} has an unparseable /Matrix entry and cannot be safely redacted.",
            );
        }

        $a = (float) $m[1];
        $b = (float) $m[2];
        $c = (float) $m[3];
        $d = (float) $m[4];
        $e = (float) $m[5];
        $f = (float) $m[6];

        if (
            abs($a - 1.0) > 1e-6
            || abs($b) > 1e-6
            || abs($c) > 1e-6
            || abs($d - 1.0) > 1e-6
            || abs($e) > 1e-6
            || abs($f) > 1e-6
        ) {
            throw new RedactionVerificationFailedException(
                remainingGlyphCount: 0,
                message: "Form XObject {$formId} on page {$pageNumber} uses a transformed /Matrix and cannot be safely redacted.",
            );
        }
    }

    /**
     * @param  array<int, array{dictionary: string, stream: ?string}>  $objects
     * @return array{0: float, 1: float, 2: float, 3: float}
     */
    private function resolvePageBox(string $pageDict, array $objects): array
    {
        $crop = $this->parseBoxArray($pageDict, 'CropBox');
        if ($crop !== null) {
            return $crop;
        }
        $media = $this->parseBoxArray($pageDict, 'MediaBox');
        if ($media !== null) {
            return $media;
        }
        if (preg_match('/\/Parent\s+(\d+)\s+\d+\s+R/', $pageDict, $pm) === 1 && isset($objects[(int) $pm[1]])) {
            $parentBox = $this->parseBoxArray($objects[(int) $pm[1]]['dictionary'], 'MediaBox');
            if ($parentBox !== null) {
                return $parentBox;
            }
        }

        return [0.0, 0.0, 612.0, 792.0];
    }

    /**
     * @return array{0: float, 1: float, 2: float, 3: float}|null
     */
    private function parseBoxArray(string $dict, string $boxName): ?array
    {
        $pattern = '/\/'.$boxName.'\s*\[\s*(-?\d+(?:\.\d+)?)\s+(-?\d+(?:\.\d+)?)\s+(-?\d+(?:\.\d+)?)\s+(-?\d+(?:\.\d+)?)\s*\]/';
        if (preg_match($pattern, $dict, $m) !== 1) {
            return null;
        }

        return [(float) $m[1], (float) $m[2], (float) $m[3], (float) $m[4]];
    }

    /**
     * @return list<int>
     */
    private function extractContentObjectIds(string $pageDict): array
    {
        if (preg_match('/\/Contents\s+(\d+)\s+\d+\s+R/', $pageDict, $single) === 1) {
            return [(int) $single[1]];
        }
        if (preg_match('/\/Contents\s*\[([^\]]+)\]/s', $pageDict, $list) === 1) {
            $ids = [];
            if (preg_match_all('/(\d+)\s+\d+\s+R/', $list[1], $refs) > 0) {
                foreach ($refs[1] as $ref) {
                    $ids[] = (int) $ref;
                }
            }

            return $ids;
        }

        return [];
    }

    /**
     * @param  array<int, array{dictionary: string, stream: ?string}>  $objects
     * @return list<int>
     */
    private function extractFormXObjectIds(string $pageDict, array $objects): array
    {
        $resDict = $pageDict;
        if (preg_match('/\/Resources\s+(\d+)\s+\d+\s+R/', $pageDict, $rm) === 1 && isset($objects[(int) $rm[1]])) {
            $resDict = $objects[(int) $rm[1]]['dictionary'];
        }

        $xObjDict = '';
        if (preg_match('/\/XObject\s+(\d+)\s+\d+\s+R/', $resDict, $xm) === 1 && isset($objects[(int) $xm[1]])) {
            $xObjDict = $objects[(int) $xm[1]]['dictionary'];
        } elseif (preg_match('/\/XObject\s*<<([^>]*)>>/s', $resDict, $xm) === 1) {
            $xObjDict = $xm[1];
        }

        if ($xObjDict === '') {
            return [];
        }

        $formIds = [];
        if (preg_match_all('/(\d+)\s+\d+\s+R/', $xObjDict, $refs) > 0) {
            foreach ($refs[1] as $idStr) {
                $id = (int) $idStr;
                if (isset($objects[$id]) && preg_match('/\/Subtype\s*\/Form(?![A-Za-z])/', $objects[$id]['dictionary']) === 1) {
                    $formIds[] = $id;
                }
            }
        }

        return array_values(array_unique($formIds));
    }

    /**
     * @param  array{dictionary: string, stream: ?string}  $object
     */
    private function decodeStream(array $object): ?string
    {
        $raw = $object['stream'];
        if ($raw === null) {
            return null;
        }
        if ($raw === '') {
            return '';
        }

        $dict = $object['dictionary'];
        if (preg_match('/\/Filter\b/', $dict) !== 1) {
            return strlen($raw) <= self::MAX_STREAM_BYTES ? $raw : null;
        }
        if (preg_match('/\/Filter\s*(?:\/FlateDecode|\[\s*\/FlateDecode\s*\])/', $dict) !== 1) {
            return null;
        }

        $inflated = @gzuncompress($raw, self::MAX_STREAM_BYTES);
        if (! is_string($inflated) && strlen($raw) > 2) {
            $inflated = @gzinflate(substr($raw, 2), self::MAX_STREAM_BYTES);
        }

        return is_string($inflated) ? $inflated : null;
    }

    /**
     * @return array{dictionary: string, stream: string}
     */
    private function encodeStreamObject(string $dict, string $content): array
    {
        $cleanDict = (string) preg_replace('/\/Filter\s*(?:\/FlateDecode|\[\s*\/FlateDecode\s*\])/', '', $dict);
        $cleanDict = (string) preg_replace('/\/DecodeParms\s*(?:<<[^>]*>>|\d+\s+\d+\s+R)/s', '', $cleanDict);

        $compressed = gzcompress($content, 6);
        if (is_string($compressed)) {
            $updatedDict = (string) preg_replace('/\/Length\s+\d+(?!\s+\d+\s+R)/', '/Length '.strlen($compressed), $cleanDict);
            if ($updatedDict === $cleanDict && ! str_contains($cleanDict, '/Length')) {
                $updatedDict = (string) preg_replace('/>>\s*$/', ' /Length '.strlen($compressed).' >>', $cleanDict);
            }
            $updatedDict = (string) preg_replace('/>>\s*$/', ' /Filter /FlateDecode >>', $updatedDict);

            return ['dictionary' => $updatedDict, 'stream' => $compressed];
        }

        $updatedDict = (string) preg_replace('/\/Length\s+\d+(?!\s+\d+\s+R)/', '/Length '.strlen($content), $cleanDict);

        return ['dictionary' => $updatedDict, 'stream' => $content];
    }

    /**
     * @param  array<int, array{dictionary: string, stream: ?string}>  $objects
     */
    private function assemblePdf(array $objects, int $rootId, ?int $infoId, string $version): string
    {
        ksort($objects);
        $buffer = "%PDF-{$version}\n%\xE2\xE3\xCF\xD3\n";
        $offsets = [0 => 0];
        $maxId = 0;

        foreach ($objects as $objId => $object) {
            $offsets[$objId] = strlen($buffer);
            $dict = trim($object['dictionary']);
            if ($object['stream'] !== null) {
                $len = strlen($object['stream']);
                if (preg_match('/\/Length\s+\d+(?!\s+\d+\s+R)/', $dict) === 1) {
                    $dict = (string) preg_replace('/\/Length\s+\d+(?!\s+\d+\s+R)/', "/Length {$len}", $dict);
                } else {
                    $dict = (string) preg_replace('/>>\s*$/', " /Length {$len} >>", $dict);
                }
                $buffer .= "{$objId} 0 obj\n{$dict}\nstream\n{$object['stream']}\nendstream\nendobj\n";
            } else {
                $buffer .= "{$objId} 0 obj\n{$dict}\nendobj\n";
            }
            if ($objId > $maxId) {
                $maxId = $objId;
            }
        }

        $xrefOffset = strlen($buffer);
        $size = $maxId + 1;
        $buffer .= "xref\n0 {$size}\n0000000000 65535 f \n";
        for ($id = 1; $id <= $maxId; $id++) {
            $offset = $offsets[$id] ?? 0;
            $buffer .= $offset > 0 ? sprintf("%010d 00000 n \n", $offset) : "0000000000 65535 f \n";
        }
        $infoEntry = ($infoId !== null && isset($objects[$infoId])) ? " /Info {$infoId} 0 R" : '';
        $buffer .= "trailer\n<< /Size {$size} /Root {$rootId} 0 R{$infoEntry} >>\nstartxref\n{$xrefOffset}\n%%EOF\n";

        return $buffer;
    }

    private function decryptToScratch(string $inputPath, string $outputPath, #[\SensitiveParameter] string $pdfPassword): string
    {
        $qpdf = $this->binaryLocator->locate('qpdf');
        if ($qpdf === null) {
            throw new BinaryNotFoundException('qpdf', "Binary 'qpdf' is required to decrypt encrypted PDFs before redaction.");
        }

        $process = new Process([$qpdf, '--decrypt', "--password={$pdfPassword}", '--', $inputPath, $outputPath]);
        $process->setTimeout((float) $this->timeoutSeconds());

        try {
            $process->mustRun();
        } catch (ProcessTimedOutException) {
            throw new OcrException('Timed out while decrypting PDF for redaction.', 'pdf_decrypt_timeout', 504);
        } catch (ProcessFailedException $e) {
            $stderr = str_replace($pdfPassword, LogRedactor::REDACTED, trim($e->getProcess()->getErrorOutput()));
            if (str_contains(strtolower($stderr), 'password')) {
                throw new PdfPasswordRequiredException(message: 'The provided PDF password was incorrect.');
            }

            throw new OcrException('Failed to decrypt PDF for redaction.', 'pdf_decrypt_failed', 500);
        }

        return $outputPath;
    }

    private function readBoundedPdf(string $path): string
    {
        $size = @filesize($path);
        if ($size === false || $size <= 0 || $size > self::MAX_PDF_BYTES) {
            throw new SecurityViolationException('PDF file exceeds redactor size guard.', 'pdf_size_limit');
        }
        $bytes = @file_get_contents($path, false, null, 0, self::MAX_PDF_BYTES);
        if (! is_string($bytes) || $bytes === '') {
            throw new SecurityViolationException('Failed to read PDF file.', 'pdf_unreadable');
        }

        return $bytes;
    }

    private function writeAtomic(string $outputPath, string $bytes): void
    {
        $dir = dirname($outputPath);
        if (! is_dir($dir) && ! @mkdir($dir, 0700, true) && ! is_dir($dir)) {
            throw new SecurityViolationException('Unable to create output directory for redacted PDF.', 'output_dir_unavailable');
        }

        $temp = $outputPath.'.'.bin2hex(random_bytes(6)).'.tmp';
        try {
            if (@file_put_contents($temp, $bytes, LOCK_EX) === false) {
                throw new OcrException('Failed to write verified redacted PDF.', 'pdf_redaction_write_failed', 500);
            }
            if (! @rename($temp, $outputPath)) {
                throw new OcrException('Failed to finalize verified redacted PDF.', 'pdf_redaction_write_failed', 500);
            }
        } finally {
            if (is_file($temp)) {
                @unlink($temp);
            }
        }
    }

    private function assertReadableInput(string $path): void
    {
        if (str_contains($path, "\0") || ! is_file($path)) {
            throw new SecurityViolationException('PDF input file does not exist or is not readable.', 'file_unreadable');
        }
        if (PHP_OS_FAMILY !== 'Windows' && ! is_readable($path)) {
            throw new SecurityViolationException('PDF input file is not readable.', 'file_unreadable');
        }
    }

    private function stringConfig(string $key): ?string
    {
        if (! function_exists('config')) {
            return null;
        }
        $v = config($key);

        return is_string($v) && trim($v) !== '' ? trim($v) : null;
    }

    private function timeoutSeconds(): int
    {
        if (! function_exists('config')) {
            return 60;
        }
        $v = config('ocr.limits.process_timeout_seconds', 60);

        return is_int($v) || is_numeric($v) ? max(1, (int) $v) : 60;
    }
}
