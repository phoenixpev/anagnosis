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
use Illuminate\Support\Facades\Schema;
use Inertia\Inertia;
use Inertia\Response;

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
}
