<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Storage;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Schema;
use Phoenixpev\Anagnosis\Data\DuplicateMatch;
use Phoenixpev\Anagnosis\Models\OcrDocument;
use Phoenixpev\Anagnosis\Support\OcrSchema;

/**
 * Detects exact binary duplicates (SHA-256 file_hash) and near-duplicate text documents
 * using 64-bit SHA-256-seeded shingle SimHash fingerprints.
 *
 * @api
 */
final class DuplicateDetector
{
    public function computeFileHash(string $path): string
    {
        if (! is_file($path)) {
            return '';
        }

        $hash = @hash_file('sha256', $path);

        return is_string($hash) ? strtolower($hash) : '';
    }

    /**
     * Compute a 16-hex-character (64-bit) SimHash fingerprint over normalized word k-shingles.
     */
    public function computeTextFingerprint(string $text, int $shingleSize = 3): string
    {
        $normalized = mb_strtolower(trim($text), 'UTF-8');
        $normalized = (string) preg_replace('/[^\p{L}\p{N}\s]+/u', ' ', $normalized);
        $normalized = trim((string) preg_replace('/\s+/u', ' ', $normalized));

        if ($normalized === '') {
            return '';
        }

        $tokens = preg_split('/\s+/u', $normalized) ?: [];
        $k = max(1, $shingleSize);
        $features = [];

        if (count($tokens) >= $k) {
            for ($i = 0, $max = count($tokens) - $k; $i <= $max; $i++) {
                $shingle = implode(' ', array_slice($tokens, $i, $k));
                $features[$shingle] = ($features[$shingle] ?? 0) + 1;
            }
        } else {
            $chars = mb_str_split($normalized, 1, 'UTF-8');
            $gramSize = min(4, count($chars));
            for ($i = 0, $max = count($chars) - $gramSize; $i <= $max; $i++) {
                $gram = implode('', array_slice($chars, $i, $gramSize));
                $features[$gram] = ($features[$gram] ?? 0) + 1;
            }
        }

        if ($features === []) {
            return '';
        }

        $weights = array_fill(0, 64, 0);

        foreach ($features as $feature => $count) {
            $digest = hash('sha256', $feature, true);
            for ($byteIdx = 0; $byteIdx < 8; $byteIdx++) {
                $byte = ord($digest[$byteIdx]);
                for ($bitIdx = 0; $bitIdx < 8; $bitIdx++) {
                    $globalBit = ($byteIdx * 8) + $bitIdx;
                    if (($byte & (1 << (7 - $bitIdx))) !== 0) {
                        $weights[$globalBit] += $count;
                    } else {
                        $weights[$globalBit] -= $count;
                    }
                }
            }
        }

        $bytes = array_fill(0, 8, 0);
        for ($globalBit = 0; $globalBit < 64; $globalBit++) {
            if ($weights[$globalBit] > 0) {
                $byteIdx = intdiv($globalBit, 8);
                $bitIdx = $globalBit % 8;
                $bytes[$byteIdx] |= (1 << (7 - $bitIdx));
            }
        }

        $hex = '';
        foreach ($bytes as $b) {
            $hex .= sprintf('%02x', $b);
        }

        return $hex;
    }

    public function hammingDistance(string $hexA, string $hexB): int
    {
        $a = strtolower(trim($hexA));
        $b = strtolower(trim($hexB));

        if (strlen($a) !== 16 || strlen($b) !== 16 || preg_match('/^[0-9a-f]{16}$/', $a) !== 1 || preg_match('/^[0-9a-f]{16}$/', $b) !== 1) {
            return 64;
        }

        $binA = hex2bin($a);
        $binB = hex2bin($b);
        if (! is_string($binA) || ! is_string($binB)) {
            return 64;
        }

        $distance = 0;
        for ($i = 0; $i < 8; $i++) {
            $diff = ord($binA[$i]) ^ ord($binB[$i]);
            while ($diff !== 0) {
                $diff &= ($diff - 1);
                $distance++;
            }
        }

        return $distance;
    }

    public function similarity(string $fingerprintA, string $fingerprintB): float
    {
        if ($fingerprintA === '' || $fingerprintB === '') {
            return 0.0;
        }

        $distance = $this->hammingDistance($fingerprintA, $fingerprintB);

        return round(max(0.0, min(1.0, 1.0 - ($distance / 64.0))), 4);
    }

