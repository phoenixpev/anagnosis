<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Pdf;

use Phoenixpev\Anagnosis\Data\BoundingBox;
use Phoenixpev\Anagnosis\Exceptions\BinaryNotFoundException;
use Phoenixpev\Anagnosis\Exceptions\OcrException;
use Phoenixpev\Anagnosis\Exceptions\PdfPasswordRequiredException;
use Phoenixpev\Anagnosis\Exceptions\SecurityViolationException;
use Phoenixpev\Anagnosis\Storage\BinaryLocator;
use Phoenixpev\Anagnosis\Storage\ScratchFileManager;
use Phoenixpev\Anagnosis\Support\LogRedactor;
use Symfony\Component\Process\Exception\ProcessFailedException;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;

/**
 * Non-rasterizing PDF utility operations (rotate, crop, strip-metadata, merge, page-extract)
 * using argument-array qpdf/pdftk/gs (-dSAFER) when installed, with pure-PHP fallbacks for
 * unencrypted classic PDFs so operations work without external binaries on Windows.
 *
 * @api
 */
final class PdfUtility
{
    private const int MAX_PDF_BYTES = 52_428_800;

    public function __construct(
        private readonly BinaryLocator $binaryLocator = new BinaryLocator,
        private readonly PurePhpPdfInspector $inspector = new PurePhpPdfInspector,
        private readonly MetadataStripper $metadataStripper = new MetadataStripper,
        private readonly ScratchFileManager $scratchFiles = new ScratchFileManager,
    ) {}

    /**
     * Rotate pages without rasterizing by updating /Rotate dictionaries (or via qpdf/pdftk).
     *
     * @param  list<int>  $pageNumbers  1-based page numbers; empty rotates all pages
     */
    public function rotate(
        string $inputPath,
        string $outputPath,
        int $degrees,
        array $pageNumbers = [],
        #[\SensitiveParameter] ?string $pdfPassword = null,
    ): string {
        $this->assertReadableInput($inputPath);
        $this->assertValidOutputPath($outputPath);
        $normalizedDegrees = (($degrees % 360) + 360) % 360;

        if (! in_array($normalizedDegrees, [0, 90, 180, 270], true)) {
            throw new \InvalidArgumentException('PDF rotation degrees must be a multiple of 90.');
        }

        $this->guardEncryption($inputPath, $pdfPassword);
        $this->ensureParentDirectory($outputPath);

        $qpdf = $this->binaryLocator->locate('qpdf');
        if ($qpdf !== null) {
            $range = $pageNumbers !== [] ? implode(',', $this->sanitizePageNumbers($pageNumbers)) : '1-z';
            $args = [$qpdf];
            if ($pdfPassword !== null && $pdfPassword !== '') {
                $args[] = "--password={$pdfPassword}";
            }
            $args[] = "--rotate=+{$normalizedDegrees}:{$range}";
            $args[] = '--';
            $args[] = $inputPath;
            $args[] = $outputPath;
            $this->runProcess($args, 'pdf_rotate_failed', 'PDF rotation failed.', $pdfPassword);

            return $outputPath;
        }

        if ($pdfPassword !== null && $pdfPassword !== '') {
            throw new BinaryNotFoundException('qpdf', "Binary 'qpdf' is required to rotate encrypted PDFs.");
        }

        $parsed = $this->parseClassicPdf($this->readBoundedPdf($inputPath));
        $pageIds = $this->findPageIds($parsed['objects']);
        $targets = $this->sanitizePageNumbers($pageNumbers);

        foreach ($pageIds as $index => $pageObjId) {
            $pageNum = $index + 1;
            if ($targets !== [] && ! in_array($pageNum, $targets, true)) {
                continue;
            }

            $dict = $parsed['objects'][$pageObjId]['dictionary'];
            $current = 0;
            if (preg_match('/\/Rotate\s+(-?\d+)/', $dict, $match) === 1) {
                $current = (int) $match[1];
                $newAngle = (($current + $normalizedDegrees) % 360 + 360) % 360;
                $dict = (string) preg_replace('/\/Rotate\s+-?\d+/', "/Rotate {$newAngle}", $dict);
            } else {
                $newAngle = $normalizedDegrees;
                $dict = (string) preg_replace('/>>\s*$/', " /Rotate {$newAngle} >>", $dict);
            }

            $parsed['objects'][$pageObjId] = [
                'dictionary' => $dict,
                'stream' => $parsed['objects'][$pageObjId]['stream'],
            ];
        }

        $this->writeAtomic($outputPath, $this->assemblePdf($parsed['objects'], $parsed['root_id'], $parsed['info_id'], $parsed['version']));

        return $outputPath;
    }

