<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Exporters;

use Phoenixpev\Anagnosis\Contracts\OcrExporter;
use Phoenixpev\Anagnosis\Data\ExportArtifact;
use Phoenixpev\Anagnosis\Data\OcrResult;
use Phoenixpev\Anagnosis\Enums\ExportFormat;
use Phoenixpev\Anagnosis\Pdf\PurePhpSearchablePdfBuilder;

/**
 * PDF/A-2b conformance wrapper around PurePhpSearchablePdfBuilder (when page images
 * are supplied) or a standalone pure-PHP PDF 1.7 layout fallback, embedding an XMP
 * pdfaid:part=2/conformance=B metadata packet, GTS_PDFA1 sRGB OutputIntent with an
 * ICC v2.1 sRGB profile stream, and trailer /ID array.
 *
 * @api
 */
final class PdfaExporter implements OcrExporter
{
    public function __construct(
        private readonly PurePhpSearchablePdfBuilder $pdfBuilder = new PurePhpSearchablePdfBuilder,
    ) {}

    public function format(): ExportFormat
    {
        return ExportFormat::Pdfa;
    }

    public function mimeType(): string
    {
        return 'application/pdf';
    }

    public function extension(): string
    {
        return 'pdf';
    }

    public function export(OcrResult $result, array $options = []): ExportArtifact
    {
        $dpiRaw = $options['dpi'] ?? 300;
        $dpi = is_int($dpiRaw) || is_numeric($dpiRaw) ? max(72, min(1200, (int) $dpiRaw)) : 300;
        $title = is_string($options['title'] ?? null) && trim($options['title']) !== ''
            ? trim($options['title'])
            : ($result->id !== '' ? $result->id : 'OCR Archive');

        $basePdf = $this->resolveBasePdf($result, $options, $dpi);
        $contents = $this->applyPdfa2bMetadata($basePdf, $title, $result->fileHash);
        $filename = TxtExporter::buildFilename($result, $this->extension(), $options['filename'] ?? null);

        return new ExportArtifact(
            format: $this->format(),
            filename: $filename,
            mimeType: $this->mimeType(),
            contents: $contents,
            headers: [
                'Content-Type' => $this->mimeType(),
                'Content-Disposition' => 'attachment; filename="'.$filename.'"',
            ],
        );
    }

    /**
     * @param  array<string, mixed>  $options
     */
    private function resolveBasePdf(OcrResult $result, array $options, int $dpi): string
    {
        $pageImages = $options['page_images'] ?? null;
        if (is_array($pageImages) && $pageImages !== []) {
            /** @var array<int, string> $typedImages */
            $typedImages = [];
            foreach ($pageImages as $key => $path) {
                if (is_int($key) && is_string($path) && $path !== '') {
                    $typedImages[$key] = $path;
                }
            }
            if ($typedImages !== []) {
                return $this->pdfBuilder->build($typedImages, $result, $dpi);
            }
        }

        return (new PdfExporter)->export($result)->contents;
    }

