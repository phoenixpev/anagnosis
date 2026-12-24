<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Pipeline\Specialized;

use Phoenixpev\Anagnosis\Data\BarcodeResult;
use Phoenixpev\Anagnosis\Data\BoundingBox;
use Phoenixpev\Anagnosis\Storage\BinaryLocator;
use Symfony\Component\Process\Exception\ProcessFailedException;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;

/**
 * Optional barcode / QR decoder invoking ZBar (`zbarimg`) strictly via Symfony Process
 * argument arrays when installed, returning an empty list cleanly when unavailable (e.g. Windows).
 *
 * @api
 */
final class BarcodeDecoder
{
    public function __construct(
        private readonly BinaryLocator $binaryLocator = new BinaryLocator,
    ) {}

    public function isAvailable(): bool
    {
        return $this->locateBinary() !== null;
    }

    /**
     * @return list<BarcodeResult>
     */
    public function decode(string $imagePath, int $page = 1): array
    {
        if ($imagePath === '' || str_contains($imagePath, "\0") || ! is_file($imagePath)) {
            return [];
        }

        $binary = $this->locateBinary();
        if ($binary === null) {
            return [];
        }

        $info = @getimagesize($imagePath);
        $imgW = is_array($info) && $info[0] > 0 ? $info[0] : 0;
        $imgH = is_array($info) && $info[1] > 0 ? $info[1] : 0;

        $process = new Process([$binary, '--quiet', '--xml', $imagePath]);
        $process->setTimeout((float) $this->timeoutSeconds());

        try {
            $process->run();
        } catch (ProcessTimedOutException|ProcessFailedException) {
            return [];
        }

        // Exit code 4 in zbarimg means "no barcodes found".
        if ($process->getExitCode() !== 0) {
            return [];
        }

        $xml = $process->getOutput();
        if (trim($xml) === '') {
            return [];
        }

        return $this->parseZbarXml($xml, max(1, $page), $imgW, $imgH);
    }

    /**
     * @return list<BarcodeResult>
     */
    private function parseZbarXml(string $xml, int $page, int $imgW, int $imgH): array
    {
        if (preg_match('/<!(?:DOCTYPE|ENTITY)\b/i', $xml) === 1) {
            return [];
        }

        $doc = new \DOMDocument;
        $prev = libxml_use_internal_errors(true);
        try {
            $loaded = $doc->loadXML($xml, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($prev);
        }

        if (! $loaded) {
            return [];
        }

        $xpath = new \DOMXPath($doc);
        $xpath->registerNamespace('z', 'http://zbar.sourceforge.net/2008/barcode');
        $symbols = $xpath->query('//z:symbol | //symbol');
        if ($symbols === false) {
            return [];
        }

        $results = [];
        foreach ($symbols as $symbol) {
            if (! $symbol instanceof \DOMElement) {
                continue;
            }

            $format = trim($symbol->getAttribute('type')) ?: 'unknown';
            $dataNodes = $xpath->query('./z:data | ./data', $symbol);
            $dataNode = $dataNodes !== false ? $dataNodes->item(0) : null;
            $value = $dataNode instanceof \DOMNode ? trim($dataNode->textContent) : '';

            if ($value === '') {
                continue;
            }

            $bbox = null;
            if ($imgW > 0 && $imgH > 0) {
                $polyNodes = $xpath->query('./z:polygon | ./polygon', $symbol);
                if ($polyNodes !== false && $polyNodes->length > 0 && $polyNodes->item(0) instanceof \DOMElement) {
                    $bbox = $this->polygonToBoundingBox($polyNodes->item(0)->getAttribute('points'), $imgW, $imgH);
                }
            }

            $results[] = new BarcodeResult(
                format: $format,
                value: $value,
                page: $page,
                bbox: $bbox,
            );
        }

        return $results;
    }

    private function polygonToBoundingBox(string $pointsAttr, int $imgW, int $imgH): ?BoundingBox
    {
        if (preg_match_all('/(-?\d+(?:\.\d+)?)\s*,\s*(-?\d+(?:\.\d+)?)/', $pointsAttr, $matches, PREG_SET_ORDER) < 2) {
            return null;
        }

        $minX = null;
        $minY = null;
        $maxX = null;
        $maxY = null;
        foreach ($matches as $m) {
            $x = (float) $m[1];
            $y = (float) $m[2];
            $minX = $minX === null ? $x : min($minX, $x);
            $minY = $minY === null ? $y : min($minY, $y);
            $maxX = $maxX === null ? $x : max($maxX, $x);
            $maxY = $maxY === null ? $y : max($maxY, $y);
        }

        if ($minX === null || $minY === null || $maxX === null || $maxY === null) {
            return null;
        }

        return BoundingBox::fromPixels($minX, $minY, max(0.0, $maxX - $minX), max(0.0, $maxY - $minY), $imgW, $imgH);
    }

    private function locateBinary(): ?string
    {
        $configured = function_exists('config') ? config('ocr.drivers.barcode.zbarimg_binary') : null;

        return $this->binaryLocator->locate('zbarimg', is_string($configured) ? $configured : null);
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
