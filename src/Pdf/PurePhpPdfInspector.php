<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Pdf;

use Phoenixpev\Anagnosis\Exceptions\PdfPasswordRequiredException;
use Phoenixpev\Anagnosis\Exceptions\SecurityViolationException;

/**
 * Binary-free pure-PHP PDF inspector: header validation, /Encrypt detection,
 * page counting, and memory-bounded text extraction for uncompressed and FlateDecode streams.
 *
 * @api
 */
final class PurePhpPdfInspector
{
    public function __construct(
        private readonly int $maxFileBytes = 52_428_800,
        private readonly int $maxStreamDecompressedBytes = 16_777_216,
        private readonly int $maxTotalDecompressedBytes = 67_108_864,
    ) {}

    /**
     * @return array{pdf_version: ?string, is_encrypted: bool, page_count: int, has_text: bool, text_preview: string}
     */
    public function inspect(string $path): array
    {
        $bytes = $this->readBoundedFile($path);
        $version = $this->detectVersion($bytes);
        $encrypted = $this->detectEncryptionInBytes($bytes);
        $pageCount = $this->countPagesInBytes($bytes);

        $textPreview = '';
        $hasText = false;

        if (! $encrypted && $version !== null) {
            $extracted = $this->extractTextFromBytes($bytes);
            $trimmed = trim($extracted);
            $hasText = $trimmed !== '';
            $textPreview = mb_substr($trimmed, 0, 500, 'UTF-8');
        }

        return [
            'pdf_version' => $version,
            'is_encrypted' => $encrypted,
            'page_count' => $pageCount,
            'has_text' => $hasText,
            'text_preview' => $textPreview,
        ];
    }

    public function isEncrypted(string $path): bool
    {
        $bytes = $this->readBoundedFile($path);

        return $this->detectEncryptionInBytes($bytes);
    }

    public function pageCount(string $path): int
    {
        $bytes = $this->readBoundedFile($path);

        return $this->countPagesInBytes($bytes);
    }

    /**
     * @throws PdfPasswordRequiredException
     */
    public function extractText(string $path): string
    {
        $pages = $this->extractPages($path);

        return implode(
            "\n\n",
            array_map(
                static fn (array $page): string => $page['text'],
                $pages,
            ),
        );
    }

    /**
     * @return list<array{page_number: int, text: string}>
     *
     * @throws PdfPasswordRequiredException
     */
    public function extractPages(string $path): array
    {
        $bytes = $this->readBoundedFile($path);

        if ($this->detectEncryptionInBytes($bytes)) {
            throw new PdfPasswordRequiredException;
        }

        $objects = $this->parseObjects($bytes);
        $pageObjectIds = $this->findPageObjectIds($objects);
        $totalDecompressed = 0;

        if ($pageObjectIds !== []) {
            $pages = [];
            $pageNumber = 1;

            foreach ($pageObjectIds as $pageObjId) {
                $pageDict = $objects[$pageObjId]['dictionary'] ?? '';
                $contentIds = $this->extractContentObjectIds($pageDict);
                $pageTextParts = [];

                foreach ($contentIds as $contentId) {
                    if (! isset($objects[$contentId])) {
                        continue;
                    }

                    $stream = $this->decodeObjectStream($objects[$contentId], $totalDecompressed);
                    if ($stream !== null) {
                        $text = trim($this->extractTextFromContentStream($stream));
                        if ($text !== '') {
                            $pageTextParts[] = $text;
                        }
                    }
                }

                $pages[] = [
                    'page_number' => $pageNumber,
                    'text' => implode("\n", $pageTextParts),
                ];
                $pageNumber++;
            }

            return $pages;
        }

        // Fallback when /Type /Page objects do not explicitly reference /Contents IDs.
        $parts = [];
        foreach ($objects as $object) {
            if ($this->isNonContentObject($object['dictionary'])) {
                continue;
            }

            $stream = $this->decodeObjectStream($object, $totalDecompressed);
            if ($stream === null) {
                continue;
            }

            $text = trim($this->extractTextFromContentStream($stream));
            if ($text !== '') {
                $parts[] = $text;
            }
        }

        return [
            [
                'page_number' => 1,
                'text' => implode("\n", $parts),
            ],
        ];
    }