    /**
     * Upgrade a single-xref PDF 1.4 buffer to PDF 1.7 with PDF/A-2b XMP Metadata,
     * OutputIntents (sRGB IEC61966-2.1), embedded ICC profile, and trailer /ID.
     */
    private function applyPdfa2bMetadata(string $basePdf, string $title, string $fileHash): string
    {
        $xrefPos = strrpos($basePdf, "\nxref\n");
        if ($xrefPos === false) {
            return $basePdf;
        }

        $bodyPart = substr($basePdf, 0, $xrefPos);
        $objects = $this->parseTopLevelObjects($bodyPart);
        if (! isset($objects[1])) {
            return $basePdf;
        }

        $maxId = max(array_keys($objects));
        $metadataId = $maxId + 1;
        $iccId = $maxId + 2;
        $intentId = $maxId + 3;

        $xmp = $this->buildXmpPacket($title);
        $objects[$metadataId] = sprintf(
            "<< /Type /Metadata /Subtype /XML /Length %d >>\nstream\n%s\nendstream",
            strlen($xmp),
            $xmp,
        );

        $iccBytes = $this->buildMinimalSrgbIccProfile();
        $compressedIcc = gzcompress($iccBytes, 6);
        if (is_string($compressedIcc)) {
            $objects[$iccId] = sprintf(
                "<< /N 3 /Filter /FlateDecode /Length %d >>\nstream\n%s\nendstream",
                strlen($compressedIcc),
                $compressedIcc,
            );
        } else {
            $objects[$iccId] = sprintf(
                "<< /N 3 /Length %d >>\nstream\n%s\nendstream",
                strlen($iccBytes),
                $iccBytes,
            );
        }

        $objects[$intentId] = sprintf(
            '<< /Type /OutputIntent /S /GTS_PDFA1 /OutputConditionIdentifier (sRGB IEC61966-2.1) /RegistryName (http://www.color.org) /Info (sRGB IEC61966-2.1) /DestOutputProfile %d 0 R >>',
            $iccId,
        );

        // Inject /Metadata and /OutputIntents into the Catalog dictionary (object 1).
        $catalog = rtrim($objects[1]);
        if (str_ends_with($catalog, '>>')) {
            $catalog = substr($catalog, 0, -2)
                ." /Metadata {$metadataId} 0 R /OutputIntents [{$intentId} 0 R] >>";
            $objects[1] = $catalog;
        }

        ksort($objects);
        $docIdHex = strtoupper(substr(hash('sha256', $title.'|'.$fileHash.'|pdfa-2b'), 0, 32));

        $buffer = "%PDF-1.7\n%\xE2\xE3\xCF\xD3\n";
        $offsets = [0 => 0];
        $highestId = max(array_keys($objects));

        foreach ($objects as $id => $objBody) {
            $offsets[$id] = strlen($buffer);
            $buffer .= "{$id} 0 obj\n{$objBody}\nendobj\n";
        }

        $newXrefOffset = strlen($buffer);
        $size = $highestId + 1;
        $buffer .= "xref\n0 {$size}\n0000000000 65535 f \n";

        for ($id = 1; $id <= $highestId; $id++) {
            $buffer .= sprintf("%010d 00000 n \n", $offsets[$id] ?? 0);
        }

        $buffer .= "trailer\n<< /Size {$size} /Root 1 0 R /ID [<{$docIdHex}> <{$docIdHex}>] >>\nstartxref\n{$newXrefOffset}\n%%EOF\n";

        return $buffer;
    }

    /**
     * @return array<int, string>
     */
    private function parseTopLevelObjects(string $bodyPart): array
    {
        $objects = [];
        $offset = 0;
        $length = strlen($bodyPart);

        while (preg_match('/(?:^|\n)(\d+)\s+0\s+obj\r?\n/', $bodyPart, $match, PREG_OFFSET_CAPTURE, $offset) === 1) {
            $id = (int) $match[1][0];
            $contentStart = $match[0][1] + strlen($match[0][0]);
            $searchFrom = $contentStart;

            // Skip declared binary stream payloads so embedded bytes cannot collide with "endobj".
            $streamMarkerPos = strpos($bodyPart, "\nstream\n", $contentStart);
            $plainEndPos = strpos($bodyPart, "\nendobj", $contentStart);
            if ($streamMarkerPos !== false && ($plainEndPos === false || $streamMarkerPos < $plainEndPos)) {
                $dictSlice = substr($bodyPart, $contentStart, $streamMarkerPos - $contentStart);
                if (preg_match('/\/Length\s+(\d+)\b/', $dictSlice, $lenMatch) === 1) {
                    $streamStart = $streamMarkerPos + strlen("\nstream\n");
                    $searchFrom = $streamStart + (int) $lenMatch[1];
                }
            }

            $endPos = strpos($bodyPart, "\nendobj", $searchFrom);
            if ($endPos === false) {
                break;
            }
            $objects[$id] = substr($bodyPart, $contentStart, $endPos - $contentStart);
            $offset = $endPos + strlen("\nendobj");
            if ($offset >= $length) {
                break;
            }
        }

        return $objects;
    }

