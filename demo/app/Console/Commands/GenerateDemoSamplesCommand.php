<?php

declare(strict_types=1);

namespace App\Console\Commands;

use GdImage;
use Illuminate\Console\Command;
use RuntimeException;

final class GenerateDemoSamplesCommand extends Command
{
    protected $signature = 'demo:generate-samples {--force : Overwrite existing generated sample files}';

    protected $description = 'Generate the 13 deterministic OCR sample documents under storage/samples/.';

    private int $rngState = 20261224;

    public function handle(): int
    {
        if (! extension_loaded('gd')) {
            $this->error('The PHP gd extension is required to generate synthetic PNG sample images.');

            return self::FAILURE;
        }

        $outputDir = storage_path('samples');

        if (! is_dir($outputDir) && ! mkdir($outputDir, 0755, true) && ! is_dir($outputDir)) {
            $this->error("Unable to create samples directory: {$outputDir}");

            return self::FAILURE;
        }

        $force = (bool) $this->option('force');
        $generated = 0;
        $skipped = 0;

        /** @var array<string, callable(string): void> $generators */
        $generators = [
            '01-clean-receipt.png' => fn (string $path) => $this->generateCleanReceipt($path),
            '02-crumpled-receipt.png' => fn (string $path) => $this->generateCrumpledReceipt($path),
            '03-acme-invoice-1.pdf' => fn (string $path) => $this->generateAcmeInvoice1($path),
            '04-multipage-contract.pdf' => fn (string $path) => $this->generateMultipageContract($path),
            '05-utility-bill-pii.png' => fn (string $path) => $this->generateUtilityBillPii($path),
            '06-two-column-article.png' => fn (string $path) => $this->generateTwoColumnArticle($path),
            '07-medical-form-checkboxes.png' => fn (string $path) => $this->generateMedicalFormCheckboxes($path),
            '08-handwritten-note-stub.png' => fn (string $path) => $this->generateHandwrittenNoteStub($path),
            '09-rotated-shipping-label.png' => fn (string $path) => $this->generateRotatedShippingLabel($path),
            '10-acme-invoice-2-tilted.pdf' => fn (string $path) => $this->generateAcmeInvoice2Tilted($path),
            '11-warped-book-page.jpg' => fn (string $path) => $this->copyBundledSample('11-warped-book-page.jpg', $path),
            '12-severely-warped-book.jpg' => fn (string $path) => $this->copyBundledSample('12-severely-warped-book.jpg', $path),
            '13-extreme-warped-receipt.jpg' => fn (string $path) => $this->generateExtremeWarpedReceipt($path),
        ];

        $this->rngState = 20261224;

        foreach ($generators as $filename => $generator) {
            $targetPath = $outputDir.DIRECTORY_SEPARATOR.$filename;

            if (! $force && is_file($targetPath)) {
                $skipped++;

                continue;
            }

            $generator($targetPath);
            $generated++;
            $this->line("Generated {$filename}");
        }

        $this->info("Demo samples ready in {$outputDir} (generated: {$generated}, skipped: {$skipped}).");

        return self::SUCCESS;
    }

    private function generateCleanReceipt(string $path): void
    {
        $image = $this->createCanvas(800, 1200, 255, 255, 255);
        $ink = $this->color($image, 24, 28, 36);
        $muted = $this->color($image, 90, 98, 112);
        $rule = $this->color($image, 190, 198, 210);

        $this->drawText($image, 5, 235, 65, 'HARBOR MARKET', $ink);
        $this->drawText($image, 4, 225, 102, '42 Example Street, Demo City', $muted);
        $this->drawText($image, 3, 258, 130, 'Tel: +1-555-0148', $muted);
        $this->drawDashedLine($image, 90, 710, 165, $rule);

        $this->drawText($image, 4, 95, 195, 'Date: 2026-12-10  14:22', $ink);
        $this->drawText($image, 4, 95, 222, 'Receipt #: RCP-2026-1042', $ink);
        $this->drawDashedLine($image, 90, 710, 258, $rule);

        $rows = [
            ['Sourdough Loaf', '$5.50'],
            ['Organic Whole Milk 1L', '$4.20'],
            ['Arabica Coffee Beans 250g', '$12.80'],
            ['Sparkling Water 6-Pack', '$6.40'],
            ['Olive Oil Extra Virgin', '$11.10'],
        ];

        $y = 300;
        foreach ($rows as [$label, $price]) {
            $this->drawText($image, 5, 95, $y, $label, $ink);
            $this->drawText($image, 5, 610, $y, $price, $ink);
            $y += 58;
        }

        $this->drawDashedLine($image, 90, 710, $y + 18, $rule);
        $y += 58;
        $this->drawText($image, 5, 95, $y, 'SUBTOTAL', $ink);
        $this->drawText($image, 5, 610, $y, '$40.00', $ink);
        $y += 46;
        $this->drawText($image, 5, 95, $y, 'TAX (8.0%)', $ink);
        $this->drawText($image, 5, 620, $y, '$3.20', $ink);
        $y += 54;
        $this->drawLine($image, 90, $y - 10, 710, $y - 10, $ink);
        $this->drawText($image, 5, 95, $y + 14, 'TOTAL', $ink);
        $this->drawText($image, 5, 610, $y + 14, '$43.20', $ink);

        $y += 95;
        $this->drawText($image, 4, 95, $y, 'PAYMENT: CARD **** 4242', $muted);
        $this->drawText($image, 4, 95, $y + 32, 'AUTH CODE: DEMO88', $muted);

        $this->drawDashedLine($image, 90, 710, 960, $rule);
        $this->drawText($image, 4, 210, 1005, 'THANK YOU FOR SHOPPING WITH US', $muted);
        $this->drawText($image, 3, 275, 1038, 'SYNTHETIC DEMO RECEIPT', $muted);

        $this->savePng($image, $path);
        unset($image);
    }

