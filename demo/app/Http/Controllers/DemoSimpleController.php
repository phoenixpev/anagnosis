<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;
use Phoenixpev\Anagnosis\Contracts\TemplateStore;
use Phoenixpev\Anagnosis\Data\OcrTemplateData;
use Phoenixpev\Anagnosis\Models\OcrTemplateVariant;
use Phoenixpev\Anagnosis\Support\OcrSchema;

class DemoSimpleController extends Controller
{
    /** @var list<string> */
    private const ALLOWED_SAMPLE_IDS = [
        '03-acme-invoice-1',
        '01-clean-receipt',
        '10-acme-invoice-2-tilted',
        '11-warped-book-page',
        '12-severely-warped-book',
        '13-extreme-warped-receipt',
    ];

    public function index(Request $request, TemplateStore $templateStore): Response
    {
        return Inertia::render('SimpleDemo', [
            'targetKey' => 'invoice',
            'samples' => $this->loadSamples(),
            'templates' => $this->loadActiveTemplates($request, $templateStore),
        ]);
    }

    /**
     * @return list<array{id: string, filename: string, title: string, category: string, mimeType: string, description: string}>
     */
    private function loadSamples(): array
    {
        $configured = config('demo.samples', []);

        if (! is_array($configured)) {
            return [];
        }

        $byId = [];

        foreach ($configured as $entry) {
            if (! is_array($entry)) {
                continue;
            }

            $id = is_string($entry['id'] ?? null) ? $entry['id'] : '';
            $filename = is_string($entry['filename'] ?? null) ? $entry['filename'] : '';

            if ($id === '' || $filename === '' || isset($byId[$id]) || ! in_array($id, self::ALLOWED_SAMPLE_IDS, true)) {
                continue;
            }

            $mimeType = is_string($entry['mimeType'] ?? null) && $entry['mimeType'] !== ''
                ? $entry['mimeType']
                : 'application/octet-stream';

            $byId[$id] = [
                'id' => $id,
                'filename' => $filename,
                'title' => is_string($entry['title'] ?? null) ? $entry['title'] : '',
                'category' => is_string($entry['category'] ?? null) ? $entry['category'] : '',
                'mimeType' => $mimeType,
                'description' => is_string($entry['description'] ?? null) ? $entry['description'] : '',
            ];
        }

        $samples = [];

        foreach (self::ALLOWED_SAMPLE_IDS as $allowedId) {
            if (isset($byId[$allowedId])) {
                $samples[] = $byId[$allowedId];
            }
        }

        return $samples;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function loadActiveTemplates(Request $request, TemplateStore $templateStore): array
    {
        $owner = $this->resolveOwner($request);

        try {
            $templates = $templateStore->activeFor($owner)
                ->map(static fn (OcrTemplateData $template): array => $template->toArray())
                ->values()
                ->all();
        } catch (\Throwable) {
            return [];
        }

        $variantsByTemplateId = $this->loadVariantsByTemplateId($templates);

        return array_map(
            static function (array $template) use ($variantsByTemplateId): array {
                $id = is_string($template['id'] ?? null) ? $template['id'] : null;
                $template['variants'] = $id !== null ? ($variantsByTemplateId[$id] ?? []) : [];

                return $template;
            },
            $templates,
        );
    }

    /**
     * @param  list<array<string, mixed>>  $templates
     * @return array<string, list<array<string, mixed>>>
     */
    private function loadVariantsByTemplateId(array $templates): array
    {
        $templateIds = [];
        foreach ($templates as $template) {
            $id = $template['id'] ?? null;
            if (is_string($id) && Str::isUuid($id)) {
                $templateIds[] = $id;
            }
        }

        if ($templateIds === []) {
            return [];
        }

        try {
            if (! Schema::connection(OcrSchema::connection())->hasTable('ocr_template_variants')) {
                return [];
            }

            $variants = OcrTemplateVariant::query()
                ->whereIn('template_id', array_values(array_unique($templateIds)))
                ->orderBy('label')
                ->get();
        } catch (\Throwable) {
            return [];
        }

        $grouped = [];
        foreach ($variants as $variant) {
            $grouped[$variant->template_id][] = [
                'id' => $variant->id,
                'template_id' => $variant->template_id,
                'label' => $variant->label,
                'definition' => $variant->definition,
                'visual_hashes' => $variant->visual_hashes,
                'regression_snapshots' => $variant->regression_snapshots,
                'is_active' => $variant->is_active,
                'created_at' => $variant->created_at?->toIso8601String(),
                'updated_at' => $variant->updated_at?->toIso8601String(),
            ];
        }

        return $grouped;
    }

    private function resolveOwner(Request $request): ?Model
    {
        $user = $request->user();
        if ($user === null) {
            return null;
        }

        $resolver = config('ocr.templates.owner_resolver');
        if ((bool) config('ocr.templates.multi_tenant', false) && is_callable($resolver)) {
            $resolved = $resolver($user);

            return $resolved instanceof Model ? $resolved : null;
        }

        return $user instanceof Model ? $user : null;
    }
}