    /**
     * Crop pages non-destructively using normalized top-left [0..1] coordinates mapped to /CropBox.
     *
     * @param  list<int>  $pageNumbers  1-based page numbers; empty crops all pages
     */
    public function crop(
        string $inputPath,
        string $outputPath,
        BoundingBox $normalizedBox,
        array $pageNumbers = [],
        #[\SensitiveParameter] ?string $pdfPassword = null,
    ): string {
        $this->assertReadableInput($inputPath);
        $this->assertValidOutputPath($outputPath);
        $box = $normalizedBox->clamp();

        if ($box->w <= 0.0 || $box->h <= 0.0) {
            throw new \InvalidArgumentException('Crop bounding box must have positive width and height.');
        }

        $this->guardEncryption($inputPath, $pdfPassword);
        $this->ensureParentDirectory($outputPath);

        if ($pdfPassword !== null && $pdfPassword !== '') {
            return $this->scratchFiles->withWorkspace(
                function (string $dir) use ($inputPath, $outputPath, $box, $pageNumbers, $pdfPassword): string {
                    $decrypted = $this->decryptToScratch($inputPath, $dir.DIRECTORY_SEPARATOR.'decrypted.pdf', $pdfPassword);

                    return $this->cropPurePhp($decrypted, $outputPath, $box, $pageNumbers);
                },
            );
        }

        return $this->cropPurePhp($inputPath, $outputPath, $box, $pageNumbers);
    }

    /**
     * Strip PDF /Info and XMP /Metadata entries without rasterizing page contents.
     */
    public function stripMetadata(
        string $inputPath,
        string $outputPath,
        #[\SensitiveParameter] ?string $pdfPassword = null,
    ): string {
        return $this->metadataStripper->stripPdf($inputPath, $outputPath, $pdfPassword);
    }

    /**
     * Merge multiple PDFs without rasterization.
     *
     * @param  list<string>  $inputPaths
     */
    public function merge(
        array $inputPaths,
        string $outputPath,
        #[\SensitiveParameter] ?string $pdfPassword = null,
    ): string {
        if ($inputPaths === []) {
            throw new \InvalidArgumentException('At least one PDF path is required to merge.');
        }

        $this->assertValidOutputPath($outputPath);
        foreach ($inputPaths as $path) {
            $this->assertReadableInput($path);
            $this->guardEncryption($path, $pdfPassword);
        }

        $this->ensureParentDirectory($outputPath);

        $qpdf = $this->binaryLocator->locate('qpdf');
        if ($qpdf !== null) {
            $args = [$qpdf, '--empty', '--pages'];
            foreach ($inputPaths as $path) {
                $args[] = $path;
                if ($pdfPassword !== null && $pdfPassword !== '') {
                    $args[] = "--password={$pdfPassword}";
                }
            }
            $args[] = '--';
            $args[] = $outputPath;
            $this->runProcess($args, 'pdf_merge_failed', 'PDF merge failed.', $pdfPassword);

            return $outputPath;
        }

        $pdftk = $this->binaryLocator->locate('pdftk');
        if ($pdftk !== null && ($pdfPassword === null || $pdfPassword === '')) {
            $args = [$pdftk, ...$inputPaths, 'cat', 'output', $outputPath];
            $this->runProcess($args, 'pdf_merge_failed', 'PDF merge failed.', $pdfPassword);

            return $outputPath;
        }

        $gs = $this->locateGhostscript();
        if ($gs !== null && ($pdfPassword === null || $pdfPassword === '')) {
            $args = [$gs, '-dSAFER', '-dBATCH', '-dNOPAUSE', '-q', '-sDEVICE=pdfwrite', "-sOutputFile={$outputPath}", ...$inputPaths];
            $this->runProcess($args, 'pdf_merge_failed', 'PDF merge failed.', $pdfPassword);

            return $outputPath;
        }

        if ($pdfPassword !== null && $pdfPassword !== '') {
            throw new BinaryNotFoundException('qpdf', "Binary 'qpdf' is required to merge encrypted PDFs.");
        }

        return $this->mergePurePhp($inputPaths, $outputPath);
    }