    private function generateCrumpledReceipt(string $path): void
    {
        $base = $this->createCanvas(800, 1200, 240, 236, 224);

        // Apply deterministic uneven lighting shadows simulating folded thermal paper.
        for ($y = 0; $y < 1200; $y++) {
            $wave = sin($y / 85.0) * 18.0 + cos($y / 210.0) * 14.0;
            $edge = ($y < 100 || $y > 1080) ? -18.0 : 0.0;
            $shade = (int) max(168, min(244, 226 + $wave + $edge));
            $bandColor = $this->color($base, $shade, max(160, $shade - 4), max(150, $shade - 12));
            imageline($base, 0, $y, 799, $y, $bandColor);
        }

        $ink = $this->color($base, 72, 70, 68);
        $faded = $this->color($base, 118, 114, 108);
        $creaseLight = $this->color($base, 248, 245, 236);
        $creaseDark = $this->color($base, 176, 170, 160);

        $this->drawText($base, 5, 210, 110, 'CORNER EXPRESS FUEL', $ink);
        $this->drawText($base, 4, 225, 145, '78 Sample Ave, Demo Bay', $faded);
        $this->drawText($base, 4, 110, 210, 'DATE: 2026-12-11  08:17', $ink);
        $this->drawText($base, 4, 110, 242, 'TXN: #THM-90418', $ink);

        $items = [
            ['Regular Unleaded 28L', '$36.40'],
            ['Hot Coffee Medium', '$2.95'],
            ['Sparkling Mint Pack', '$3.10'],
        ];

        $y = 330;
        foreach ($items as [$label, $price]) {
            $this->drawText($base, 5, 110, $y, $label, $ink);
            $this->drawText($base, 5, 575, $y, $price, $ink);
            $y += 66;
        }

        $this->drawText($base, 5, 110, 580, 'TOTAL DUE', $ink);
        $this->drawText($base, 5, 575, 580, '$42.45', $ink);
        $this->drawText($base, 4, 110, 660, 'DEBIT **** 0004', $faded);
        $this->drawText($base, 4, 220, 740, 'SYNTHETIC CRUMPLED RECEIPT', $faded);

        // Crease lines crossing the paper.
        imageline($base, 0, 290, 799, 345, $creaseDark);
        imageline($base, 0, 292, 799, 347, $creaseLight);
        imageline($base, 0, 610, 799, 560, $creaseDark);
        imageline($base, 0, 612, 799, 562, $creaseLight);
        imageline($base, 380, 0, 440, 1199, $creaseDark);

        // Deterministic sensor speckle noise.
        for ($i = 0; $i < 4200; $i++) {
            $nx = $this->nextRand(800);
            $ny = $this->nextRand(1200);
            $v = 110 + $this->nextRand(110);
            $dot = $this->color($base, $v, $v - 2, $v - 6);
            imagesetpixel($base, $nx, $ny, $dot);
        }

        $bg = $this->color($base, 198, 194, 186);
        $rotated = imagerotate($base, 3.2, $bg);
        unset($base);

        if (! $rotated instanceof GdImage) {
            throw new RuntimeException('Failed to rotate crumpled receipt image.');
        }

        $this->savePng($rotated, $path);
        unset($rotated);
    }

    private function generateAcmeInvoice1(string $path): void
    {
        $content = $this->buildInvoicePdfStream(
            invoiceNumber: 'INV-2026-001',
            issuedAt: '2026-12-01',
            dueAt: '2026-12-31',
            customerName: 'Demo Workspace Holdings',
            customerAddress: '100 Sample Plaza, Suite 400, Demo City',
            taxRef: 'VAT-DEMO-1001',
            items: [
                ['Cloud Archival Storage (12 mo)', '1', '600.00', '600.00'],
                ['Document Scanning Setup', '1', '250.00', '250.00'],
                ['On-Premise Training Hours', '3', '50.00', '150.00'],
            ],
            subtotal: '1000.00',
            tax: '100.00',
            total: '1100.00',
            offsetX: 0.0,
            offsetY: 0.0,
            tiltDegrees: 0.0
        );

        $this->writePdf($path, [$content]);
    }

    private function generateAcmeInvoice2Tilted(string $path): void
    {
        $content = $this->buildInvoicePdfStream(
            invoiceNumber: 'INV-2026-002',
            issuedAt: '2026-12-15',
            dueAt: '2027-01-14',
            customerName: 'Demo Workspace Holdings',
            customerAddress: '100 Sample Plaza, Suite 400, Demo City',
            taxRef: 'VAT-DEMO-1002',
            items: [
                ['Quarterly Support Retainer', '1', '800.00', '800.00'],
                ['Additional Scanner Licenses', '2', '125.00', '250.00'],
                ['OCR Profile Calibration', '1', '190.50', '190.50'],
            ],
            subtotal: '1240.50',
            tax: '124.05',
            total: '1364.55',
            offsetX: 16.0,
            offsetY: -12.0,
            tiltDegrees: 1.6
        );

        $this->writePdf($path, [$content]);
    }

