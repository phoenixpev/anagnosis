<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\Address;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Tag;
use App\Models\User;
use App\Models\Vendor;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

class DemoSeeder extends Seeder
{
    public function run(): void
    {
        DB::transaction(function (): void {
            $demoUser = $this->seedUser('demo@anagnosis.test', 'Demo Evaluator');
            $this->seedUser('reviewer@anagnosis.test', 'Second Reviewer');

            $vendors = $this->seedVendors();
            $tags = $this->seedTags();

            $this->seedInvoices($demoUser, $vendors, $tags);
        });
    }

    private function seedUser(string $email, string $name): User
    {
        $user = User::query()->firstOrCreate(
            ['email' => $email],
            [
                'name' => $name,
                'password' => Hash::make('password'),
            ],
        );

        if ($user->email_verified_at === null) {
            $user->forceFill(['email_verified_at' => now()])->save();
        }

        return $user;
    }

    /**
     * @return array<string, Vendor>
     */
    private function seedVendors(): array
    {
        $definitions = [
            [
                'slug' => 'acme-supplies-ltd',
                'name' => 'Acme Supplies Ltd',
                'email' => 'billing@acme-supplies.example',
                'tax_ref' => 'GB100200300',
                'country_code' => 'GB',
            ],
            [
                'slug' => 'northwind-utilities',
                'name' => 'Northwind Utilities',
                'email' => 'accounts@northwind-utilities.example',
                'tax_ref' => 'GB400500600',
                'country_code' => 'GB',
            ],
            [
                'slug' => 'globex-stationery',
                'name' => 'Globex Stationery',
                'email' => 'orders@globex-stationery.example',
                'tax_ref' => 'GB700800900',
                'country_code' => 'GB',
            ],
        ];

        $vendors = [];

        foreach ($definitions as $definition) {
            $slug = $definition['slug'];
            $vendors[$slug] = Vendor::query()->updateOrCreate(
                ['slug' => $slug],
                [
                    'name' => $definition['name'],
                    'email' => $definition['email'],
                    'tax_ref' => $definition['tax_ref'],
                    'country_code' => $definition['country_code'],
                ],
            );
        }

        return $vendors;
    }

    /**
     * @return array<string, Tag>
     */
    private function seedTags(): array
    {
        $definitions = [
            ['slug' => 'utility', 'name' => 'Utility', 'color' => '#0284c7'],
            ['slug' => 'office', 'name' => 'Office', 'color' => '#0f766e'],
            ['slug' => 'tax-deductible', 'name' => 'Tax Deductible', 'color' => '#16a34a'],
            ['slug' => 'recurring', 'name' => 'Recurring', 'color' => '#7c3aed'],
            ['slug' => 'archived', 'name' => 'Archived', 'color' => '#64748b'],
        ];

        $tags = [];

        foreach ($definitions as $definition) {
            $slug = $definition['slug'];
            $tags[$slug] = Tag::query()->updateOrCreate(
                ['slug' => $slug],
                [
                    'name' => $definition['name'],
                    'color' => $definition['color'],
                ],
            );
        }

        return $tags;
    }

