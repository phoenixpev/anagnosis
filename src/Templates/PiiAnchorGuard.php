<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Templates;

use Phoenixpev\Anagnosis\Data\BoundingBox;
use Phoenixpev\Anagnosis\Data\OcrTemplateData;
use Phoenixpev\Anagnosis\Data\OcrWarning;
use Phoenixpev\Anagnosis\Data\PiiFinding;
use Phoenixpev\Anagnosis\Support\PiiDetector;

/**
 * Scans template anchor text and anchor sample strings for PII using `PiiDetector`.
 *
 * All returned findings and warnings contain masked previews only so raw PII is never echoed.
 *
 * @api
 */
final class PiiAnchorGuard
{
    public function __construct(
        private readonly PiiDetector $detector = new PiiDetector,
    ) {}

    /**
     * Inspect all anchor zones (and `anchor_relative` anchor phrases) inside a template.
     *
     * @param  array<string, string>  $sampleTextsByZoneId
     * @return list<PiiFinding>
     */
    public function inspectTemplate(OcrTemplateData $template, array $sampleTextsByZoneId = []): array
    {
        $rawZones = $template->definition['zones'] ?? [];
        if (! is_array($rawZones)) {
            return [];
        }

        $zones = [];
        foreach ($rawZones as $rawZone) {
            if (is_array($rawZone)) {
                $zones[] = self::stringKeyedArray($rawZone);
            }
        }

        return $this->inspectZones($zones, $sampleTextsByZoneId);
    }

    /**
     * Inspect raw zone definitions for PII inside anchor text or supplied samples.
     *
     * @param  list<array<string, mixed>>  $zones
     * @param  array<string, string>  $sampleTextsByZoneId
     * @return list<PiiFinding>
     */
    public function inspectZones(array $zones, array $sampleTextsByZoneId = []): array
    {
        /** @var list<PiiFinding> $findings */
        $findings = [];
        $seen = [];

        foreach ($zones as $zone) {
            $type = is_string($zone['type'] ?? null) ? $zone['type'] : '';
            $zoneId = is_string($zone['id'] ?? null) ? $zone['id'] : '';
            $page = is_int($zone['page_target'] ?? null) && $zone['page_target'] > 0
                ? $zone['page_target']
                : 1;
            $bbox = is_array($zone['bbox'] ?? null)
                ? BoundingBox::fromArray(self::stringKeyedArray($zone['bbox']))
                : null;

            $candidates = [];
            if ($type === 'anchor' || $type === 'negative_anchor') {
                if (is_string($zone['text'] ?? null) && trim($zone['text']) !== '') {
                    $candidates[] = $zone['text'];
                }
            }

            if (is_string($zone['anchor_text'] ?? null) && trim($zone['anchor_text']) !== '') {
                $candidates[] = $zone['anchor_text'];
            }

            if ($zoneId !== '' && isset($sampleTextsByZoneId[$zoneId]) && trim($sampleTextsByZoneId[$zoneId]) !== '') {
                if ($type === 'anchor' || $type === 'negative_anchor' || is_string($zone['anchor_text'] ?? null)) {
                    $candidates[] = $sampleTextsByZoneId[$zoneId];
                }
            }

            foreach ($candidates as $text) {
                foreach ($this->inspectText($text, $page, $bbox) as $finding) {
                    $fingerprint = implode('|', [
                        $zoneId,
                        $finding->type,
                        $finding->matchPreview,
                        (string) $finding->page,
                        (string) $finding->startOffset,
                        (string) $finding->endOffset,
                    ]);

                    if (isset($seen[$fingerprint])) {
                        continue;
                    }

                    $seen[$fingerprint] = true;
                    $findings[] = $finding;
                }
            }
        }

        return $findings;
    }

    /**
     * @return list<PiiFinding>
     */
    public function inspectText(string $text, int $page = 1, ?BoundingBox $bbox = null): array
    {
        if (trim($text) === '') {
            return [];
        }

        $detected = $this->detector->detect($text, $page);
        if ($bbox === null) {
            return $detected;
        }

        return array_map(
            static fn (PiiFinding $finding): PiiFinding => new PiiFinding(
                type: $finding->type,
                matchPreview: $finding->matchPreview,
                startOffset: $finding->startOffset,
                endOffset: $finding->endOffset,
                page: $finding->page,
                bbox: $bbox,
                confidence: $finding->confidence,
            ),
            $detected,
        );
    }

    /**
     * Convert detected anchor PII findings into masked `OcrWarning` entries.
     *
     * @param  array<string, string>  $sampleTextsByZoneId
     * @return list<OcrWarning>
     */
    public function warnings(OcrTemplateData $template, array $sampleTextsByZoneId = []): array
    {
        $findings = $this->inspectTemplate($template, $sampleTextsByZoneId);

        return array_map(
            static fn (PiiFinding $finding): OcrWarning => new OcrWarning(
                code: 'pii_detected_in_anchor',
                message: "Potential {$finding->type} detected in template anchor ({$finding->matchPreview}). Avoid saving personal data as a reusable anchor.",
                severity: 'warning',
                page: $finding->page,
                context: [
                    'pii_type' => $finding->type,
                    'match_preview' => $finding->matchPreview,
                ],
            ),
            $findings,
        );
    }

    /**
     * @param  array<array-key, mixed>  $input
     * @return array<string, mixed>
     */
    private static function stringKeyedArray(array $input): array
    {
        $result = [];
        foreach ($input as $k => $v) {
            if (is_string($k)) {
                $result[$k] = $v;
            }
        }

        return $result;
    }
}
