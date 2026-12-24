<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\Invoice;
use App\Models\User;
use App\Models\Vendor;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Invoice>
 */
class InvoiceFactory extends Factory
{
    protected $model = Invoice::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $issuedAt = fake()->dateTimeBetween('-90 days', 'now');
        $dueAt = (clone $issuedAt)->modify('+30 days');
        $subtotal = fake()->randomFloat(2, 50, 2500);
        $taxAmount = round($subtotal * 0.20, 2);
        $totalAmount = round($subtotal + $taxAmount, 2);

        return [
            'user_id' => User::factory(),
            'vendor_id' => Vendor::factory(),
            'invoice_number' => 'INV-'.now()->format('Y').'-'.fake()->unique()->numerify('####'),
            'issued_at' => $issuedAt->format('Y-m-d'),
            'due_at' => $dueAt->format('Y-m-d'),
            'currency' => 'GBP',
            'subtotal' => $subtotal,
            'tax_amount' => $taxAmount,
            'total_amount' => $totalAmount,
            'tax_ref' => 'VAT-DEMO-'.fake()->numerify('######'),
            'status' => 'draft',
            'ocr_provenance' => null,
            'notes' => null,
        ];
    }

    public function committed(): static
    {
        return $this->state(fn (array $attributes): array => [
            'status' => 'committed',
        ]);
    }

    public function pendingApproval(): static
    {
        return $this->state(fn (array $attributes): array => [
            'status' => 'pending_approval',
        ]);
    }
}