    /**
     * @param  array<string, Vendor>  $vendors
     * @param  array<string, Tag>  $tags
     */
    private function seedInvoices(User $demoUser, array $vendors, array $tags): void
    {
        $definitions = [
            [
                'vendor_slug' => 'acme-supplies-ltd',
                'invoice_number' => 'INV-2026-0001',
                'issued_at' => '2026-11-15',
                'due_at' => '2026-12-15',
                'currency' => 'GBP',
                'subtotal' => 420.00,
                'tax_amount' => 84.00,
                'total_amount' => 504.00,
                'tax_ref' => 'VAT-DEMO-482910',
                'status' => 'committed',
                'notes' => 'Seeded sample office supplies invoice with provenance metadata.',
                'ocr_provenance' => [
                    'invoice_number' => [
                        'page' => 1,
                        'bbox' => ['x' => 0.25, 'y' => 0.14, 'w' => 0.22, 'h' => 0.03],
                        'raw_text' => 'INV-2026-0001',
                        'confidence' => 0.99,
                        'source' => 'template',
                        'template_version' => 1,
                    ],
                    'issued_at' => [
                        'page' => 1,
                        'bbox' => ['x' => 0.25, 'y' => 0.18, 'w' => 0.18, 'h' => 0.03],
                        'raw_text' => '2026-11-15',
                        'confidence' => 0.97,
                        'source' => 'template',
                        'template_version' => 1,
                    ],
                    'due_at' => [
                        'page' => 1,
                        'bbox' => ['x' => 0.25, 'y' => 0.22, 'w' => 0.18, 'h' => 0.03],
                        'raw_text' => '2026-12-15',
                        'confidence' => 0.96,
                        'source' => 'template',
                        'template_version' => 1,
                    ],
                    'subtotal' => [
                        'page' => 1,
                        'bbox' => ['x' => 0.72, 'y' => 0.62, 'w' => 0.16, 'h' => 0.03],
                        'raw_text' => '420.00',
                        'confidence' => 0.98,
                        'source' => 'template',
                        'template_version' => 1,
                    ],
                    'tax_amount' => [
                        'page' => 1,
                        'bbox' => ['x' => 0.72, 'y' => 0.66, 'w' => 0.16, 'h' => 0.03],
                        'raw_text' => '84.00',
                        'confidence' => 0.98,
                        'source' => 'template',
                        'template_version' => 1,
                    ],
                    'total_amount' => [
                        'page' => 1,
                        'bbox' => ['x' => 0.72, 'y' => 0.71, 'w' => 0.16, 'h' => 0.04],
                        'raw_text' => '504.00',
                        'confidence' => 0.99,
                        'source' => 'template',
                        'template_version' => 1,
                    ],
                ],
                'address' => [
                    'line1' => '42 Foundry Lane',
                    'line2' => 'Suite 3B',
                    'city' => 'Manchester',
                    'postal_code' => 'M1 4BT',
                    'country_code' => 'GB',
                ],
                'items' => [
                    [
                        'description' => 'A4 Recycled Copy Paper (Box of 5 Reams)',
                        'quantity' => 10.000,
                        'unit_price' => 24.50,
                        'line_total' => 245.00,
                        'sort_order' => 1,
                    ],
                    [
                        'description' => 'Laser Printer Toner Cartridge (Black)',
                        'quantity' => 2.000,
                        'unit_price' => 67.50,
                        'line_total' => 135.00,
                        'sort_order' => 2,
                    ],
                    [
                        'description' => 'Ergonomic Desk Footrest',
                        'quantity' => 1.000,
                        'unit_price' => 40.00,
                        'line_total' => 40.00,
                        'sort_order' => 3,
                    ],
                ],
                'tags' => ['office', 'tax-deductible'],
            ],
            [
                'vendor_slug' => 'northwind-utilities',
                'invoice_number' => 'UTIL-2026-0118',
                'issued_at' => '2026-12-01',
                'due_at' => '2026-12-29',
                'currency' => 'GBP',
                'subtotal' => 220.00,
                'tax_amount' => 44.00,
                'total_amount' => 264.00,
                'tax_ref' => 'VAT-DEMO-739204',
                'status' => 'committed',
                'notes' => 'Seeded sample monthly utility bill with recurring tags.',
                'ocr_provenance' => [
                    'invoice_number' => [
                        'page' => 1,
                        'bbox' => ['x' => 0.24, 'y' => 0.13, 'w' => 0.24, 'h' => 0.03],
                        'raw_text' => 'UTIL-2026-0118',
                        'confidence' => 0.98,
                        'source' => 'template',
                        'template_version' => 1,
                    ],
                    'issued_at' => [
                        'page' => 1,
                        'bbox' => ['x' => 0.24, 'y' => 0.17, 'w' => 0.18, 'h' => 0.03],
                        'raw_text' => '2026-12-01',
                        'confidence' => 0.97,
                        'source' => 'template',
                        'template_version' => 1,
                    ],
                    'due_at' => [
                        'page' => 1,
                        'bbox' => ['x' => 0.24, 'y' => 0.21, 'w' => 0.18, 'h' => 0.03],
                        'raw_text' => '2026-12-29',
                        'confidence' => 0.96,
                        'source' => 'template',
                        'template_version' => 1,
                    ],
                    'subtotal' => [
                        'page' => 1,
                        'bbox' => ['x' => 0.70, 'y' => 0.60, 'w' => 0.17, 'h' => 0.03],
                        'raw_text' => '220.00',
                        'confidence' => 0.98,
                        'source' => 'template',
                        'template_version' => 1,
                    ],
                    'tax_amount' => [
                        'page' => 1,
                        'bbox' => ['x' => 0.70, 'y' => 0.64, 'w' => 0.17, 'h' => 0.03],
                        'raw_text' => '44.00',
                        'confidence' => 0.97,
                        'source' => 'template',
                        'template_version' => 1,
                    ],
                    'total_amount' => [
                        'page' => 1,
                        'bbox' => ['x' => 0.70, 'y' => 0.69, 'w' => 0.17, 'h' => 0.04],
                        'raw_text' => '264.00',
                        'confidence' => 0.99,
                        'source' => 'template',
                        'template_version' => 1,
                    ],
                ],
                'address' => [
                    'line1' => '18 Quay Street',
                    'line2' => null,
                    'city' => 'Leeds',
                    'postal_code' => 'LS1 2AB',
                    'country_code' => 'GB',
                ],
                'items' => [
                    [
                        'description' => 'Commercial Electricity Standing Charge (30 days)',
                        'quantity' => 30.000,
                        'unit_price' => 0.65,
                        'line_total' => 19.50,
                        'sort_order' => 1,
                    ],
                    [
                        'description' => 'Electricity Usage (kWh)',
                        'quantity' => 450.000,
                        'unit_price' => 0.28,
                        'line_total' => 126.00,
                        'sort_order' => 2,
                    ],
                    [
                        'description' => 'Gas Usage (100 kWh Units)',
                        'quantity' => 10.000,
                        'unit_price' => 7.45,
                        'line_total' => 74.50,
                        'sort_order' => 3,
                    ],
                ],
                'tags' => ['utility', 'recurring', 'tax-deductible'],
            ],
        ];

        foreach ($definitions as $definition) {
            $vendor = $vendors[$definition['vendor_slug']];

            $invoice = Invoice::query()->updateOrCreate(
                [
                    'vendor_id' => $vendor->id,
                    'invoice_number' => $definition['invoice_number'],
                ],
                [
                    'user_id' => $demoUser->id,
                    'issued_at' => $definition['issued_at'],
                    'due_at' => $definition['due_at'],
                    'currency' => $definition['currency'],
                    'subtotal' => $definition['subtotal'],
                    'tax_amount' => $definition['tax_amount'],
                    'total_amount' => $definition['total_amount'],
                    'tax_ref' => $definition['tax_ref'],
                    'status' => $definition['status'],
                    'ocr_provenance' => $definition['ocr_provenance'],
                    'notes' => $definition['notes'],
                ],
            );

            Address::query()->updateOrCreate(
                [
                    'vendor_id' => $vendor->id,
                    'invoice_id' => $invoice->id,
                ],
                [
                    'line1' => $definition['address']['line1'],
                    'line2' => $definition['address']['line2'],
                    'city' => $definition['address']['city'],
                    'postal_code' => $definition['address']['postal_code'],
                    'country_code' => $definition['address']['country_code'],
                ],
            );

            foreach ($definition['items'] as $item) {
                InvoiceItem::query()->updateOrCreate(
                    [
                        'invoice_id' => $invoice->id,
                        'sort_order' => $item['sort_order'],
                    ],
                    [
                        'description' => $item['description'],
                        'quantity' => $item['quantity'],
                        'unit_price' => $item['unit_price'],
                        'line_total' => $item['line_total'],
                    ],
                );
            }

            // Use pivot inserts directly to stay idempotent and decoupled from relationship method naming.
            foreach ($definition['tags'] as $tagSlug) {
                $tag = $tags[$tagSlug];
                DB::table('invoice_tag')->insertOrIgnore([
                    'invoice_id' => $invoice->id,
                    'tag_id' => $tag->id,
                ]);
            }
        }
    }
}