    private function generateMultipageContract(string $path): void
    {
        $page1 = "q\n"
            ."0.12 0.16 0.24 rg\n"
            .$this->pdfText(52, 780, 'MASTER DOCUMENT SERVICES AGREEMENT', 16, true)
            ."0.35 0.40 0.48 rg\n"
            .$this->pdfText(52, 756, 'Reference: AGR-2026-004 | Effective Date: 2026-12-01 | Synthetic Demo Copy', 9)
            ."0.75 0.78 0.84 RG 1 w 52 742 m 543 742 l S\n"
            ."0.12 0.16 0.24 rg\n"
            .$this->pdfText(52, 710, '1. SCOPE OF SERVICES', 12, true)
            .$this->pdfText(52, 688, 'Provider agrees to supply local-first document indexing and archival software tools', 10)
            .$this->pdfText(52, 672, 'to Customer strictly within Customer-controlled infrastructure environments.', 10)
            .$this->pdfText(52, 636, '2. DATA PRIVACY AND LOCALITY', 12, true)
            .$this->pdfText(52, 614, 'No document contents may leave local storage without explicit, auditable consent', 10)
            .$this->pdfText(52, 598, 'from an authorized workspace administrator. Default processing remains offline.', 10)
            .$this->pdfText(52, 562, '3. TERM AND RENEWAL', 12, true)
            .$this->pdfText(52, 540, 'This agreement remains active for twelve (12) months from the Effective Date and', 10)
            .$this->pdfText(52, 524, 'may be terminated by either party with thirty (30) days written notice.', 10)
            .$this->pdfText(52, 488, '4. AUDIT TRAIL RETENTION', 12, true)
            .$this->pdfText(52, 466, 'Redaction and extraction events are recorded in append-only audit logs with no raw', 10)
            .$this->pdfText(52, 450, 'personal data values persisted inside application log files.', 10)
            ."0.50 0.54 0.60 rg\n"
            .$this->pdfText(255, 42, 'Page 1 of 2', 9)
            ."Q\n";

        // Intentionally sparse second page to exercise blank-page-candidate detection UI.
        $page2 = "q\n"
            ."0.45 0.48 0.55 rg\n"
            .$this->pdfText(188, 430, 'THIS PAGE INTENTIONALLY LEFT NEARLY BLANK', 10)
            .$this->pdfText(214, 410, 'Synthetic blank-page-candidate note', 9)
            .$this->pdfText(255, 42, 'Page 2 of 2', 9)
            ."Q\n";

        $this->writePdf($path, [$page1, $page2]);
    }

    private function generateUtilityBillPii(string $path): void
    {
        $image = $this->createCanvas(900, 1200, 255, 255, 255);
        $navy = $this->color($image, 20, 48, 92);
        $ink = $this->color($image, 28, 34, 44);
        $muted = $this->color($image, 95, 106, 122);
        $tint = $this->color($image, 240, 245, 252);
        $border = $this->color($image, 200, 212, 228);

        imagefilledrectangle($image, 0, 0, 899, 130, $navy);
        $white = $this->color($image, 255, 255, 255);
        $this->drawText($image, 5, 56, 38, 'EXAMPLE UTILITY CO.', $white);
        $this->drawText($image, 4, 56, 76, 'MONTHLY ELECTRICITY STATEMENT (SYNTHETIC PII)', $white);

        imagefilledrectangle($image, 52, 170, 848, 385, $tint);
        imagerectangle($image, 52, 170, 848, 385, $border);

        $this->drawText($image, 5, 80, 198, 'Customer: Jordan Taylor', $ink);
        $this->drawText($image, 4, 80, 236, 'Email:    jordan.taylor@example.test', $ink);
        $this->drawText($image, 4, 80, 270, 'Phone:    +1-555-0199', $ink);
        $this->drawText($image, 4, 80, 304, 'Account:  ACC-2026-0042', $ink);
        $this->drawText($image, 4, 80, 338, 'IBAN:     GB00EXMP00000000001234', $ink);

        $this->drawText($image, 5, 56, 440, 'Billing Period: 2026-11-01 to 2026-11-30', $ink);
        $this->drawLine($image, 56, 476, 844, 476, $border);

        $rows = [
            ['Off-Peak Usage (180 kWh @ $0.14)', '$25.20'],
            ['Peak Usage (140 kWh @ $0.26)', '$36.40'],
            ['Grid Service Fee', '$12.00'],
            ['Environmental Levy', '$4.40'],
        ];

        $y = 515;
        foreach ($rows as [$desc, $amt]) {
            $this->drawText($image, 5, 56, $y, $desc, $ink);
            $this->drawText($image, 5, 730, $y, $amt, $ink);
            $y += 58;
        }

        $this->drawLine($image, 56, $y + 10, 844, $y + 10, $navy);
        $this->drawText($image, 5, 56, $y + 42, 'AMOUNT DUE BY 2026-12-20', $navy);
        $this->drawText($image, 5, 730, $y + 42, '$78.00', $navy);

        $this->drawText($image, 4, 56, 940, 'Notice: All personal identifiers above are 100% synthetic test fixtures.', $muted);
        $this->drawText($image, 4, 56, 974, 'Use this document to test local PII detection and redaction brushing.', $muted);

        $this->savePng($image, $path);
        unset($image);
    }

    private function generateTwoColumnArticle(string $path): void
    {
        $image = $this->createCanvas(1000, 1200, 255, 255, 255);
        $ink = $this->color($image, 26, 30, 38);
        $accent = $this->color($image, 36, 94, 128);
        $rule = $this->color($image, 200, 208, 218);

        $this->drawText($image, 5, 64, 52, 'OPEN DOCUMENT ENGINEERING DIGEST', $accent);
        $this->drawText($image, 4, 64, 88, 'Issue 14  |  December 2026  |  Multi-Column Layout Sample', $ink);
        $this->drawLine($image, 64, 124, 936, 124, $accent);
        $this->drawLine($image, 500, 152, 500, 1080, $rule);

        $leftColumn = [
            'COLUMN ONE: LOCAL OCR',
            '',
            'Modern optical pipelines benefit',
            'greatly from deterministic image',
            'preparation before invoking any',
            'text recognition engine.',
            '',
            'Key steps include EXIF rotation,',
            'grayscale conversion, shadow',
            'normalization, and careful DPI',
            'rescaling for crisp glyphs.',
            '',
            'When documents contain sensitive',
            'records, local server processing',
            'avoids accidental third-party',
            'data egress and simplifies',
            'compliance auditing.',
        ];

        $rightColumn = [
            'COLUMN TWO: READING ORDER',
            '',
            'Without column segmentation,',
            'naive OCR engines merge lines',
            'across gutters, turning two',
            'coherent paragraphs into mixed',
            'and unreadable sentences.',
            '',
            'XY-cut partitioning identifies',
            'vertical whitespace gutters so',
            'each column can be emitted in',
            'natural human reading order.',
            '',
            'Downstream search, chunking,',
            'and Markdown exporters then',
            'preserve heading context and',
            'paragraph boundaries cleanly.',
        ];

        $y = 175;
        foreach ($leftColumn as $index => $line) {
            $color = $index === 0 ? $accent : $ink;
            $font = $index === 0 ? 5 : 4;
            $this->drawText($image, $font, 68, $y, $line, $color);
            $y += 46;
        }

        $y = 175;
        foreach ($rightColumn as $index => $line) {
            $color = $index === 0 ? $accent : $ink;
            $font = $index === 0 ? 5 : 4;
            $this->drawText($image, $font, 532, $y, $line, $color);
            $y += 46;
        }

        $this->drawLine($image, 64, 1110, 936, 1110, $rule);
        $this->drawText($image, 3, 355, 1132, 'SYNTHETIC TWO-COLUMN SAMPLE', $accent);

        $this->savePng($image, $path);
        unset($image);
    }