    private function readBoundedFile(string $path): string
    {
        if (! $this->isReadableFile($path)) {
            throw new SecurityViolationException('PDF file does not exist or is not readable.', 'pdf_unreadable');
        }

        $size = filesize($path);
        if ($size === false || $size <= 0) {
            return '';
        }

        if ($size > $this->maxFileBytes) {
            throw new SecurityViolationException(
                'PDF file exceeds pure-PHP inspection memory guard.',
                'pdf_inspection_size_limit',
                ['max_file_bytes' => $this->maxFileBytes, 'actual_size_bytes' => $size],
            );
        }

        $contents = @file_get_contents($path, false, null, 0, $this->maxFileBytes);

        return is_string($contents) ? $contents : '';
    }

    private function isReadableFile(string $path): bool
    {
        if (! is_file($path)) {
            return false;
        }

        if (PHP_OS_FAMILY !== 'Windows') {
            return is_readable($path);
        }

        $handle = @fopen($path, 'rb');
        if ($handle === false) {
            return false;
        }
        fclose($handle);

        return true;
    }

    private function detectVersion(string $bytes): ?string
    {
        $head = substr($bytes, 0, 1024);

        if (preg_match('/%PDF-(\d+\.\d+)/', $head, $matches) === 1) {
            return $matches[1];
        }

        return null;
    }

    private function detectEncryptionInBytes(string $bytes): bool
    {
        if ($bytes === '' || ! str_contains($bytes, '/Encrypt')) {
            return false;
        }

        $structural = $this->stripStreams($bytes);

        return preg_match('/\/Encrypt(?:\s+\d+\s+\d+\s+R|\s*<<)/', $structural) === 1;
    }

    private function countPagesInBytes(string $bytes): int
    {
        if ($bytes === '' || $this->detectVersion($bytes) === null) {
            return 0;
        }

        $structural = $this->stripStreams($bytes);

        $maxTreeCount = 0;
        foreach ($this->extractTopLevelDictBodies($structural) as $dictBody) {
            if (
                preg_match('/\/Type\s*\/Pages(?![A-Za-z])/', $dictBody) === 1
                && preg_match('/\/Count\s+(\d+)/', $dictBody, $countMatch) === 1
            ) {
                $count = (int) $countMatch[1];
                if ($count > $maxTreeCount) {
                    $maxTreeCount = $count;
                }
            }
        }

        if ($maxTreeCount > 0) {
            return $maxTreeCount;
        }

        $directPages = preg_match_all('/\/Type\s*\/Page(?![A-Za-z])/', $structural);

        return is_int($directPages) ? $directPages : 0;
    }

    private function extractTextFromBytes(string $bytes): string
    {
        $objects = $this->parseObjects($bytes);
        $totalDecompressed = 0;
        $parts = [];

        foreach ($objects as $object) {
            if ($this->isNonContentObject($object['dictionary'])) {
                continue;
            }

            $stream = $this->decodeObjectStream($object, $totalDecompressed);
            if ($stream === null) {
                continue;
            }

            $text = trim($this->extractTextFromContentStream($stream));
            if ($text !== '') {
                $parts[] = $text;
            }
        }

        return implode("\n", $parts);
    }