    /**
     * Extract a subset of 1-based page numbers into a new PDF without rasterization.
     *
     * @param  list<int>  $pageNumbers
     */
    public function extractPages(
        string $inputPath,
        string $outputPath,
        array $pageNumbers,
        #[\SensitiveParameter] ?string $pdfPassword = null,
    ): string {
        $this->assertReadableInput($inputPath);
        $this->assertValidOutputPath($outputPath);
        $targets = $this->sanitizePageNumbers($pageNumbers);

        if ($targets === []) {
            throw new \InvalidArgumentException('At least one positive 1-based page number is required.');
        }

        $this->guardEncryption($inputPath, $pdfPassword);
        $this->ensureParentDirectory($outputPath);

        $qpdf = $this->binaryLocator->locate('qpdf');
        if ($qpdf !== null) {
            $args = [$qpdf];
            if ($pdfPassword !== null && $pdfPassword !== '') {
                $args[] = "--password={$pdfPassword}";
            }
            $args[] = $inputPath;
            $args[] = '--pages';
            $args[] = '.';
            $args[] = implode(',', $targets);
            $args[] = '--';
            $args[] = $outputPath;
            $this->runProcess($args, 'pdf_extract_pages_failed', 'PDF page extraction failed.', $pdfPassword);

            return $outputPath;
        }

        $pdftk = $this->binaryLocator->locate('pdftk');
        if ($pdftk !== null && ($pdfPassword === null || $pdfPassword === '')) {
            $args = [$pdftk, $inputPath, 'cat', ...array_map(static fn (int $p): string => (string) $p, $targets), 'output', $outputPath];
            $this->runProcess($args, 'pdf_extract_pages_failed', 'PDF page extraction failed.', $pdfPassword);

            return $outputPath;
        }

        if ($pdfPassword !== null && $pdfPassword !== '') {
            throw new BinaryNotFoundException('qpdf', "Binary 'qpdf' is required to extract pages from encrypted PDFs.");
        }

        return $this->extractPagesPurePhp($inputPath, $outputPath, $targets);
    }

    /**
     * @param  list<int>  $pageNumbers
     */
    private function cropPurePhp(string $inputPath, string $outputPath, BoundingBox $box, array $pageNumbers): string
    {
        $parsed = $this->parseClassicPdf($this->readBoundedPdf($inputPath));
        $pageIds = $this->findPageIds($parsed['objects']);
        $targets = $this->sanitizePageNumbers($pageNumbers);

        foreach ($pageIds as $index => $pageObjId) {
            $pageNum = $index + 1;
            if ($targets !== [] && ! in_array($pageNum, $targets, true)) {
                continue;
            }

            $dict = $parsed['objects'][$pageObjId]['dictionary'];
            [$llx, $lly, $urx, $ury] = $this->resolvePageBox($dict, $parsed['objects']);
            $w = max(1.0, $urx - $llx);
            $h = max(1.0, $ury - $lly);

            $cropX1 = round($llx + ($box->x * $w), 2);
            $cropX2 = round($llx + ($box->right() * $w), 2);
            $cropY1 = round($ury - ($box->bottom() * $h), 2);
            $cropY2 = round($ury - ($box->y * $h), 2);
            $cropEntry = sprintf('/CropBox [%.2F %.2F %.2F %.2F]', $cropX1, $cropY1, $cropX2, $cropY2);

            if (preg_match('/\/CropBox\s*\[[^\]]+\]/', $dict) === 1) {
                $dict = (string) preg_replace('/\/CropBox\s*\[[^\]]+\]/', $cropEntry, $dict);
            } else {
                $dict = (string) preg_replace('/>>\s*$/', " {$cropEntry} >>", $dict);
            }

            $parsed['objects'][$pageObjId] = [
                'dictionary' => $dict,
                'stream' => $parsed['objects'][$pageObjId]['stream'],
            ];
        }

        $this->writeAtomic($outputPath, $this->assemblePdf($parsed['objects'], $parsed['root_id'], $parsed['info_id'], $parsed['version']));

        return $outputPath;
    }