    private function generateMedicalFormCheckboxes(string $path): void
    {
        $image = $this->createCanvas(900, 1200, 255, 255, 255);
        $ink = $this->color($image, 24, 30, 38);
        $teal = $this->color($image, 20, 108, 104);
        $border = $this->color($image, 150, 162, 176);

        $this->drawText($image, 5, 64, 52, 'SYNTHETIC CLINIC INTAKE FORM', $teal);
        $this->drawText($image, 4, 64, 86, 'Form ID: MED-DEMO-2026-07  (Fictional Sample)', $ink);
        $this->drawLine($image, 64, 120, 836, 120, $teal);

        $this->drawText($image, 4, 64, 165, 'Patient Name:  Alex Morgan (Synthetic)', $ink);
        $this->drawText($image, 4, 64, 205, 'Visit Date:    2026-12-12', $ink);
        $this->drawText($image, 4, 64, 245, 'Record Ref:    PAT-00091', $ink);

        $this->drawText($image, 5, 64, 320, 'SYMPTOM & CONSENT CHECKLIST', $teal);

        $items = [
            ['Follow-up consultation', true],
            ['Known medication allergies', false],
            ['Digital receipt requested', true],
            ['External cloud sharing consent', false],
            ['Emergency contact verified', true],
        ];

        $y = 385;
        foreach ($items as [$label, $checked]) {
            imagerectangle($image, 70, $y, 102, $y + 32, $ink);
            if ($checked) {
                imagesetthickness($image, 3);
                imageline($image, 75, $y + 5, 97, $y + 27, $ink);
                imageline($image, 97, $y + 5, 75, $y + 27, $ink);
                imagesetthickness($image, 1);
            }
            $this->drawText($image, 5, 130, $y + 8, $label, $ink);
            $y += 76;
        }

        $this->drawText($image, 5, 64, 820, 'APPLICANT SIGNATURE', $teal);
        imagerectangle($image, 64, 860, 620, 995, $border);

        // Synthetic cursive-like signature stroke inside signature box.
        imagesetthickness($image, 2);
        $points = [
            [95, 945], [135, 895], [155, 950], [190, 912], [218, 944],
            [260, 905], [295, 942], [355, 926], [420, 934], [500, 920],
        ];
        for ($i = 0; $i < count($points) - 1; $i++) {
            imageline(
                $image,
                $points[$i][0],
                $points[$i][1],
                $points[$i + 1][0],
                $points[$i + 1][1],
                $ink
            );
        }
        imagesetthickness($image, 1);

        $this->drawText($image, 4, 64, 1020, 'Date Signed: 2026-12-12', $ink);

        $this->savePng($image, $path);
        unset($image);
    }

    private function generateHandwrittenNoteStub(string $path): void
    {
        $image = $this->createCanvas(850, 600, 252, 247, 232);
        $ruleBlue = $this->color($image, 198, 214, 232);
        $marginRed = $this->color($image, 224, 168, 168);
        $pen = $this->color($image, 42, 62, 128);
        $muted = $this->color($image, 118, 122, 132);

        // Ruled note card lines.
        for ($y = 110; $y <= 530; $y += 70) {
            imageline($image, 0, $y, 849, $y, $ruleBlue);
        }
        imageline($image, 90, 0, 90, 599, $marginRed);

        // Draw slightly jittered text lines plus slanted script strokes to mimic low-confidence handwriting.
        $this->drawText($image, 5, 118, 76, 'Meeting Notes - Thu PM', $pen);
        $this->drawText($image, 4, 124, 148, 'Call Alex re: pickup 4:30 pm', $pen);
        $this->drawText($image, 4, 116, 218, 'Bring archive box #14', $pen);
        $this->drawText($image, 4, 128, 288, 'Check meter read: 4082', $pen);

        // Simulated wavy ink loops along bottom lines.
        imagesetthickness($image, 2);
        for ($lineY = 365; $lineY <= 435; $lineY += 70) {
            $prevX = 120;
            $prevY = $lineY;
            for ($x = 132; $x <= 660; $x += 12) {
                $offset = (int) round(sin($x / 11.0 + $lineY) * 10.0) + $this->nextRand(5) - 2;
                $curY = $lineY + $offset;
                imageline($image, $prevX, $prevY, $x, $curY, $pen);
                $prevX = $x;
                $prevY = $curY;
            }
        }
        imagesetthickness($image, 1);

        $this->drawText($image, 3, 120, 550, 'SYNTHETIC LOW-CONFIDENCE HANDWRITING STUB', $muted);

        $this->savePng($image, $path);
        unset($image);
    }

