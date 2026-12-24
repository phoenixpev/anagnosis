<?php

declare(strict_types=1);

return [
    'sandbox_mode' => (bool) env('DEMO_SANDBOX_MODE', true),

    'auto_auth_enabled' => (bool) env('DEMO_AUTO_AUTH_ENABLED', false),

    'auto_auth_email' => env('DEMO_AUTO_AUTH_EMAIL', 'demo@anagnosis.test'),

    'debug_inspector' => env('DEMO_DEBUG_INSPECTOR') !== null ? (bool) env('DEMO_DEBUG_INSPECTOR') : null,

    'samples' => [
        [
            'id' => '01-clean-receipt',
            'filename' => '01-clean-receipt.png',
            'title' => 'Clean Retail Receipt',
            'category' => 'receipt',
            'mimeType' => 'image/png',
            'description' => 'High-contrast retail receipt with itemized lines, subtotal, tax, and total.',
        ],
        [
            'id' => '02-crumpled-receipt',
            'filename' => '02-crumpled-receipt.png',
            'title' => 'Crumpled Thermal Receipt',
            'category' => 'receipt',
            'mimeType' => 'image/png',
            'description' => 'Thermal receipt with simulated shadow gradient, skew, crease lines, and sensor noise.',
        ],
        [
            'id' => '03-acme-invoice-1',
            'filename' => '03-acme-invoice-1.pdf',
            'title' => 'Acme Supplies Invoice #INV-2026-001',
            'category' => 'invoice',
            'mimeType' => 'application/pdf',
            'description' => 'Structured single-page invoice PDF with vendor header, line-items table, and totals.',
        ],
        [
            'id' => '04-multipage-contract',
            'filename' => '04-multipage-contract.pdf',
            'title' => 'Two-Page Service Agreement',
            'category' => 'contract',
            'mimeType' => 'application/pdf',
            'description' => 'Two-page text document with section headings and a sparse blank-page-candidate second page.',
        ],
        [
            'id' => '05-utility-bill-pii',
            'filename' => '05-utility-bill-pii.png',
            'title' => 'Utility Bill (Synthetic PII)',
            'category' => 'pii',
            'mimeType' => 'image/png',
            'description' => 'Synthetic utility statement containing fictional email, phone, account reference, and IBAN.',
        ],
        [
            'id' => '06-two-column-article',
            'filename' => '06-two-column-article.png',
            'title' => 'Two-Column Article Layout',
            'category' => 'layout',
            'mimeType' => 'image/png',
            'description' => 'Crisp multi-column newsletter sample for reading-order and column layout testing.',
        ],
        [
            'id' => '07-medical-form-checkboxes',
            'filename' => '07-medical-form-checkboxes.png',
            'title' => 'Intake Form With Checkboxes',
            'category' => 'form',
            'mimeType' => 'image/png',
            'description' => 'Synthetic clinic intake form with checked/unchecked checkboxes and a signature box.',
        ],
        [
            'id' => '08-handwritten-note-stub',
            'filename' => '08-handwritten-note-stub.png',
            'title' => 'Handwritten Note Stub',
            'category' => 'handwriting',
            'mimeType' => 'image/png',
            'description' => 'Ruled note card simulating low-confidence handwritten strokes for proofreading flows.',
        ],
        [
            'id' => '09-rotated-shipping-label',
            'filename' => '09-rotated-shipping-label.png',
            'title' => 'Rotated Shipping Label (90°)',
            'category' => 'logistics',
            'mimeType' => 'image/png',
            'description' => 'Parcel label rotated 90 degrees with synthetic barcode bars and tracking code.',
        ],
        [
            'id' => '10-acme-invoice-2-tilted',
            'filename' => '10-acme-invoice-2-tilted.pdf',
            'title' => 'Acme Supplies Invoice #INV-2026-002 (Tilted)',
            'category' => 'invoice',
            'mimeType' => 'application/pdf',
            'description' => 'Second Acme Supplies Ltd invoice slightly shifted and tilted for template auto-match testing.',
        ],
        [
            'id' => '11-warped-book-page',
            'filename' => '11-warped-book-page.jpg',
            'title' => 'Warped Book Page (Curved)',
            'category' => 'book',
            'mimeType' => 'image/jpeg',
            'description' => 'Real-world severely curved book page photo (MIT sample from mzucker/page_dewarp) for testing perspective and book-curve dewarping.',
        ],
        [
            'id' => '12-severely-warped-book',
            'filename' => '12-severely-warped-book.jpg',
            'title' => 'Severely Warped Book Page',
            'category' => 'book',
            'mimeType' => 'image/jpeg',
            'description' => 'Real-world severely curved book page photo (MIT sample from mzucker/page_dewarp, p. 249) with pronounced spine curvature and shadow.',
        ],
        [
            'id' => '13-extreme-warped-receipt',
            'filename' => '13-extreme-warped-receipt.jpg',
            'title' => 'Extremely Warped Receipt (Perspective + Curve)',
            'category' => 'receipt',
            'mimeType' => 'image/jpeg',
            'description' => 'Synthetic receipt photographed at a steep perspective angle with deep cylindrical/S-curve ripple and uneven shadow lighting.',
        ],
    ],
];
