<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\Invoice;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\URL;
use Inertia\Inertia;
use Inertia\Response;
use Phoenixpev\Anagnosis\Contracts\WorkspaceStore;

class DemoRecordsController extends Controller
{
    public function show(Request $request, Invoice $invoice): JsonResponse|Response
    {
        Gate::forUser($request->user())->authorize('view', $invoice);

        $invoice->load(['vendor', 'address', 'items', 'tags']);
        $serialized = self::serializeInvoice($invoice);

        if ($request->wantsJson() && ! $request->header('X-Inertia')) {
            return response()->json([
                'data' => $serialized,
            ]);
        }

        $records = [];
        if (Schema::hasTable('invoices')) {
            $records = Invoice::query()
                ->with(['vendor', 'address', 'items', 'tags'])
                ->latest('id')
                ->get()
                ->map(static fn (Invoice $row): array => self::serializeInvoice($row))
                ->values()
                ->all();
        }

        return Inertia::render('Records', [
            'records' => $records,
            'selectedRecord' => $serialized,
        ]);
    }

    public function destroy(Request $request, Invoice $invoice): JsonResponse|RedirectResponse
    {
        Gate::forUser($request->user())->authorize('delete', $invoice);

        $deletedId = (int) $invoice->getKey();
        $invoiceNumber = (string) $invoice->invoice_number;

        DB::transaction(static function () use ($invoice): void {
            $invoice->delete();
        });

        if ($request->wantsJson() && ! $request->header('X-Inertia')) {
            return response()->json([
                'deleted' => true,
                'id' => $deletedId,
            ]);
        }

        return redirect()
            ->route('demo.records')
            ->with('success', "Deleted invoice {$invoiceNumber}.");
    }

    /**
     * @return array<string, mixed>
     */
    public static function serializeInvoice(Invoice $invoice): array
    {
        $vendor = $invoice->relationLoaded('vendor') ? $invoice->vendor : null;
        $address = $invoice->relationLoaded('address') ? $invoice->address : null;
        $items = $invoice->relationLoaded('items') ? $invoice->items : null;
        $tags = $invoice->relationLoaded('tags') ? $invoice->tags : null;
        $sourceScanId = self::extractSourceScanId($invoice->ocr_provenance);
        $previewUrl = $sourceScanId !== null ? self::resolvePreviewUrl($sourceScanId, $invoice->ocr_provenance) : null;

        return [
            'id' => (int) $invoice->getKey(),
            'user_id' => $invoice->user_id !== null ? (int) $invoice->user_id : null,
            'vendor_id' => $invoice->vendor_id !== null ? (int) $invoice->vendor_id : null,
            'invoice_number' => (string) $invoice->invoice_number,
            'issued_at' => $invoice->issued_at?->format('Y-m-d'),
            'due_at' => $invoice->due_at?->format('Y-m-d'),
            'currency' => (string) $invoice->currency,
            'subtotal' => (string) $invoice->subtotal,
            'tax_amount' => (string) $invoice->tax_amount,
            'total_amount' => (string) $invoice->total_amount,
            'tax_ref' => $invoice->tax_ref,
            'status' => (string) $invoice->status,
            'notes' => $invoice->notes,
            'ocr_provenance' => $invoice->ocr_provenance,
            'source_scan_id' => $sourceScanId,
            'preview_url' => $previewUrl,
            'vendor' => $vendor !== null ? [
                'id' => (int) $vendor->getKey(),
                'name' => (string) $vendor->name,
                'slug' => (string) $vendor->slug,
                'email' => $vendor->email,
                'country_code' => $vendor->country_code,
            ] : null,
            'address' => $address !== null ? [
                'id' => (int) $address->getKey(),
                'line1' => (string) $address->line1,
                'line2' => $address->line2,
                'city' => $address->city,
                'postal_code' => $address->postal_code,
                'country_code' => $address->country_code,
            ] : null,
            'items' => $items !== null ? $items->map(static fn ($item): array => [
                'id' => (int) $item->getKey(),
                'description' => (string) $item->description,
                'quantity' => (string) $item->quantity,
                'unit_price' => (string) $item->unit_price,
                'line_total' => (string) $item->line_total,
                'sort_order' => (int) $item->sort_order,
            ])->values()->all() : [],
            'tags' => $tags !== null ? $tags->map(static fn ($tag): array => [
                'id' => (int) $tag->getKey(),
                'name' => (string) $tag->name,
                'slug' => (string) $tag->slug,
                'color' => $tag->color,
            ])->values()->all() : [],
            'created_at' => $invoice->created_at?->toIso8601String(),
            'updated_at' => $invoice->updated_at?->toIso8601String(),
        ];
    }

    /**
     * Convenience helper for verifying access in controllers without repeating policy lookups.
     */
    public static function userCanViewRecords(mixed $user): bool
    {
        return $user instanceof User && Gate::forUser($user)->allows('viewAny', Invoice::class);
    }

    private static function extractSourceScanId(mixed $provenance): ?string
    {
        if (! is_array($provenance)) {
            return null;
        }

        $sourceScanIds = $provenance['source_scan_ids'] ?? null;

        if (! is_array($sourceScanIds)) {
            return null;
        }

        foreach ($sourceScanIds as $candidate) {
            if (is_string($candidate) && trim($candidate) !== '') {
                return trim($candidate);
            }
        }

        return null;
    }

    private static function extractFirstProvenancePage(mixed $provenance): int
    {
        if (! is_array($provenance) || ! is_array($provenance['fields'] ?? null)) {
            return 1;
        }

        $minPage = null;

        foreach ($provenance['fields'] as $entry) {
            if (! is_array($entry)) {
                continue;
            }

            $page = $entry['page'] ?? null;

            if (is_int($page) && $page >= 1 && ($minPage === null || $page < $minPage)) {
                $minPage = $page;
            }
        }

        return $minPage ?? 1;
    }

    private static function resolvePreviewUrl(string $scanId, mixed $provenance): ?string
    {
        $pageRouteName = Route::has('ocr.scans.page.preview')
            ? 'ocr.scans.page.preview'
            : (Route::has('api.ocr.scans.page.preview') ? 'api.ocr.scans.page.preview' : null);

        if ($pageRouteName === null) {
            return null;
        }

        $page = self::extractFirstProvenancePage($provenance);

        if (app()->bound(WorkspaceStore::class)) {
            $workspaceStore = app(WorkspaceStore::class);

            if ($workspaceStore instanceof WorkspaceStore && $workspaceStore->getPagePreview($scanId, $page) === null) {
                return null;
            }
        }

        $rawTtl = config('ocr.routes.signed_preview_ttl_minutes', 15);
        $ttlMinutes = is_int($rawTtl) || is_numeric($rawTtl) ? max(1, (int) $rawTtl) : 15;

        return URL::temporarySignedRoute(
            $pageRouteName,
            now()->addMinutes($ttlMinutes),
            ['scan' => $scanId, 'page' => $page],
        );
    }
}