    private function buildXmpPacket(string $title): string
    {
        $cleanTitle = (string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $title);
        $safeTitle = htmlspecialchars($cleanTitle, ENT_XML1 | ENT_QUOTES, 'UTF-8');
        $isoNow = gmdate('Y-m-d\TH:i:s\Z');

        return <<<XML
<?xpacket begin="\xEF\xBB\xBF" id="W5M0MpCehiHzreSzNTczkc9d"?>
<x:xmpmeta xmlns:x="adobe:ns:meta/">
  <rdf:RDF xmlns:rdf="http://www.w3.org/1999/02/22-rdf-syntax-ns#">
    <rdf:Description rdf:about="" xmlns:pdfaid="http://www.aiim.org/pdfa/ns/id/">
      <pdfaid:part>2</pdfaid:part>
      <pdfaid:conformance>B</pdfaid:conformance>
    </rdf:Description>
    <rdf:Description rdf:about="" xmlns:dc="http://purl.org/dc/elements/1.1/">
      <dc:format>application/pdf</dc:format>
      <dc:title>
        <rdf:Alt>
          <rdf:li xml:lang="x-default">{$safeTitle}</rdf:li>
        </rdf:Alt>
      </dc:title>
    </rdf:Description>
    <rdf:Description rdf:about="" xmlns:xmp="http://ns.adobe.com/xap/1.0/">
      <xmp:CreatorTool>phoenixpev/anagnosis</xmp:CreatorTool>
      <xmp:CreateDate>{$isoNow}</xmp:CreateDate>
      <xmp:ModifyDate>{$isoNow}</xmp:ModifyDate>
    </rdf:Description>
  </rdf:RDF>
</x:xmpmeta>
<?xpacket end="w"?>
XML;
    }

    /**
     * Build a compact, structurally valid ICC v2.1 sRGB display profile with D50 white point,
     * standard RGB XYZ primaries, gamma 2.2 TRC curves, desc, and cprt tags.
     */
    private function buildMinimalSrgbIccProfile(): string
    {
        $xyzTag = static fn (float $x, float $y, float $z): string => 'XYZ '
            ."\x00\x00\x00\x00"
            .pack('N', (int) round($x * 65536))
            .pack('N', (int) round($y * 65536))
            .pack('N', (int) round($z * 65536));

        $curvTag = 'curv'."\x00\x00\x00\x00".pack('N', 1).pack('n', (int) round(2.2 * 256))."\x00\x00";

        $descStr = "sRGB IEC61966-2.1\x00";
        $descTag = 'desc'."\x00\x00\x00\x00".pack('N', strlen($descStr)).$descStr.str_repeat("\x00", 80);

        $cprtStr = "Public Domain\x00";
        $cprtTag = 'text'."\x00\x00\x00\x00".$cprtStr;

        /** @var array<string, string> $tags */
        $tags = [
            'desc' => $descTag,
            'cprt' => $cprtTag,
            'wtpt' => $xyzTag(0.9505, 1.0000, 1.0890),
            'rXYZ' => $xyzTag(0.4361, 0.2225, 0.0139),
            'gXYZ' => $xyzTag(0.3851, 0.7169, 0.0971),
            'bXYZ' => $xyzTag(0.1431, 0.0606, 0.7141),
            'rTRC' => $curvTag,
            'gTRC' => $curvTag,
            'bTRC' => $curvTag,
        ];

        $headerSize = 128;
        $tagTableSize = 4 + (count($tags) * 12);
        $dataOffset = $headerSize + $tagTableSize;

        $tagTable = pack('N', count($tags));
        $tagData = '';

        foreach ($tags as $sig => $payload) {
            $padded = $payload;
            $rem = strlen($padded) % 4;
            if ($rem !== 0) {
                $padded .= str_repeat("\x00", 4 - $rem);
            }
            $tagTable .= $sig.pack('N', $dataOffset).pack('N', strlen($payload));
            $tagData .= $padded;
            $dataOffset += strlen($padded);
        }

        $totalSize = $headerSize + strlen($tagTable) + strlen($tagData);

        $header = pack('N', $totalSize)      // profile size
            .'    '                           // CMM type
            ."\x02\x10\x00\x00"               // version 2.1.0
            .'mntr'                           // device class: monitor
            .'RGB '                           // color space
            .'XYZ '                           // PCS
            .pack('nnnnnn', 2026, 1, 1, 0, 0, 0) // creation date
            .'acsp'                           // file signature
            .'APPL'                           // primary platform
            .pack('N', 0)                     // profile flags
            .'    '                           // manufacturer
            .'    '                           // model
            .pack('NN', 0, 0)                 // attributes
            .pack('N', 0)                     // rendering intent (perceptual)
            .pack('NNN', (int) round(0.9642 * 65536), 65536, (int) round(0.8249 * 65536)) // D50 illuminant
            .'    '                           // creator
            .str_repeat("\x00", 16)           // profile ID
            .str_repeat("\x00", 28);          // reserved

        return $header.$tagTable.$tagData;
    }
}