    private function generateRotatedShippingLabel(string $path): void
    {
        $label = $this->createCanvas(900, 580, 255, 255, 255);
        $ink = $this->color($label, 18, 20, 24);
        $muted = $this->color($label, 88, 94, 106);

        imagesetthickness($label, 3);
        imagerectangle($label, 20, 20, 880, 560, $ink);
        imagesetthickness($label, 1);

        $this->drawText($label, 5, 48, 46, 'PARCEL PRIORITY - DEMO COURIER', $ink);
        $this->drawLine($label, 20, 92, 880, 92, $ink);

        $this->drawText($label, 4, 48, 118, 'FROM: North Hub Warehouse', $muted);
        $this->drawText($label, 4, 48, 148, '      12 Depot Road, Demo Port', $muted);
        $this->drawLine($label, 20, 188, 880, 188, $ink);

        $this->drawText($label, 5, 48, 214, 'TO:   Example Receiving Dept', $ink);
        $this->drawText($label, 5, 48, 252, '      500 Sample Way, Unit 8', $ink);
        $this->drawText($label, 5, 48, 290, '      DEMO CITY, DC 00100', $ink);

        $this->drawLine($label, 20, 342, 880, 342, $ink);

        // Deterministic synthetic Code128-style barcode bars.
        $x = 120;
        $pattern = [4, 2, 6, 3, 2, 5, 3, 2, 4, 4, 2, 6, 2, 3, 5, 2, 4, 3, 2, 6, 4, 2, 3, 5, 2, 4, 3, 2, 5, 3, 4, 2, 6, 2, 3, 4, 2, 5, 3, 4];
        foreach ($pattern as $index => $width) {
            $barWidth = $width * 3;
            if ($index % 2 === 0) {
                imagefilledrectangle($label, $x, 370, $x + $barWidth - 1, 492, $ink);
            }
            $x += $barWidth;
        }

        $this->drawText($label, 5, 260, 506, 'TRACK: ANAG-2026-000912', $ink);

        $white = $this->color($label, 255, 255, 255);
        $rotated = imagerotate($label, -90.0, $white);
        unset($label);

        if (! $rotated instanceof GdImage) {
            throw new RuntimeException('Failed to rotate shipping label image.');
        }

        $this->savePng($rotated, $path);
        unset($rotated);
    }