    /**
     * @param  list<string>  $inputPaths
     */
    private function mergePurePhp(array $inputPaths, string $outputPath): string
    {
        /** @var array<int, array{dictionary: string, stream: ?string}> $mergedObjects */
        $mergedObjects = [];
        $nextId = 3; // 1 = Catalog, 2 = Pages
        /** @var list<int> $allPageIds */
        $allPageIds = [];

        foreach ($inputPaths as $inputPath) {
            $parsed = $this->parseClassicPdf($this->readBoundedPdf($inputPath));
            $sourceObjects = $parsed['objects'];
            $sourcePageIds = $this->findPageIds($sourceObjects);

            /** @var array<int, int> $idMap */
            $idMap = [];
            foreach (array_keys($sourceObjects) as $oldId) {
                if (in_array($oldId, $sourcePageIds, true) || ! $this->isStructuralRootObject($sourceObjects[$oldId]['dictionary'])) {
                    $idMap[$oldId] = $nextId++;
                }
            }

            foreach ($sourceObjects as $oldId => $obj) {
                if (! isset($idMap[$oldId])) {
                    continue;
                }

                $newId = $idMap[$oldId];
                $rewrittenDict = $this->remapIndirectRefs($obj['dictionary'], $idMap);

                if (in_array($oldId, $sourcePageIds, true)) {
                    $rewrittenDict = $this->replaceParentRef($rewrittenDict, 2);
                    $allPageIds[] = $newId;
                }

                $mergedObjects[$newId] = [
                    'dictionary' => $rewrittenDict,
                    'stream' => $obj['stream'],
                ];
            }
        }

        if ($allPageIds === []) {
            throw new OcrException('No pages found while merging PDFs.', 'pdf_merge_empty', 422);
        }

        $kids = implode(' ', array_map(static fn (int $id): string => "{$id} 0 R", $allPageIds));
        $mergedObjects[1] = ['dictionary' => '<< /Type /Catalog /Pages 2 0 R >>', 'stream' => null];
        $mergedObjects[2] = ['dictionary' => sprintf('<< /Type /Pages /Kids [%s] /Count %d >>', $kids, count($allPageIds)), 'stream' => null];
        ksort($mergedObjects);

        $this->writeAtomic($outputPath, $this->assemblePdf($mergedObjects, 1, null, '1.4'));

        return $outputPath;
    }