    /**
     * Check an incoming document against an in-memory candidate list.
     *
     * @param  list<array{document_id?: ?string, scan_id?: ?string, file_hash: string, text_fingerprint?: ?string, text?: ?string}>  $candidates
     */
    public function findDuplicate(
        string $fileHash,
        ?string $text = null,
        array $candidates = [],
        float $similarityThreshold = 0.85,
    ): ?DuplicateMatch {
        $normalizedHash = strtolower(trim($fileHash));

        if ($normalizedHash !== '') {
            foreach ($candidates as $candidate) {
                $candHash = strtolower(trim($candidate['file_hash']));
                if ($candHash !== '' && hash_equals($normalizedHash, $candHash)) {
                    return new DuplicateMatch(
                        documentId: $candidate['document_id'] ?? null,
                        fileHash: $candHash,
                        scanId: $candidate['scan_id'] ?? null,
                        similarity: 1.0,
                        reason: 'file_hash',
                    );
                }
            }
        }

        if ($text === null || trim($text) === '') {
            return null;
        }

        $fingerprint = $this->computeTextFingerprint($text);
        if ($fingerprint === '') {
            return null;
        }

        $threshold = max(0.0, min(1.0, $similarityThreshold));
        $bestMatch = null;
        $bestSimilarity = $threshold;

        foreach ($candidates as $candidate) {
            $candFp = is_string($candidate['text_fingerprint'] ?? null) && $candidate['text_fingerprint'] !== ''
                ? $candidate['text_fingerprint']
                : (is_string($candidate['text'] ?? null) ? $this->computeTextFingerprint($candidate['text']) : '');

            if ($candFp === '') {
                continue;
            }

            $score = $this->similarity($fingerprint, $candFp);
            if ($score >= $bestSimilarity) {
                $bestSimilarity = $score;
                $bestMatch = new DuplicateMatch(
                    documentId: $candidate['document_id'] ?? null,
                    fileHash: $candidate['file_hash'],
                    scanId: $candidate['scan_id'] ?? null,
                    similarity: $score,
                    reason: 'text_similarity',
                );
            }
        }

        return $bestMatch;
    }

    /**
     * Check for exact SHA-256 hash or near-duplicate SimHash match inside ocr_documents (bounded scan).
     */
    public function findDuplicateModel(
        string $fileHash,
        ?string $text = null,
        float $similarityThreshold = 0.85,
        ?string $excludeDocumentId = null,
        int $maxCandidates = 1000,
        ?Model $owner = null,
    ): ?DuplicateMatch {
        if (! Schema::connection(OcrSchema::connection())->hasTable('ocr_documents')) {
            return null;
        }

        $normalizedHash = strtolower(trim($fileHash));
        if ($normalizedHash !== '') {
            $exactQuery = $this->scopeByOwner(
                OcrDocument::query()
                    ->select(['id', 'file_hash'])
                    ->where('file_hash', $normalizedHash),
                $owner,
            );

            if ($excludeDocumentId !== null && $excludeDocumentId !== '') {
                $exactQuery->where('id', '!=', $excludeDocumentId);
            }

            $exact = $exactQuery->first();
            if ($exact !== null) {
                return new DuplicateMatch(
                    documentId: $exact->id,
                    fileHash: $exact->file_hash,
                    scanId: null,
                    similarity: 1.0,
                    reason: 'file_hash',
                );
            }
        }

        if ($text === null || trim($text) === '') {
            return null;
        }

        $fingerprint = $this->computeTextFingerprint($text);
        if ($fingerprint === '') {
            return null;
        }

        $query = $this->scopeByOwner(
            OcrDocument::query()
                ->select(['id', 'file_hash', 'text_fingerprint'])
                ->whereNotNull('text_fingerprint')
                ->where('text_fingerprint', '!=', '')
                ->latest('created_at')
                ->limit(max(1, min(5000, $maxCandidates))),
            $owner,
        );

        if ($excludeDocumentId !== null && $excludeDocumentId !== '') {
            $query->where('id', '!=', $excludeDocumentId);
        }

        $bestMatch = null;
        $bestScore = max(0.0, min(1.0, $similarityThreshold));

        foreach ($query->get() as $doc) {
            if (! is_string($doc->text_fingerprint) || $doc->text_fingerprint === '') {
                continue;
            }

            $score = $this->similarity($fingerprint, $doc->text_fingerprint);
            if ($score >= $bestScore) {
                $bestScore = $score;
                $bestMatch = new DuplicateMatch(
                    documentId: $doc->id,
                    fileHash: $doc->file_hash,
                    scanId: null,
                    similarity: $score,
                    reason: 'text_similarity',
                );
            }
        }

        return $bestMatch;
    }

    /**
     * @param  Builder<OcrDocument>  $query
     * @return Builder<OcrDocument>
     */
    private function scopeByOwner(Builder $query, ?Model $owner): Builder
    {
        if ($owner !== null) {
            $ownerKey = $owner->getKey();
            if (! is_string($ownerKey) && ! is_int($ownerKey)) {
                return $query->whereRaw('1 = 0');
            }

            return $query
                ->where('owner_type', $owner->getMorphClass())
                ->where('owner_id', $ownerKey);
        }

        if ($this->isMultiTenantMode()) {
            return $query
                ->whereNull('owner_type')
                ->whereNull('owner_id');
        }

        return $query;
    }

    private function isMultiTenantMode(): bool
    {
        if (! function_exists('config')) {
            return false;
        }

        try {
            return (bool) config('ocr.templates.multi_tenant', false);
        } catch (\Throwable) {
            return false;
        }
    }
}