    private function generateExtremeWarpedReceipt(string $path): void
    {
        $srcSmallW = 420;
        $srcSmallH = 560;
        $srcW = 840;
        $srcH = 1120;
        $dstW = 1000;
        $dstH = 1333;

        $small = $this->createCanvas($srcSmallW, $srcSmallH, 246, 243, 236);
        $ink = $this->color($small, 22, 24, 30);
        $muted = $this->color($small, 82, 86, 96);
        $rule = $this->color($small, 178, 174, 166);

        $this->drawText($small, 5, 151, 28, 'HARBOR MARKET', $ink);
        $this->drawText($small, 3, 112, 52, '42 Example Street, Demo City', $muted);
        $this->drawText($small, 2, 162, 70, 'Tel: +1-555-0148', $muted);
        $this->drawDashedLine($small, 32, 388, 92, $rule);

        $this->drawText($small, 3, 36, 108, 'Date: 2026-12-18  19:42', $ink);
        $this->drawText($small, 3, 36, 128, 'Receipt #: RCP-2026-2099', $ink);
        $this->drawDashedLine($small, 32, 388, 150, $rule);

        $rows = [
            ['Sourdough Loaf', '$5.50'],
            ['Organic Whole Milk 1L', '$4.20'],
            ['Arabica Coffee Beans', '$12.80'],
            ['Sparkling Water 6-Pk', '$6.40'],
            ['Extra Virgin Olive Oil', '$11.10'],
            ['Aged Cheddar 250g', '$8.00'],
        ];

        $y = 172;
        foreach ($rows as [$label, $price]) {
            $this->drawText($small, 4, 36, $y, $label, $ink);
            $this->drawText($small, 4, 328, $y, $price, $ink);
            $y += 28;
        }

        $this->drawDashedLine($small, 32, 388, $y + 4, $rule);
        $y += 18;
        $this->drawText($small, 4, 36, $y, 'SUBTOTAL', $ink);
        $this->drawText($small, 4, 328, $y, '$48.00', $ink);
        $y += 24;
        $this->drawText($small, 4, 36, $y, 'TAX (8.0%)', $ink);
        $this->drawText($small, 4, 336, $y, '$3.84', $ink);
        $y += 26;
        $this->drawLine($small, 32, $y - 4, 388, $y - 4, $ink);
        $this->drawText($small, 5, 36, $y + 4, 'TOTAL', $ink);
        $this->drawText($small, 5, 324, $y + 4, '$51.84', $ink);

        $y += 38;
        $this->drawText($small, 3, 36, $y, 'PAYMENT: CARD **** 4242', $muted);
        $this->drawText($small, 3, 36, $y + 22, 'AUTH CODE: DEMO99', $muted);

        $this->drawDashedLine($small, 32, 388, 500, $rule);
        $this->drawText($small, 3, 105, 514, 'THANK YOU FOR SHOPPING WITH US', $muted);
        $this->drawText($small, 2, 144, 534, 'SYNTHETIC DEMO RECEIPT', $muted);

        $flat = $this->createCanvas($srcW, $srcH, 246, 243, 236);
        imagecopyresampled($flat, $small, 0, 0, 0, 0, $srcW, $srcH, $srcSmallW, $srcSmallH);
        unset($small);

        // Compute inverse homography from destination quad to unit receipt square [0,1]^2.
        $tlX = 0.21 * $dstW;
        $tlY = 0.08 * $dstH;
        $trX = 0.76 * $dstW;
        $trY = 0.14 * $dstH;
        $brX = 0.90 * $dstW;
        $brY = 0.89 * $dstH;
        $blX = 0.09 * $dstW;
        $blY = 0.84 * $dstH;

        $dx1 = $trX - $brX;
        $dx2 = $blX - $brX;
        $dx3 = $tlX - $trX + $brX - $blX;
        $dy1 = $trY - $brY;
        $dy2 = $blY - $brY;
        $dy3 = $tlY - $trY + $brY - $blY;
        $det = $dx1 * $dy2 - $dx2 * $dy1;

        $hg = ($dx3 * $dy2 - $dx2 * $dy3) / $det;
        $hh = ($dx1 * $dy3 - $dx3 * $dy1) / $det;
        $ha = $trX - $tlX + $hg * $trX;
        $hb = $blX - $tlX + $hh * $blX;
        $hc = $tlX;
        $hd = $trY - $tlY + $hg * $trY;
        $he = $blY - $tlY + $hh * $blY;
        $hf = $tlY;

        $invA = $he - $hf * $hh;
        $invB = $hc * $hh - $hb;
        $invC = $hb * $hf - $hc * $he;
        $invD = $hf * $hg - $hd;
        $invE = $ha - $hc * $hg;
        $invF = $hc * $hd - $ha * $hf;
        $invG = $hd * $hh - $he * $hg;
        $invH = $hb * $hg - $ha * $hh;
        $invI = $ha * $he - $hb * $hd;

        $dst = $this->createCanvas($dstW, $dstH, 42, 47, 56);
        $maxSrcX = $srcW - 1;
        $maxSrcY = $srcH - 1;
        $halfW = $dstW * 0.5;
        $halfH = $dstH * 0.5;
        $edgeFeather = 0.003;

        for ($dy = 0; $dy < $dstH; $dy++) {
            $ny = ($dy - $halfH) / $halfH;
            $rowD_A = $invB * $dy + $invC;
            $rowD_D = $invE * $dy + $invF;
            $rowD_G = $invH * $dy + $invI;

            // Shadow coordinates shifted up-left so shadow falls down-right.
            $sdy = $dy - 18.0;
            $sRowB = $invB * $sdy + $invC;
            $sRowE = $invE * $sdy + $invF;
            $sRowH = $invH * $sdy + $invI;

            for ($dx = 0; $dx < $dstW; $dx++) {
                $nx = ($dx - $halfW) / $halfW;
                $rad2 = $nx * $nx * 0.45 + $ny * $ny * 0.55;
                $deskGrain = (((($dx * 374761393 + $dy * 668265263) ^ 0x5BF03635) & 0x7) - 3) * 0.5;
                $vignette = 1.0 - min(0.28, $rad2 * 0.24);
                $deskR = 42.0 * $vignette + $deskGrain;
                $deskG = 47.0 * $vignette + $deskGrain;
                $deskB = 56.0 * $vignette + $deskGrain;

                $w = $invG * $dx + $rowD_G;
                $u = ($invA * $dx + $rowD_A) / $w;
                $v = ($invD * $dx + $rowD_D) / $w;

                $inMargin = 0.14;
                if ($u < -$inMargin || $u > 1.0 + $inMargin || $v < -$inMargin || $v > 1.0 + $inMargin) {
                    $c = ((int) max(0, min(255, round($deskR))) << 16)
                        | ((int) max(0, min(255, round($deskG))) << 8)
                        | (int) max(0, min(255, round($deskB)));
                    imagesetpixel($dst, $dx, $dy, $c);

                    continue;
                }

                // Soft drop shadow cast by the curved receipt onto the desk.
                $sdx = $dx - 14.0;
                $sw = $invG * $sdx + $sRowH;
                $su = ($invA * $sdx + $sRowB) / $sw;
                $sv = ($invD * $sdx + $sRowE) / $sw;
                $svCurved = $sv - $this->extremeReceiptCurveOffset($su, $sv);

                $outX = max(0.0, -$su, $su - 1.0);
                $outY = max(0.0, -$svCurved, $svCurved - 1.0);
                $shadowDist = sqrt($outX * $outX + $outY * $outY);
                if ($shadowDist < 0.045) {
                    $shadowFactor = 1.0 - 0.58 * (1.0 - $shadowDist / 0.045);
                    $deskR *= $shadowFactor;
                    $deskG *= $shadowFactor;
                    $deskB *= $shadowFactor;
                }

                $uClamped = max(0.0, min(1.0, $u));
                $curve = $this->extremeReceiptCurveOffset($uClamped, $v);
                $vSrc = $v - $curve;

                $edgeDist = min($u, 1.0 - $u, $vSrc, 1.0 - $vSrc);
                if ($edgeDist <= -$edgeFeather) {
                    $c = ((int) max(0, min(255, round($deskR))) << 16)
                        | ((int) max(0, min(255, round($deskG))) << 8)
                        | (int) max(0, min(255, round($deskB)));
                    imagesetpixel($dst, $dx, $dy, $c);

                    continue;
                }

                $fx = max(0.0, min((float) $maxSrcX, $u * $maxSrcX));
                $fy = max(0.0, min((float) $maxSrcY, $vSrc * $maxSrcY));
                $x0 = (int) $fx;
                $y0 = (int) $fy;
                $x1 = min($maxSrcX, $x0 + 1);
                $y1 = min($maxSrcY, $y0 + 1);
                $tx = $fx - $x0;
                $ty = $fy - $y0;
                $itx = 1.0 - $tx;
                $ity = 1.0 - $ty;

                $c00 = (int) imagecolorat($flat, $x0, $y0);
                $c10 = (int) imagecolorat($flat, $x1, $y0);
                $c01 = (int) imagecolorat($flat, $x0, $y1);
                $c11 = (int) imagecolorat($flat, $x1, $y1);

                $w00 = $itx * $ity;
                $w10 = $tx * $ity;
                $w01 = $itx * $ty;
                $w11 = $tx * $ty;

                $pr = $w00 * (($c00 >> 16) & 0xFF) + $w10 * (($c10 >> 16) & 0xFF) + $w01 * (($c01 >> 16) & 0xFF) + $w11 * (($c11 >> 16) & 0xFF);
                $pg = $w00 * (($c00 >> 8) & 0xFF) + $w10 * (($c10 >> 8) & 0xFF) + $w01 * (($c01 >> 8) & 0xFF) + $w11 * (($c11 >> 8) & 0xFF);
                $pb = $w00 * ($c00 & 0xFF) + $w10 * ($c10 & 0xFF) + $w01 * ($c01 & 0xFF) + $w11 * ($c11 & 0xFF);

                // Diagonal lighting gradient + 3D shading tied to local paper curl slope.
                $diagShade = 1.03 - 0.16 * $uClamped - 0.14 * max(0.0, min(1.0, $vSrc));
                $slope = (0.050 * M_PI * cos(M_PI * $uClamped) + 0.032 * M_PI * cos(2.0 * M_PI * $uClamped)) * (0.85 + 0.30 * max(0.0, min(1.0, $vSrc)));
                $curlShade = max(0.84, min(1.06, 1.0 - 0.65 * $slope));
                $paperGrain = (((($dx * 1597334677 + $dy * 3812015801) ^ 0x27D4EB2D) & 0x7) - 3) * 0.45;
                $shade = $diagShade * $curlShade;

                $pr = $pr * $shade + $paperGrain;
                $pg = $pg * $shade + $paperGrain;
                $pb = $pb * $shade + $paperGrain;

                if ($edgeDist < $edgeFeather) {
                    $alpha = max(0.0, min(1.0, ($edgeDist + $edgeFeather) / (2.0 * $edgeFeather)));
                    $invAlpha = 1.0 - $alpha;
                    $pr = $pr * $alpha + $deskR * $invAlpha;
                    $pg = $pg * $alpha + $deskG * $invAlpha;
                    $pb = $pb * $alpha + $deskB * $invAlpha;
                }

                $pixel = ((int) max(0, min(255, round($pr))) << 16)
                    | ((int) max(0, min(255, round($pg))) << 8)
                    | (int) max(0, min(255, round($pb)));
                imagesetpixel($dst, $dx, $dy, $pixel);
            }
        }

        unset($flat);
        $this->saveJpeg($dst, $path, 90);
        unset($dst);
    }