    /**
     * @param  list<int>  $targets
     */
    private function extractPagesPurePhp(string $inputPath, string $outputPath, array $targets): string
    {
        $parsed = $this->parseClassicPdf($this->readBoundedPdf($inputPath));
        $sourceObjects = $parsed['objects'];
        $allPageIds = $this->findPageIds($sourceObjects);

        /** @var list<int> $selectedPageIds */
        $selectedPageIds = [];
        foreach ($targets as $pageNum) {
            $idx = $pageNum - 1;
            if (isset($allPageIds[$idx])) {
                $selectedPageIds[] = $allPageIds[$idx];
            }
        }

        if ($selectedPageIds === []) {
            throw new OcrException('Requested page numbers are out of bounds for this PDF.', 'pdf_page_out_of_range', 422);
        }

        // BFS transitive dependency closure from selected pages (skipping /Parent to omit unselected siblings).
        /** @var array<int, true> $keep */
        $keep = [];
        $queue = $selectedPageIds;
        while ($queue !== []) {
            $current = array_shift($queue);
            if (isset($keep[$current]) || ! isset($sourceObjects[$current])) {
                continue;
            }
            $keep[$current] = true;

            $dictWithoutParent = (string) preg_replace('/\/Parent\s+\d+\s+\d+\s+R/', '', $sourceObjects[$current]['dictionary']);
            if (preg_match_all('/(\d+)\s+\d+\s+R/', $dictWithoutParent, $refs) > 0) {
                foreach ($refs[1] as $refStr) {
                    $refId = (int) $refStr;
                    if (! isset($keep[$refId]) && isset($sourceObjects[$refId])) {
                        $queue[] = $refId;
                    }
                }
            }
        }

        /** @var array<int, int> $idMap */
        $idMap = [];
        $nextId = 3;
        foreach (array_keys($keep) as $oldId) {
            $idMap[$oldId] = $nextId++;
        }

        /** @var array<int, array{dictionary: string, stream: ?string}> $outObjects */
        $outObjects = [];
        $outPageIds = [];
        foreach ($selectedPageIds as $oldPageId) {
            $outPageIds[] = $idMap[$oldPageId];
        }

        foreach (array_keys($keep) as $oldId) {
            $newId = $idMap[$oldId];
            $rewritten = $this->remapIndirectRefs($sourceObjects[$oldId]['dictionary'], $idMap);
            if (in_array($oldId, $selectedPageIds, true)) {
                $rewritten = $this->replaceParentRef($rewritten, 2);
            }
            $outObjects[$newId] = [
                'dictionary' => $rewritten,
                'stream' => $sourceObjects[$oldId]['stream'],
            ];
        }

        $kids = implode(' ', array_map(static fn (int $id): string => "{$id} 0 R", $outPageIds));
        $outObjects[1] = ['dictionary' => '<< /Type /Catalog /Pages 2 0 R >>', 'stream' => null];
        $outObjects[2] = ['dictionary' => sprintf('<< /Type /Pages /Kids [%s] /Count %d >>', $kids, count($outPageIds)), 'stream' => null];
        ksort($outObjects);

        $this->writeAtomic($outputPath, $this->assemblePdf($outObjects, 1, null, $parsed['version']));

        return $outputPath;
    }