    /**
     * Extract each PDF `<< ... >>` dictionary's own top-level content (nested dicts masked).
     *
     * @return list<string>
     */
    private function extractTopLevelDictBodies(string $structural): array
    {
        $bodies = [];
        $length = strlen($structural);
        $i = 0;
        /** @var list<string> $stack */
        $stack = [];

        while ($i < $length) {
            $chunkLen = strcspn($structural, '(<>', $i);
            if ($chunkLen > 0) {
                if ($stack !== []) {
                    $stack[count($stack) - 1] .= substr($structural, $i, $chunkLen);
                }
                $i += $chunkLen;

                continue;
            }

            $ch = $structural[$i];

            if ($ch === '(') {
                $end = $this->skipLiteralString($structural, $i, $length);
                if ($stack !== []) {
                    $stack[count($stack) - 1] .= ' ';
                }
                $i = $end;

                continue;
            }

            if ($ch === '<') {
                if ($i + 1 < $length && $structural[$i + 1] === '<') {
                    $stack[] = '';
                    $i += 2;

                    continue;
                }

                $end = strpos($structural, '>', $i + 1);
                $i = $end === false ? $length : $end + 1;

                continue;
            }

            if ($i + 1 < $length && $structural[$i + 1] === '>') {
                if ($stack !== []) {
                    $bodies[] = array_pop($stack);
                    if ($stack !== []) {
                        $stack[count($stack) - 1] .= ' ';
                    }
                }
                $i += 2;

                continue;
            }

            if ($stack !== []) {
                $stack[count($stack) - 1] .= $ch;
            }
            $i++;
        }

        return $bodies;
    }

    /**
     * Strip binary stream bodies using safe linear offset scanning so regexes never scan image bytes.
     */
    private function stripStreams(string $bytes): string
    {
        $length = strlen($bytes);
        $cursor = 0;
        $result = '';

        while ($cursor < $length) {
            $nextStream = strpos($bytes, 'stream', $cursor);
            $nextComment = strpos($bytes, '%', $cursor);
            $nextParen = strpos($bytes, '(', $cursor);

            $earliest = $nextStream;
            $kind = 'stream';

            if ($nextComment !== false && ($earliest === false || $nextComment < $earliest)) {
                $earliest = $nextComment;
                $kind = 'comment';
            }

            if ($nextParen !== false && ($earliest === false || $nextParen < $earliest)) {
                $earliest = $nextParen;
                $kind = 'string';
            }

            if ($earliest === false) {
                $result .= substr($bytes, $cursor);
                break;
            }

            if ($kind === 'comment') {
                $result .= substr($bytes, $cursor, $earliest - $cursor);
                $cursor = $earliest + strcspn($bytes, "\r\n", $earliest);

                continue;
            }

            if ($kind === 'string') {
                $endString = $this->skipLiteralString($bytes, $earliest, $length);
                $result .= substr($bytes, $cursor, $endString - $cursor);
                $cursor = $endString;

                continue;
            }

            $streamPos = $earliest;

            // Ensure "stream" is a standalone keyword, not part of "endstream", a name, or an identifier.
            $prevChar = $streamPos > 0 ? $bytes[$streamPos - 1] : "\n";
            $afterPos = $streamPos + 6;
            $validStart = $prevChar !== '/' && $this->isPdfTokenBoundary($prevChar);
            $validEol = false;

            if ($validStart && $afterPos < $length) {
                if ($bytes[$afterPos] === "\r" && ($afterPos + 1 < $length) && $bytes[$afterPos + 1] === "\n") {
                    $validEol = true;
                    $dataStart = $afterPos + 2;
                } elseif ($bytes[$afterPos] === "\n" || $bytes[$afterPos] === "\r") {
                    $validEol = true;
                    $dataStart = $afterPos + 1;
                } else {
                    $dataStart = $afterPos;
                }
            } else {
                $dataStart = $afterPos;
            }

            if (! $validStart || ! $validEol) {
                $result .= substr($bytes, $cursor, $afterPos - $cursor);
                $cursor = $afterPos;

                continue;
            }

            $result .= substr($bytes, $cursor, $streamPos - $cursor).' ';

            $endPos = strpos($bytes, 'endstream', $dataStart);
            if ($endPos === false) {
                break;
            }

            $cursor = $endPos + 9;
        }

        return $result;
    }