    private function extremeReceiptCurveOffset(float $u, float $v): float
    {
        $uClamped = max(0.0, min(1.0, $u));
        $vClamped = max(0.0, min(1.0, $v));
        $arch = 0.050 * sin(M_PI * $uClamped);
        $sRipple = 0.016 * sin(2.0 * M_PI * $uClamped);
        $depthScale = 0.85 + 0.30 * $vClamped;

        return ($arch + $sRipple) * $depthScale;
    }

    /**
     * @param  list<array{0: string, 1: string, 2: string, 3: string}>  $items
     */
    private function buildInvoicePdfStream(
        string $invoiceNumber,
        string $issuedAt,
        string $dueAt,
        string $customerName,
        string $customerAddress,
        string $taxRef,
        array $items,
        string $subtotal,
        string $tax,
        string $total,
        float $offsetX,
        float $offsetY,
        float $tiltDegrees,
    ): string {
        $rad = deg2rad($tiltDegrees);
        $cos = sprintf('%.5f', cos($rad));
        $sin = sprintf('%.5f', sin($rad));
        $negSin = sprintf('%.5f', -sin($rad));
        $dx = sprintf('%.2f', $offsetX);
        $dy = sprintf('%.2f', $offsetY);

        $stream = "q\n";
        $stream .= "{$cos} {$sin} {$negSin} {$cos} {$dx} {$dy} cm\n";
        $stream .= "0.10 0.22 0.42 rg\n";
        $stream .= "48 748 499 48 re f\n";
        $stream .= "1 1 1 rg\n";
        $stream .= $this->pdfText(64, 768, 'ACME SUPPLIES LTD', 16, true);
        $stream .= $this->pdfText(412, 768, 'TAX INVOICE', 14, true);

        $stream .= "0.12 0.16 0.22 rg\n";
        $stream .= $this->pdfText(52, 714, "Invoice No: {$invoiceNumber}", 11, true);
        $stream .= $this->pdfText(52, 696, "Issued: {$issuedAt}", 10);
        $stream .= $this->pdfText(52, 680, "Due Date: {$dueAt}", 10);
        $stream .= $this->pdfText(52, 664, "Tax Ref: {$taxRef}", 10);

        $stream .= $this->pdfText(320, 714, 'Bill To:', 10, true);
        $stream .= $this->pdfText(320, 696, $customerName, 10);
        $stream .= $this->pdfText(320, 680, $customerAddress, 9);

        // Table header
        $stream .= "0.92 0.94 0.97 rg 48 612 499 24 re f\n";
        $stream .= "0.70 0.75 0.82 RG 0.8 w 48 612 499 24 re S\n";
        $stream .= "0.12 0.16 0.22 rg\n";
        $stream .= $this->pdfText(58, 620, 'Description', 10, true);
        $stream .= $this->pdfText(340, 620, 'Qty', 10, true);
        $stream .= $this->pdfText(395, 620, 'Unit Price', 10, true);
        $stream .= $this->pdfText(478, 620, 'Amount', 10, true);

        $rowY = 588;
        foreach ($items as [$desc, $qty, $unit, $amount]) {
            $stream .= '0.84 0.87 0.91 RG 0.5 w 48 '.($rowY - 8).' 499 26 re S'."\n";
            $stream .= "0.12 0.16 0.22 rg\n";
            $stream .= $this->pdfText(58, $rowY, $desc, 9.5);
            $stream .= $this->pdfText(344, $rowY, $qty, 9.5);
            $stream .= $this->pdfText(400, $rowY, '$'.$unit, 9.5);
            $stream .= $this->pdfText(478, $rowY, '$'.$amount, 9.5);
            $rowY -= 26;
        }

        $summaryY = $rowY - 30;
        $stream .= $this->pdfText(380, $summaryY, 'Subtotal:', 10);
        $stream .= $this->pdfText(478, $summaryY, '$'.$subtotal, 10);
        $stream .= $this->pdfText(380, $summaryY - 20, 'Tax (10%):', 10);
        $stream .= $this->pdfText(478, $summaryY - 20, '$'.$tax, 10);
        $stream .= '0.10 0.22 0.42 RG 1 w 374 '.($summaryY - 30).' m 546 '.($summaryY - 30)." l S\n";
        $stream .= "0.10 0.22 0.42 rg\n";
        $stream .= $this->pdfText(380, $summaryY - 48, 'Total Due:', 11, true);
        $stream .= $this->pdfText(472, $summaryY - 48, '$'.$total, 11, true);

        $stream .= "0.45 0.50 0.56 rg\n";
        $stream .= $this->pdfText(52, 80, 'Synthetic invoice generated for deterministic Anagnosis demo verification.', 8.5);
        $stream .= $this->pdfText(52, 66, 'Acme Supplies Ltd | accounts@acme-supplies.example.test | +1-555-0101', 8.5);
        $stream .= "Q\n";

        return $stream;
    }

