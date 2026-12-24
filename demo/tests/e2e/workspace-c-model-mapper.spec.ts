import { expect, test } from '@playwright/test'

test.describe('Workspace C — Structured model importer', () => {
    test('auto-matches 03-acme-invoice-1, validates hard error & math mismatch warning, commits with undo/re-commit, inspects provenance in /records, and cleans up', async ({ page }) => {
        await page.goto('/importer')
        await expect(
            page.getByRole('heading', { name: 'Structured model importer', level: 1 }),
        ).toBeVisible()

        // Load 03-acme-invoice-1 sample
        const scanPromise = page.waitForResponse(
            (response) =>
                response.url().includes('/ocr/scans') &&
                response.request().method() === 'POST',
        )
        const initialValidatePromise = page.waitForResponse(
            (response) =>
                response.url().includes('/ocr/targets/invoice/validate') &&
                response.request().method() === 'POST',
        )
        await page.getByRole('button', { name: /Acme Supplies Invoice #INV-2026-001/i }).click()
        const scanResponse = await scanPromise
        expect(scanResponse.status()).toBe(200)
        await initialValidatePromise

        // Verify auto-matched template
        const matchBanner = page.getByRole('region', { name: 'Template match status' })
        await expect(matchBanner).toBeVisible()
        await expect(matchBanner).toHaveAttribute('data-decision', 'auto_applied')
        await expect(matchBanner).toContainText('Template auto-applied: Acme Standard Invoice')

        const mapper = page.getByRole('region', { name: 'Model field mapper' })
        await expect(mapper.getByRole('textbox', { name: /Invoice Number/i })).toHaveValue('INV-2026-001')

        // Trigger invalid date "O1/12/2026" -> red error + assertive ARIA announcement
        const issuedAtInput = mapper.getByRole('textbox', { name: /Issued Date/i })
        const badDateValidatePromise = page.waitForResponse(
            (response) =>
                response.url().includes('/ocr/targets/invoice/validate') &&
                response.request().method() === 'POST',
        )
        await issuedAtInput.fill('O1/12/2026')
        await issuedAtInput.blur()
        await badDateValidatePromise

        await expect(issuedAtInput).toHaveAttribute('aria-invalid', 'true')
        const errorAlert = mapper.locator('[role="alert"][aria-live="assertive"]')
        await expect(errorAlert).toBeVisible()
        await expect(errorAlert).toContainText(/hard error/i)
        await expect(errorAlert).toContainText(/validation error/i)
        await expect(errorAlert).toContainText(/issued_at/i)

        // Fix date back to valid value and trigger math mismatch soft warning
        const fixDateValidatePromise = page.waitForResponse(
            (response) =>
                response.url().includes('/ocr/targets/invoice/validate') &&
                response.request().method() === 'POST',
        )
        await issuedAtInput.fill('2026-12-01')
        await issuedAtInput.blur()
        await fixDateValidatePromise

        const totalInput = mapper.getByRole('textbox', { name: /Total Amount/i })
        const mathValidatePromise = page.waitForResponse(
            (response) =>
                response.url().includes('/ocr/targets/invoice/validate') &&
                response.request().method() === 'POST',
        )
        await totalInput.fill('9999.99')
        await totalInput.blur()
        await mathValidatePromise

        const warningBanner = mapper.getByRole('status').filter({
            hasText: /Review warnings before committing/i,
        })
        await expect(warningBanner).toBeVisible()
        await expect(warningBanner).toContainText(/does not match total/i)

        const commitBtn = mapper.getByRole('button', { name: 'Commit', exact: true })
        await expect(commitBtn).toBeDisabled()

        // Acknowledge warnings and commit
        await warningBanner.getByRole('checkbox', { name: /Acknowledge warnings/i }).check()
        await expect(commitBtn).toBeEnabled()

        const firstCommitPromise = page.waitForResponse(
            (response) =>
                response.url().includes('/ocr/targets/invoice/commit') &&
                response.request().method() === 'POST',
        )
        await commitBtn.click()
        const firstCommitResponse = await firstCommitPromise
        expect(firstCommitResponse.status()).toBe(201)

        // Verify undo toast and undo commit
        const undoToastBtn = page.getByRole('button', { name: 'Undo commit' })
        await expect(undoToastBtn).toBeVisible()
        await expect(page.getByText('Saved INV-2026-001', { exact: false }).first()).toBeVisible()

        const undoPromise = page.waitForResponse(
            (response) =>
                response.url().includes('/undo') &&
                response.request().method() === 'POST',
        )
        await undoToastBtn.click()
        const undoResponse = await undoPromise
        expect(undoResponse.status()).toBe(200)
        await expect(page.getByText(/rolled back|undone/i).first()).toBeVisible()

        // Re-commit invoice
        const secondCommitPromise = page.waitForResponse(
            (response) =>
                response.url().includes('/ocr/targets/invoice/commit') &&
                response.request().method() === 'POST',
        )
        await commitBtn.click()
        const secondCommitResponse = await secondCommitPromise
        expect(secondCommitResponse.status()).toBe(201)
        await expect(page.getByRole('button', { name: 'Undo commit' })).toBeVisible()

        // Visit /records and click a provenance field inside <OcrSourceViewer>
        await page.getByRole('link', { name: 'Inspect in Records' }).click()
        await expect(page.getByRole('heading', { name: 'Committed records', level: 1 })).toBeVisible()

        const invoiceRow = page.getByRole('row').filter({ hasText: 'INV-2026-001' }).first()
        await expect(invoiceRow).toBeVisible()
        await invoiceRow.getByRole('button', { name: 'Inspect' }).click()

        const drawer = page.getByRole('dialog', { name: 'INV-2026-001' })
        await expect(drawer).toBeVisible()

        const provenanceBtn = drawer.getByRole('button', { name: /Issued at/i })
        await expect(provenanceBtn).toBeVisible()
        await provenanceBtn.click()
        await expect(provenanceBtn).toHaveAttribute('aria-pressed', 'true')

        const sourceViewer = drawer.getByRole('region', { name: /Document source/i })
        await expect(sourceViewer.or(drawer.locator('[aria-live="polite"]')).first()).toContainText(
            /issued_at/i,
        )

        // Clean up the created invoice so repeated runs stay isolated (two-step confirm)
        await drawer.getByRole('button', { name: 'Delete invoice' }).click()
        const confirmDeleteBtn = drawer.getByRole('button', { name: /Confirm delete/i })
        await expect(confirmDeleteBtn).toBeVisible()

        const deleteResponsePromise = page.waitForResponse(
            (response) =>
                response.url().includes('/records/') &&
                response.request().method() === 'DELETE',
        )
        await confirmDeleteBtn.click()
        const deleteResponse = await deleteResponsePromise
        expect(deleteResponse.status()).toBe(303)
        await expect(drawer).toBeHidden()
        await expect(page.getByRole('row').filter({ hasText: 'INV-2026-001' })).toHaveCount(0)
    })

    test('auto-matches tilted 10-acme-invoice-2-tilted offline with shift alignment', async ({ page }) => {
        await page.goto('/importer')

        const scanPromise = page.waitForResponse(
            (response) =>
                response.url().includes('/ocr/scans') &&
                response.request().method() === 'POST',
        )
        await page
            .getByRole('button', { name: /Acme Supplies Invoice #INV-2026-002 \(Tilted\)/i })
            .click()
        const scanResponse = await scanPromise
        expect(scanResponse.status()).toBe(200)

        const matchBanner = page.getByRole('region', { name: 'Template match status' })
        await expect(matchBanner).toBeVisible()
        await expect(matchBanner).toHaveAttribute('data-decision', 'auto_applied')
        await expect(matchBanner).toContainText('Template auto-applied: Acme Standard Invoice')
        await expect(matchBanner).toContainText('Local Server')
        await expect(matchBanner).toContainText(/dx [+-]\d+\.\d{3}, dy [+-]\d+\.\d{3}/)

        const mapper = page.getByRole('region', { name: 'Model field mapper' })
        await expect(mapper.getByRole('textbox', { name: /Invoice Number/i })).toHaveValue('INV-2026-002')
    })
})