    /**
     * @return array<int, array{dictionary: string, stream: ?string}>
     */
    private function parseObjects(string $bytes): array
    {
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

            $hasStream = false;
            $streamPos = false;
            $dataStart = 0;
            $searchCursor = $headerEnd;

            while ($searchCursor < $endObjPos) {
                $candidate = strpos($bytes, 'stream', $searchCursor);
                if ($candidate === false || $candidate >= $endObjPos) {
                    break;
                }

                $prevChar = $candidate > 0 ? $bytes[$candidate - 1] : "\n";
                $afterStream = $candidate + 6;
                $validStart = $prevChar !== '/' && $this->isPdfTokenBoundary($prevChar);

                if ($validStart && $afterStream < $length) {
                    if ($bytes[$afterStream] === "\r" && ($afterStream + 1 < $length) && $bytes[$afterStream + 1] === "\n") {
                        $hasStream = true;
                        $streamPos = $candidate;
                        $dataStart = $afterStream + 2;
                        break;
                    }
                    if ($bytes[$afterStream] === "\n" || $bytes[$afterStream] === "\r") {
                        $hasStream = true;
                        $streamPos = $candidate;
                        $dataStart = $afterStream + 1;
                        break;
                    }
                }

                $searchCursor = $afterStream;
            }

            if ($hasStream && $streamPos !== false) {
                $dictionary = substr($bytes, $headerEnd, $streamPos - $headerEnd);
                $skipStreamCopy = $this->isNonContentObject($dictionary);
                $streamData = null;

                // Prefer explicit /Length when integer so binary "endstream" bytes cannot truncate early.
                if (preg_match('/\/Length\s+(\d+)(?!\s+\d+\s+R)/', $dictionary, $lenMatch) === 1) {
                    $declaredLength = (int) $lenMatch[1];
                    if ($declaredLength >= 0 && $declaredLength <= $this->maxFileBytes && ($dataStart + $declaredLength) <= $length) {
                        if (! $skipStreamCopy) {
                            $streamData = substr($bytes, $dataStart, $declaredLength);
                        }
                        $afterStreamData = strpos($bytes, 'endobj', $dataStart + $declaredLength);
                        $cursor = $afterStreamData !== false ? $afterStreamData + 6 : $endObjPos + 6;
                        $objects[$objId] = [
                            'dictionary' => $dictionary,
                            'stream' => $streamData,
                        ];

                        continue;
                    }
                }

                $endStreamPos = strpos($bytes, 'endstream', $dataStart);
                if ($endStreamPos !== false) {
                    if (! $skipStreamCopy) {
                        $streamData = rtrim(substr($bytes, $dataStart, $endStreamPos - $dataStart), "\r\n");
                    }
                    $afterEndStream = strpos($bytes, 'endobj', $endStreamPos + 9);
                    $cursor = $afterEndStream !== false ? $afterEndStream + 6 : $endStreamPos + 9;
                } else {
                    $cursor = $endObjPos + 6;
                }

                $objects[$objId] = [
                    'dictionary' => $dictionary,
                    'stream' => $streamData,
                ];
            } else {
                $objects[$objId] = [
                    'dictionary' => substr($bytes, $headerEnd, $endObjPos - $headerEnd),
                    'stream' => null,
                ];
                $cursor = $endObjPos + 6;
            }
        }