    /**
     * Minimal pure-PHP PDF 1.4 writer supporting single and multi-page A4 documents.
     *
     * @param  list<string>  $pageStreams
     */
    private function writePdf(string $path, array $pageStreams): void
    {
        $objects = [];

        // Object 1: Catalog, Object 2: Pages, Object 3: Helvetica, Object 4: Helvetica-Bold
        $pageObjectIds = [];
        $nextId = 5;

        foreach ($pageStreams as $stream) {
            $contentId = $nextId++;
            $pageId = $nextId++;
            $pageObjectIds[] = $pageId;

            $objects[$contentId] = sprintf(
                "<< /Length %d >>\nstream\n%sendstream",
                strlen($stream),
                $stream
            );

            $objects[$pageId] = sprintf(
                '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Resources << /Font << /F1 3 0 R /F2 4 0 R >> >> /Contents %d 0 R >>',
                $contentId
            );
        }

        $kids = implode(' ', array_map(static fn (int $id): string => "{$id} 0 R", $pageObjectIds));

        $objects[1] = '<< /Type /Catalog /Pages 2 0 R >>';
        $objects[2] = sprintf('<< /Type /Pages /Kids [ %s ] /Count %d >>', $kids, count($pageObjectIds));
        $objects[3] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>';
        $objects[4] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold >>';

        ksort($objects);

        $pdf = "%PDF-1.4\n";
        $offsets = [0 => 0];
        $maxId = max(array_keys($objects));

        for ($id = 1; $id <= $maxId; $id++) {
            $offsets[$id] = strlen($pdf);
            $pdf .= "{$id} 0 obj\n{$objects[$id]}\nendobj\n";
        }

        $xrefOffset = strlen($pdf);
        $pdf .= "xref\n0 ".($maxId + 1)."\n";
        $pdf .= "0000000000 65535 f \n";

        for ($id = 1; $id <= $maxId; $id++) {
            $pdf .= sprintf("%010d 00000 n \n", $offsets[$id]);
        }

        $pdf .= "trailer\n<< /Size ".($maxId + 1)." /Root 1 0 R >>\n";
        $pdf .= "startxref\n{$xrefOffset}\n%%EOF\n";

        if (file_put_contents($path, $pdf) === false) {
            throw new RuntimeException("Failed to write generated PDF sample: {$path}");
        }
    }

    private function pdfText(float $x, float $y, string $text, float $fontSize = 10.0, bool $bold = false): string
    {
        $fontRef = $bold ? 'F2' : 'F1';
        $escaped = str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $text);
        $escaped = preg_replace('/[^\x20-\x7E]/', '?', $escaped) ?? '';

        return sprintf("BT /%s %.2f Tf %.2f %.2f Td (%s) Tj ET\n", $fontRef, $fontSize, $x, $y, $escaped);
    }

    private function createCanvas(int $width, int $height, int $r, int $g, int $b): GdImage
    {
        $image = imagecreatetruecolor($width, $height);

        if (! $image instanceof GdImage) {
            throw new RuntimeException('Failed to initialize GD image canvas.');
        }

        $bg = $this->color($image, $r, $g, $b);
        imagefilledrectangle($image, 0, 0, $width - 1, $height - 1, $bg);

        return $image;
    }

    private function color(GdImage $image, int $r, int $g, int $b): int
    {
        $allocated = imagecolorallocate($image, $r, $g, $b);

        if ($allocated === false) {
            throw new RuntimeException('Failed to allocate GD color.');
        }

        return $allocated;
    }

    private function drawText(GdImage $image, int $font, int $x, int $y, string $text, int $color): void
    {
        imagestring($image, $font, $x, $y, $text, $color);
    }

    private function drawLine(GdImage $image, int $x1, int $y1, int $x2, int $y2, int $color): void
    {
        imageline($image, $x1, $y1, $x2, $y2, $color);
    }

    private function drawDashedLine(GdImage $image, int $x1, int $x2, int $y, int $color): void
    {
        for ($x = $x1; $x < $x2; $x += 12) {
            imageline($image, $x, $y, min($x + 6, $x2), $y, $color);
        }
    }

    private function savePng(GdImage $image, string $path): void
    {
        if (! imagepng($image, $path, 6)) {
            throw new RuntimeException("Failed to write generated PNG sample: {$path}");
        }
    }

    private function saveJpeg(GdImage $image, string $path, int $quality = 90): void
    {
        if (! imagejpeg($image, $path, $quality)) {
            throw new RuntimeException("Failed to write generated JPEG sample: {$path}");
        }
    }

    private function copyBundledSample(string $filename, string $targetPath): void
    {
        $sourcePath = resource_path('demo-samples'.DIRECTORY_SEPARATOR.$filename);

        if (! is_file($sourcePath)) {
            throw new RuntimeException("Bundled demo sample not found: {$sourcePath}");
        }

        if (! copy($sourcePath, $targetPath)) {
            throw new RuntimeException("Failed to copy bundled demo sample to: {$targetPath}");
        }
    }

    private function nextRand(int $max): int
    {
        $this->rngState = ($this->rngState * 1103515245 + 12345) & 0x7FFFFFFF;

        return $this->rngState % $max;
    }
}
