import { expect, test } from '@playwright/test'
import type { Page } from '@playwright/test'

async function loadSampleOnQuickScan(page: Page, sampleId: string, buttonTitle: RegExp): Promise<void> {
    const scanResponsePromise = page.waitForResponse(
        (response) =>
            response.url().includes('/ocr/scans') &&
            response.request().method() === 'POST',
    )
    await page.getByRole('button', { name: buttonTitle }).click()
    const scanResponse = await scanResponsePromise
    expect(scanResponse.status(), `POST /ocr/scans for ${sampleId}`).toBe(200)
}

test.describe('Workspace A — Quick scan', () => {
    test('loads clean and crumpled receipts, toggles pre-process canvas, and keeps AI panel hidden while AI is disabled', async ({ page }) => {
        const capabilitiesPromise = page.waitForResponse(
            (response) =>
                response.url().includes('/ocr/capabilities') &&
                response.request().method() === 'GET',
        )
        await page.goto('/quick-scan')
        await capabilitiesPromise

        await expect(page.getByRole('heading', { name: 'Quick scan', level: 1 })).toBeVisible()
        await expect(page.getByText('AI: Off — Zero Egress')).toBeVisible()
        await expect(page.getByRole('region', { name: 'AI assistance panel' })).toHaveCount(0)

        // Load clean receipt sample
        await loadSampleOnQuickScan(page, '01-clean-receipt', /Clean Retail Receipt/i)
        const resultPane = page.getByRole('region', { name: 'OCR result split view' })
        await expect(resultPane).toBeVisible()
        await expect(resultPane.getByRole('textbox', { name: 'Extracted OCR text' })).toHaveValue(
            /HARBOR MARKET/,
        )

        // Toggle pre-processing canvas collapsed and expanded
        const preprocessCanvas = page.getByRole('region', {
            name: 'Image pre-processing and redaction canvas',
        })
        await expect(preprocessCanvas).toBeVisible()

        await page.getByRole('button', { name: 'Collapse canvas' }).click()
        await expect(preprocessCanvas).toBeHidden()

        await page.getByRole('button', { name: 'Expand canvas' }).click()
        await expect(preprocessCanvas).toBeVisible()

        // Load crumpled/skewed thermal receipt sample
        await loadSampleOnQuickScan(page, '02-crumpled-receipt', /Crumpled Thermal Receipt/i)
        await expect(resultPane.getByRole('textbox', { name: 'Extracted OCR text' })).toHaveValue(
            /CORNER EXPRESS FUEL/,
        )

        // AI panel must stay completely unmounted while AI is disabled
        await expect(page.getByRole('region', { name: 'AI assistance panel' })).toHaveCount(0)
    })

    test('exports Markdown from a scanned clean receipt', async ({ page }) => {
        await page.goto('/quick-scan')
        await loadSampleOnQuickScan(page, '01-clean-receipt', /Clean Retail Receipt/i)

        const resultPane = page.getByRole('region', { name: 'OCR result split view' })
        await resultPane.getByRole('button', { name: 'Export', exact: true }).click()

        const exportResponsePromise = page.waitForResponse(
            (response) =>
                response.url().includes('/export/md') &&
                response.request().method() === 'GET',
        )
        const downloadPromise = page.waitForEvent('download')
        await resultPane.getByRole('menuitem', { name: /Markdown \(\.md\)/i }).click()

        const [exportResponse, download] = await Promise.all([
            exportResponsePromise,
            downloadPromise,
        ])
        expect(exportResponse.status()).toBe(200)
        expect(download.suggestedFilename()).toMatch(/\.md$/i)
    })

    test('switches AI provider to fake, enforces consent modal & payload inspector, streams SSE text, and records an /audit-logs entry', async ({ page }) => {
        await page.goto('/quick-scan')
        await expect(page.getByRole('region', { name: 'AI assistance panel' })).toHaveCount(0)

        await loadSampleOnQuickScan(page, '01-clean-receipt', /Clean Retail Receipt/i)

        // Switch AI provider to fake sandbox in the top bar
        const settingsPromise = page.waitForResponse(
            (response) =>
                response.url().includes('/demo/settings') &&
                response.request().method() === 'POST',
        )
        await page.getByLabel('AI provider').selectOption('fake')
        await settingsPromise

        // Register after settings POST resolves to avoid single-threaded php artisan serve race
        const capabilitiesPromise = page.waitForResponse(
            (response) =>
                response.url().includes('/ocr/capabilities') &&
                response.request().method() === 'GET',
        )
        const capsResponse = await capabilitiesPromise
        expect(capsResponse.status()).toBe(200)

        const aiPanel = page.getByRole('region', { name: 'AI assistance panel' })
        await expect(aiPanel).toBeVisible()
        await expect(aiPanel).toContainText('Mock External AI (Sandbox)')
        await expect(aiPanel).toContainText('External AI')

        // Trigger AI assist via freeform prompt
        await aiPanel.getByRole('textbox', { name: 'Prompt', exact: true }).fill('Summarize the receipt items and total.')
        await aiPanel.getByRole('button', { name: 'Run prompt' }).click()

        // Consent modal blocks confirm until checkbox is checked
        const dialog = page.getByRole('dialog', { name: /External AI Processing Consent/i })
        await expect(dialog).toBeVisible()

        const confirmBtn = dialog.getByRole('button', { name: /Confirm & Send/i })
        await expect(confirmBtn).toBeDisabled()

        // Expand payload inspector and verify payload preview contents
        const inspectorToggle = dialog.getByRole('button', { name: /Payload preview/i })
        await expect(inspectorToggle).toHaveAttribute('aria-expanded', 'false')
        await inspectorToggle.click()
        await expect(inspectorToggle).toHaveAttribute('aria-expanded', 'true')
        await expect(dialog).toContainText('HARBOR MARKET')
        await expect(dialog).toContainText('Bytes')

        // Confirm checkbox enables sending
        await dialog.getByRole('checkbox', { name: /I understand and consent/i }).check()
        await expect(confirmBtn).toBeEnabled()

        const aiAssistPromise = page.waitForResponse(
            (response) =>
                response.url().includes('/ai/assist') &&
                response.request().method() === 'POST',
        )
        await confirmBtn.click()
        const aiAssistResponse = await aiAssistPromise
        expect(aiAssistResponse.status()).toBe(200)
        expect(aiAssistResponse.headers()['content-type'] ?? '').toContain('text/event-stream')

        await expect(dialog).toBeHidden()
        await expect(aiPanel).toContainText('Draft ready')
        await expect(aiPanel.locator('pre.ocr-ai-stream-pre')).not.toHaveText('')
        await expect(aiPanel.getByRole('button', { name: 'Apply Text' })).toBeVisible()

        // Verify corresponding entry exists in /audit-logs
        await page.getByRole('link', { name: /Audit logs/i }).first().click()
        await expect(page.getByRole('heading', { name: /Privacy & AI audit logs/i, level: 1 })).toBeVisible()

        const auditTable = page.getByRole('table')
        const aiAssistRow = auditTable
            .getByRole('row')
            .filter({ hasText: /ai assist/i })
            .filter({ hasText: /fake/i })
            .first()
        await expect(
            aiAssistRow,
            'Expected an ai_assist audit log row for provider "fake" on /audit-logs (requires ocr_audit_logs table to be migrated in /demo).',
        ).toBeVisible()
    })
})