    /**
     * @return array{objects: array<int, array{dictionary: string, stream: ?string}>, root_id: int, info_id: ?int, version: string}
     */
    private function parseClassicPdf(string $bytes): array
    {
        if (preg_match('/%PDF-(\d+\.\d+)/', substr($bytes, 0, 1024), $verMatch) !== 1) {
            throw new OcrException('Input file is not a valid PDF document.', 'invalid_pdf', 422);
        }

        if (preg_match('/\/Type\s*\/XRef(?![A-Za-z])/', $bytes) === 1) {
            throw new OcrException(
                'This PDF uses compressed cross-reference streams; install qpdf for non-rasterizing manipulation.',
                'pdf_xref_stream_unsupported',
                422,
            );
        }

        $rootId = 1;
        $infoId = null;

        if (preg_match_all('/trailer\s*<<(.+?)>>/s', $bytes, $trailers) > 0) {
            $lastTrailer = end($trailers[1]);
            if (is_string($lastTrailer)) {
                if (preg_match('/\/Root\s+(\d+)\s+\d+\s+R/', $lastTrailer, $rootMatch) === 1) {
                    $rootId = (int) $rootMatch[1];
                }
                if (preg_match('/\/Info\s+(\d+)\s+\d+\s+R/', $lastTrailer, $infoMatch) === 1) {
                    $infoId = (int) $infoMatch[1];
                }
            }
        }

        $objects = [];
        $length = strlen($bytes);
        $cursor = 0;

        while ($cursor < $length) {
            if (preg_match('/(\d+)\s+\d+\s+obj\b/', $bytes, $match, PREG_OFFSET_CAPTURE, $cursor) !== 1) {
                break;
            }

            $objId = (int) $match[1][0];
            $headerEnd = $match[0][1] + strlen($match[0][0]);
            $endObjPos = strpos($bytes, 'endobj', $headerEnd);
            if ($endObjPos === false) {
                break;
            }

            $streamPos = false;
            $dataStart = 0;
            $search = $headerEnd;

            while ($search < $endObjPos) {
                $candidate = strpos($bytes, 'stream', $search);
                if ($candidate === false || $candidate >= $endObjPos) {
                    break;
                }

                $prev = $candidate > 0 ? $bytes[$candidate - 1] : "\n";
                $after = $candidate + 6;
                if ($prev !== '/' && str_contains("\x00\t\n\x0C\r ()<>[]{}/%", $prev) && $after < $length) {
                    if ($bytes[$after] === "\r" && $after + 1 < $length && $bytes[$after + 1] === "\n") {
                        $streamPos = $candidate;
                        $dataStart = $after + 2;
                        break;
                    }
                    if ($bytes[$after] === "\n" || $bytes[$after] === "\r") {
                        $streamPos = $candidate;
                        $dataStart = $after + 1;
                        break;
                    }
                }
                $search = $after;
            }

            if ($streamPos !== false) {
                $dict = substr($bytes, $headerEnd, $streamPos - $headerEnd);
                $streamData = null;

                if (preg_match('/\/Length\s+(\d+)(?!\s+\d+\s+R)/', $dict, $lenMatch) === 1) {
                    $declaredLen = (int) $lenMatch[1];
                    if ($declaredLen >= 0 && $declaredLen <= self::MAX_PDF_BYTES && ($dataStart + $declaredLen) <= $length) {
                        $streamData = substr($bytes, $dataStart, $declaredLen);
                        $afterEnd = strpos($bytes, 'endobj', $dataStart + $declaredLen);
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
                $objects[$objId] = [
                    'dictionary' => trim(substr($bytes, $headerEnd, $endObjPos - $headerEnd)),
                    'stream' => null,
                ];
                $cursor = $endObjPos + 6;
            }
        }

        if ($objects === []) {
            throw new OcrException('Unable to parse objects from PDF document.', 'invalid_pdf', 422);
        }

        return [
            'objects' => $objects,
            'root_id' => $rootId,
            'info_id' => $infoId,
            'version' => $verMatch[1],
        ];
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
     * @return array{0: float, 1: float, 2: float, 3: float}
     */
    private function resolvePageBox(string $pageDict, array $objects): array
    {
        $candidate = $this->parseBoxArray($pageDict, 'MediaBox');
        if ($candidate !== null) {
            return $candidate;
        }

        if (preg_match('/\/Parent\s+(\d+)\s+\d+\s+R/', $pageDict, $parentMatch) === 1) {
            $parentId = (int) $parentMatch[1];
            if (isset($objects[$parentId])) {
                $parentBox = $this->parseBoxArray($objects[$parentId]['dictionary'], 'MediaBox');
                if ($parentBox !== null) {
                    return $parentBox;
                }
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

    private function isStructuralRootObject(string $dict): bool
    {
        return preg_match('/\/Type\s*\/(?:Catalog|Pages)(?![A-Za-z])/', $dict) === 1;
    }

    /**
     * @param  array<int, int>  $idMap
     */
    private function remapIndirectRefs(string $dict, array $idMap): string
    {
        return (string) preg_replace_callback(
            '/(\d+)\s+(\d+)\s+R/',
            static function (array $match) use ($idMap): string {
                $oldId = (int) $match[1];

                return isset($idMap[$oldId]) ? $idMap[$oldId].' 0 R' : $match[0];
            },
            $dict,
        );
    }

    private function replaceParentRef(string $dict, int $newParentId): string
    {
        if (preg_match('/\/Parent\s+\d+\s+\d+\s+R/', $dict) === 1) {
            return (string) preg_replace('/\/Parent\s+\d+\s+\d+\s+R/', "/Parent {$newParentId} 0 R", $dict);
        }

        return (string) preg_replace('/>>\s*$/', " /Parent {$newParentId} 0 R >>", $dict);
    }

    /**
     * @param  array<int, array{dictionary: string, stream: ?string}>  $objects
     */
    private function assemblePdf(array $objects, int $rootId, ?int $infoId, string $version): string
    {
        $safeVersion = preg_match('/^\d+\.\d+$/', $version) === 1 ? $version : '1.4';
        $buffer = "%PDF-{$safeVersion}\n%\xE2\xE3\xCF\xD3\n";
        $offsets = [0 => 0];
        $maxObjId = 0;

        foreach ($objects as $objId => $object) {
            $offsets[$objId] = strlen($buffer);
            $dict = trim($object['dictionary']);
            if ($object['stream'] !== null) {
                $streamLen = strlen($object['stream']);
                if (preg_match('/\/Length\s+\d+(?!\s+\d+\s+R)/', $dict) === 1) {
                    $dict = (string) preg_replace('/\/Length\s+\d+(?!\s+\d+\s+R)/', "/Length {$streamLen}", $dict);
                } else {
                    $dict = (string) preg_replace('/>>\s*$/', " /Length {$streamLen} >>", $dict);
                }
                $buffer .= "{$objId} 0 obj\n{$dict}\nstream\n{$object['stream']}\nendstream\nendobj\n";
            } else {
                $buffer .= "{$objId} 0 obj\n{$dict}\nendobj\n";
            }

            if ($objId > $maxObjId) {
                $maxObjId = $objId;
            }
        }

        $xrefOffset = strlen($buffer);
        $size = $maxObjId + 1;
        $buffer .= "xref\n0 {$size}\n";
        $buffer .= "0000000000 65535 f \n";

        for ($id = 1; $id <= $maxObjId; $id++) {
            $offset = $offsets[$id] ?? 0;
            $buffer .= $offset > 0
                ? sprintf("%010d 00000 n \n", $offset)
                : "0000000000 65535 f \n";
        }

        $infoEntry = ($infoId !== null && isset($objects[$infoId])) ? " /Info {$infoId} 0 R" : '';
        $buffer .= "trailer\n<< /Size {$size} /Root {$rootId} 0 R{$infoEntry} >>\nstartxref\n{$xrefOffset}\n%%EOF\n";

        return $buffer;
    }

    /**
     * @param  list<string>  $args
     */
    private function runProcess(array $args, string $errorCode, string $message, #[\SensitiveParameter] ?string $pdfPassword): void
    {
        $process = new Process($args);
        $process->setTimeout((float) $this->timeoutSeconds());

        try {
            $process->mustRun();
        } catch (ProcessTimedOutException) {
            throw new OcrException($message.' (timed out)', $errorCode, 504);
        } catch (ProcessFailedException $exception) {
            $rawStderr = trim($exception->getProcess()->getErrorOutput());
            $scrubbed = $pdfPassword !== null && $pdfPassword !== ''
                ? str_replace($pdfPassword, LogRedactor::REDACTED, $rawStderr)
                : $rawStderr;

            if (str_contains(strtolower($scrubbed), 'password')) {
                throw new PdfPasswordRequiredException(message: 'The provided PDF password was incorrect.');
            }

            $context = ['exit_code' => $exception->getProcess()->getExitCode()];
            if ($scrubbed !== '') {
                $context['stderr'] = (new LogRedactor)->redactString(mb_substr($scrubbed, 0, 500, 'UTF-8'));
            }

            throw new OcrException($message, $errorCode, 500, $context);
        }
    }

    private function decryptToScratch(string $inputPath, string $outputPath, #[\SensitiveParameter] string $pdfPassword): string
    {
        $qpdf = $this->binaryLocator->locate('qpdf');
        if ($qpdf === null) {
            throw new BinaryNotFoundException('qpdf', "Binary 'qpdf' is required to decrypt password-protected PDFs.");
        }

        $this->runProcess([$qpdf, '--decrypt', "--password={$pdfPassword}", '--', $inputPath, $outputPath], 'pdf_decrypt_failed', 'Failed to decrypt PDF.', $pdfPassword);

        return $outputPath;
    }

    private function locateGhostscript(): ?string
    {
        $configured = function_exists('config') ? config('ocr.drivers.pdf_native.gs_binary') : null;
        if (is_string($configured) && trim($configured) !== '') {
            return $this->binaryLocator->locate('gs', $configured);
        }

        return $this->binaryLocator->locate('gs')
            ?? (PHP_OS_FAMILY === 'Windows' ? $this->binaryLocator->locate('gswin64c') : null);
    }

    /**
     * @param  list<int>  $pageNumbers
     * @return list<int>
     */
    private function sanitizePageNumbers(array $pageNumbers): array
    {
        $clean = [];
        foreach ($pageNumbers as $page) {
            if ($page >= 1) {
                $clean[] = $page;
            }
        }

        return array_values(array_unique($clean));
    }

    private function guardEncryption(string $inputPath, #[\SensitiveParameter] ?string $pdfPassword): void
    {
        if ($this->inspector->isEncrypted($inputPath) && ($pdfPassword === null || $pdfPassword === '')) {
            throw new PdfPasswordRequiredException;
        }
    }

    private function readBoundedPdf(string $path): string
    {
        $size = @filesize($path);
        if ($size === false || $size <= 0 || $size > self::MAX_PDF_BYTES) {
            throw new SecurityViolationException('PDF file exceeds utility size guard.', 'pdf_size_limit');
        }

        $bytes = @file_get_contents($path, false, null, 0, self::MAX_PDF_BYTES);
        if (! is_string($bytes) || $bytes === '') {
            throw new SecurityViolationException('Failed to read PDF file.', 'pdf_unreadable');
        }

        return $bytes;
    }

    private function writeAtomic(string $outputPath, string $bytes): void
    {
        $this->ensureParentDirectory($outputPath);
        $temp = $outputPath.'.'.bin2hex(random_bytes(6)).'.tmp';
        try {
            if (@file_put_contents($temp, $bytes, LOCK_EX) === false) {
                throw new OcrException('Failed to write PDF output.', 'pdf_write_failed', 500);
            }
            if (! @rename($temp, $outputPath)) {
                throw new OcrException('Failed to finalize PDF output.', 'pdf_write_failed', 500);
            }
        } finally {
            if (is_file($temp)) {
                @unlink($temp);
            }
        }
    }

    private function ensureParentDirectory(string $path): void
    {
        $dir = dirname($path);
        if (! is_dir($dir) && ! @mkdir($dir, 0700, true) && ! is_dir($dir)) {
            throw new SecurityViolationException('Unable to create output directory.', 'output_dir_unavailable');
        }
    }

    private function assertReadableInput(string $path): void
    {
        if ($path === '' || str_contains($path, "\0") || str_starts_with($path, '-') || ! is_file($path)) {
            throw new SecurityViolationException('PDF input file does not exist or is not readable.', 'file_unreadable');
        }

        if (PHP_OS_FAMILY !== 'Windows' && ! is_readable($path)) {
            throw new SecurityViolationException('PDF input file is not readable.', 'file_unreadable');
        }
    }

    private function assertValidOutputPath(string $path): void
    {
        if ($path === '' || str_contains($path, "\0") || str_starts_with($path, '-')) {
            throw new SecurityViolationException('Invalid output path.', 'invalid_output_path');
        }
    }

    private function timeoutSeconds(): int
    {
        if (! function_exists('config')) {
            return 60;
        }

        $val = config('ocr.limits.process_timeout_seconds', 60);

        return is_int($val) || is_numeric($val) ? max(1, (int) $val) : 60;
    }
}