        return $objects;
    }

    /**
     * @param  array<int, array{dictionary: string, stream: ?string}>  $objects
     * @return list<int>
     */
    private function findPageObjectIds(array $objects): array
    {
        $pageIds = [];

        foreach ($objects as $objId => $object) {
            if (preg_match('/\/Type\s*\/Page(?![A-Za-z])/', $object['dictionary']) === 1) {
                $pageIds[] = $objId;
            }
        }

        return $pageIds;
    }

    /**
     * @return list<int>
     */
    private function extractContentObjectIds(string $pageDictionary): array
    {
        if (preg_match('/\/Contents\s+(\d+)\s+\d+\s+R/', $pageDictionary, $single) === 1) {
            return [(int) $single[1]];
        }

        if (preg_match('/\/Contents\s*\[([^\]]+)\]/s', $pageDictionary, $listMatch) === 1) {
            $ids = [];
            if (preg_match_all('/(\d+)\s+\d+\s+R/', $listMatch[1], $refs) > 0) {
                foreach ($refs[1] as $ref) {
                    $ids[] = (int) $ref;
                }
            }

            return $ids;
        }

        return [];
    }

    private function isNonContentObject(string $dictionary): bool
    {
        return preg_match('/\/(?:Subtype\s*\/(?:Image|Form|XML)|Type\s*\/(?:Font|FontDescriptor|Metadata|XRef|ObjStm))/', $dictionary) === 1;
    }

    /**
     * @param  array{dictionary: string, stream: ?string}  $object
     */
    private function decodeObjectStream(array $object, int &$totalDecompressed): ?string
    {
        $raw = $object['stream'];
        if ($raw === null || $raw === '') {
            return null;
        }

        $remainingBudget = $this->maxTotalDecompressedBytes - $totalDecompressed;
        if ($remainingBudget <= 0) {
            return null;
        }

        $limit = min($this->maxStreamDecompressedBytes, $remainingBudget);
        $dictionary = $object['dictionary'];

        if (preg_match('/\/Filter\b/', $dictionary) !== 1) {
            $decoded = substr($raw, 0, $limit);
            $totalDecompressed += strlen($decoded);

            return $decoded;
        }

        // Only decode single /FlateDecode streams safely; skip chained/binary image filters.
        if (
            preg_match('/\/Filter\s*(?:\/FlateDecode|\[\s*\/FlateDecode\s*\])/', $dictionary) !== 1
            || preg_match('/\/(?:ASCII85Decode|ASCIIHexDecode|LZWDecode|RunLengthDecode|CCITTFaxDecode|JBIG2Decode|DCTDecode|JPXDecode)/', $dictionary) === 1
        ) {
            return null;
        }

        $inflated = @gzuncompress($raw, $limit);
        if (! is_string($inflated) && strlen($raw) > 2) {
            $inflated = @gzinflate(substr($raw, 2), $limit);
        }

        if (! is_string($inflated)) {
            return null;
        }

        $totalDecompressed += strlen($inflated);

        return $inflated;
    }

    private function extractTextFromContentStream(string $stream): string
    {
        if (! str_contains($stream, 'BT')) {
            return '';
        }

        $lines = [];
        $length = strlen($stream);
        $i = 0;
        $inTextObject = false;
        $blockStart = 0;

        while ($i < $length) {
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
                $i = $this->skipLiteralString($stream, $i, $length);

                continue;
            }

            if ($ch === '<') {
                if ($i + 1 < $length && $stream[$i + 1] === '<') {
                    $i += 2;

                    continue;
                }

                $end = strpos($stream, '>', $i + 1);
                $i = $end === false ? $length : $end + 1;

                continue;
            }

            if ($ch === '>') {
                $i += ($i + 1 < $length && $stream[$i + 1] === '>') ? 2 : 1;

                continue;
            }

            if ($ch === '/') {
                $i++;
                while ($i < $length && ! $this->isPdfTokenBoundary($stream[$i])) {
                    $i++;
                }

                continue;
            }

            if (str_contains('[]{}()', $ch)) {
                $i++;

                continue;
            }

            $tokenStart = $i;
            while ($i < $length && ! $this->isPdfTokenBoundary($stream[$i])) {
                $i++;
            }
            $token = substr($stream, $tokenStart, $i - $tokenStart);

            if (! $inTextObject && $token === 'BT') {
                $inTextObject = true;
                $blockStart = $i;
            } elseif ($inTextObject && $token === 'ET') {
                $blockText = $this->parseTextBlock(substr($stream, $blockStart, $tokenStart - $blockStart));
                if ($blockText !== '') {
                    $lines[] = $blockText;
                }
                $inTextObject = false;
            }
        }

        return implode("\n", $lines);
    }

    private function isPdfTokenBoundary(string $ch): bool
    {
        return str_contains("\x00\t\n\x0C\r ()<>[]{}/%", $ch);
    }

    private function skipLiteralString(string $stream, int $start, int $length): int
    {
        $i = $start + 1;
        $depth = 1;

        while ($i < $length && $depth > 0) {
            $ch = $stream[$i];

            if ($ch === '\\') {
                $i += 2;

                continue;
            }

            if ($ch === '(') {
                $depth++;
            } elseif ($ch === ')') {
                $depth--;
            }

            $i++;
        }

        return min($i, $length);
    }

    private function parseTextBlock(string $block): string
    {
        $output = '';
        $length = strlen($block);
        $i = 0;
        $lastY = null;
        $pendingTokens = [];

        while ($i < $length) {
            $ch = $block[$i];

            if (ctype_space($ch)) {
                $i++;

                continue;
            }

            // Skip PDF comments inside content streams.
            if ($ch === '%') {
                $eol = strpos($block, "\n", $i);
                $i = $eol === false ? $length : $eol + 1;

                continue;
            }

            // Literal string (...)
            if ($ch === '(') {
                [$decoded, $i] = $this->readLiteralString($block, $i);
                $pendingTokens[] = ['type' => 'string', 'value' => $decoded];

                continue;
            }

            // Hex string <...> (skip dictionary delimiters << and >>)
            if ($ch === '<' && ($i + 1 >= $length || $block[$i + 1] !== '<')) {
                [$decoded, $i] = $this->readHexString($block, $i);
                $pendingTokens[] = ['type' => 'string', 'value' => $decoded];

                continue;
            }

            // Array [...] for TJ operator.
            if ($ch === '[') {
                [$arrayText, $i] = $this->readTextArray($block, $i);
                $pendingTokens[] = ['type' => 'array_text', 'value' => $arrayText];

                continue;
            }

            // Name token /F1 etc.
            if ($ch === '/') {
                $i++;
                while ($i < $length && ! ctype_space($block[$i]) && ! str_contains('()<>[]{}/%', $block[$i])) {
                    $i++;
                }

                continue;
            }

            // Number or operator word.
            $start = $i;
            while ($i < $length && ! ctype_space($block[$i]) && ! str_contains('()<>[]{}/%', $block[$i])) {
                $i++;
            }
            $token = substr($block, $start, $i - $start);

            if ($token === '') {
                $i++;

                continue;
            }

            if (is_numeric($token)) {
                $pendingTokens[] = ['type' => 'number', 'value' => (float) $token];

                continue;
            }

            // Handle text-positioning and text-showing operators.
            if ($token === 'Tj') {
                $lastString = $this->popLastStringToken($pendingTokens);
                if ($lastString !== '') {
                    $output .= $lastString;
                }
                $pendingTokens = [];
            } elseif ($token === 'TJ') {
                $lastArray = $this->popLastStringToken($pendingTokens);
                if ($lastArray !== '') {
                    $output .= $lastArray;
                }
                $pendingTokens = [];
            } elseif ($token === "'" || $token === '"') {
                if ($output !== '' && ! str_ends_with($output, "\n")) {
                    $output .= "\n";
                }
                $lastString = $this->popLastStringToken($pendingTokens);
                if ($lastString !== '') {
                    $output .= $lastString;
                }
                $pendingTokens = [];
            } elseif ($token === 'T*') {
                if ($output !== '' && ! str_ends_with($output, "\n")) {
                    $output .= "\n";
                }
                $pendingTokens = [];
            } elseif ($token === 'Td' || $token === 'TD') {
                $ty = $this->numberAtFromEnd($pendingTokens, 1);
                if ($ty !== null && abs($ty) > 1.0 && $output !== '' && ! str_ends_with($output, "\n")) {
                    $output .= "\n";
                }
                $pendingTokens = [];
            } elseif ($token === 'Tm') {
                $y = $this->numberAtFromEnd($pendingTokens, 1);
                if ($y !== null && $lastY !== null && abs($y - $lastY) > 1.0 && $output !== '' && ! str_ends_with($output, "\n")) {
                    $output .= "\n";
                } elseif ($y !== null && $lastY !== null && $output !== '' && ! str_ends_with($output, ' ') && ! str_ends_with($output, "\n")) {
                    $output .= ' ';
                }
                if ($y !== null) {
                    $lastY = $y;
                }
                $pendingTokens = [];
            } else {
                $pendingTokens = [];
            }
        }

        return trim($output);
    }

    /**
     * @return array{0: string, 1: int}
     */
    private function readLiteralString(string $block, int $start): array
    {
        $length = strlen($block);
        $i = $start + 1;
        $depth = 1;
        $buffer = '';

        while ($i < $length && $depth > 0) {
            $ch = $block[$i];

            if ($ch === '\\' && $i + 1 < $length) {
                $next = $block[$i + 1];
                $i += 2;

                if ($next === "\r" && $i < $length && $block[$i] === "\n") {
                    $i++;

                    continue;
                }

                if ($next === "\n" || $next === "\r") {
                    continue;
                }

                if ($next >= '0' && $next <= '7') {
                    $octal = $next;
                    for ($k = 0; $k < 2 && $i < $length && $block[$i] >= '0' && $block[$i] <= '7'; $k++) {
                        $octal .= $block[$i];
                        $i++;
                    }
                    $buffer .= chr((int) octdec($octal) & 0xFF);

                    continue;
                }

                $buffer .= match ($next) {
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
                $buffer .= $ch;
                $i++;

                continue;
            }

            if ($ch === ')') {
                $depth--;
                $i++;
                if ($depth > 0) {
                    $buffer .= $ch;
                }

                continue;
            }

            $buffer .= $ch;
            $i++;
        }

        return [$this->decodePdfStringBytes($buffer), $i];
    }

    /**
     * @return array{0: string, 1: int}
     */
    private function readHexString(string $block, int $start): array
    {
        $end = strpos($block, '>', $start + 1);
        if ($end === false) {
            return ['', strlen($block)];
        }

        $hex = (string) preg_replace('/\s+/', '', substr($block, $start + 1, $end - $start - 1));
        if (strlen($hex) % 2 === 1) {
            $hex .= '0';
        }

        if ($hex === '' || preg_match('/^[0-9A-Fa-f]+$/', $hex) !== 1) {
            return ['', $end + 1];
        }

        $binary = hex2bin($hex);

        return [is_string($binary) ? $this->decodePdfStringBytes($binary) : '', $end + 1];
    }

    /**
     * @return array{0: string, 1: int}
     */
    private function readTextArray(string $block, int $start): array
    {
        $length = strlen($block);
        $i = $start + 1;
        $text = '';

        while ($i < $length) {
            $ch = $block[$i];

            if (ctype_space($ch)) {
                $i++;

                continue;
            }

            if ($ch === ']') {
                $i++;
                break;
            }

            if ($ch === '(') {
                [$decoded, $i] = $this->readLiteralString($block, $i);
                $text .= $decoded;

                continue;
            }

            if ($ch === '<' && ($i + 1 >= $length || $block[$i + 1] !== '<')) {
                [$decoded, $i] = $this->readHexString($block, $i);
                $text .= $decoded;

                continue;
            }

            $numStart = $i;
            while ($i < $length && ! ctype_space($block[$i]) && ! str_contains('[]()<>', $block[$i])) {
                $i++;
            }
            $num = substr($block, $numStart, $i - $numStart);
            if ($num === '') {
                $i++;

                continue;
            }
            if (is_numeric($num) && (float) $num < -120.0 && $text !== '' && ! str_ends_with($text, ' ')) {
                $text .= ' ';
            }
        }

        return [$text, $i];
    }

    private function decodePdfStringBytes(string $bytes): string
    {
        if (str_starts_with($bytes, "\xFE\xFF")) {
            return @mb_convert_encoding(substr($bytes, 2), 'UTF-8', 'UTF-16BE');
        }

        if (mb_check_encoding($bytes, 'UTF-8')) {
            return $bytes;
        }

        return @mb_convert_encoding($bytes, 'UTF-8', 'Windows-1252');
    }

    /**
     * @param  list<array{type: string, value: string|float}>  $tokens
     */
    private function popLastStringToken(array $tokens): string
    {
        for ($i = count($tokens) - 1; $i >= 0; $i--) {
            if (($tokens[$i]['type'] === 'string' || $tokens[$i]['type'] === 'array_text') && is_string($tokens[$i]['value'])) {
                return $tokens[$i]['value'];
            }
        }

        return '';
    }

    /**
     * @param  list<array{type: string, value: string|float}>  $tokens
     */
    private function numberAtFromEnd(array $tokens, int $offsetFromEnd): ?float
    {
        $index = count($tokens) - $offsetFromEnd;
        if ($index < 0) {
            return null;
        }

        $value = $tokens[$index]['value'];

        return is_float($value) ? $value : null;
    }
}
