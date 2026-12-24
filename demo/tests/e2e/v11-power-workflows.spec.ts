import { expect, test } from '@playwright/test'

test.describe('v1.1 Power Workflows', () => {
    test('opens command palette via top-bar button and Ctrl+K shortcut, filters Playground, and navigates on Enter', async ({ page }) => {
        await page.goto('/quick-scan')
        await page.waitForLoadState('networkidle')

        // Open via top-bar Search commands button
        const searchBtn = page.getByRole('button', { name: /Search commands/i })
        await searchBtn.click()

        const palette = page.getByRole('dialog', { name: 'Command palette' })
        await expect(palette).toBeVisible()
        await page.keyboard.press('Escape')
        await expect(palette).not.toBeVisible()
        await expect(searchBtn).toBeFocused()

        // Re-open via Ctrl+K (or Meta+K on macOS)
        await page.keyboard.press(process.platform === 'darwin' ? 'Meta+k' : 'Control+k')
        await expect(palette).toBeVisible()

        const combobox = palette.getByRole('combobox')
        await combobox.fill('Playground')
        await expect(palette.getByRole('option', { name: /Go to Playground/i })).toBeVisible()

        await combobox.press('Enter')
        await page.waitForURL('**/playground')
        await expect(page.getByRole('heading', { name: /Playground/i, level: 1 })).toBeVisible()
    })

    test('runs offline Template Match Debugger on /playground and renders decision badge and score breakdown bars', async ({ page }) => {
        await page.goto('/playground')
        await page.waitForLoadState('networkidle')

        await page.getByLabel('Sample document').selectOption('10-acme-invoice-2-tilted')

        const debugPromise = page.waitForResponse(
            (response) =>
                response.url().includes('/demo/playground/debug-match') &&
                response.request().method() === 'POST',
        )
        await page.getByRole('button', { name: 'Analyze match', exact: true }).click()
        const debugResponse = await debugPromise
        expect(debugResponse.status()).toBe(200)

        const debuggerSection = page.getByRole('region', { name: 'Template Match Debugger' })
        await expect(debuggerSection.getByText('Auto-applied', { exact: true })).toBeVisible()
        await expect(debuggerSection.getByRole('progressbar', { name: /Text score/i }).first()).toBeVisible()
        await expect(debuggerSection.getByRole('progressbar', { name: /Layout score/i }).first()).toBeVisible()
        await expect(debuggerSection.getByRole('progressbar', { name: /Visual score/i }).first()).toBeVisible()
        await expect(debuggerSection.getByRole('progressbar', { name: /Structure score/i }).first()).toBeVisible()
    })

    test('seeds a 3-document sample batch on /batch and exercises Approve & Next', async ({ page }) => {
        await page.goto('/batch')
        await page.waitForLoadState('networkidle')

        const seedPromise = page.waitForResponse(
            (response) =>
                response.url().includes('/demo/batches/seed-sample') &&
                response.request().method() === 'POST',
        )
        await page.getByRole('button', { name: 'Create sample batch (3 docs)' }).first().click()
        const seedResponse = await seedPromise
        expect(seedResponse.status()).toBe(201)

        const inbox = page.getByRole('region', { name: 'Batch review inbox' })
        await expect(inbox).toBeVisible()

        const queueItems = inbox.getByRole('complementary', { name: 'Extraction queue' }).getByRole('listitem')
        await expect(queueItems).toHaveCount(3)
        await expect(inbox.getByText('3 pending', { exact: true })).toBeVisible()

        const approvePromise = page.waitForResponse(
            (response) =>
                response.url().includes('/ocr/extractions/') &&
                response.url().endsWith('/approve') &&
                response.request().method() === 'POST',
        )
        await inbox.getByRole('button', { name: 'Approve & Next', exact: true }).click()
        const approveResponse = await approvePromise
        expect(approveResponse.status()).toBe(200)

        await expect(inbox.getByText('2 pending', { exact: true })).toBeVisible()
        await expect(inbox.getByText('1 committed', { exact: true })).toBeVisible()
    })

    test('loads a sample on /importer and toggles page triage bar, line strip, minimap, and reading font', async ({ page }) => {
        await page.goto('/importer')
        await page.waitForLoadState('networkidle')

        const scanPromise = page.waitForResponse(
            (response) =>
                response.url().includes('/ocr/scans') &&
                response.request().method() === 'POST',
        )
        await page.getByRole('button', { name: /Acme Supplies Invoice #INV-2026-001/i }).click()
        const scanResponse = await scanPromise
        expect(scanResponse.status()).toBe(200)

        await expect(page.getByRole('region', { name: 'Page triage bar' })).toBeVisible()

        const displayControls = page.getByRole('group', { name: 'Viewer display controls' })
        const lineStripBtn = displayControls.getByRole('button', { name: 'Line strip', exact: true })
        await lineStripBtn.click()
        await expect(lineStripBtn).toHaveAttribute('aria-pressed', 'true')
        await expect(page.getByRole('region', { name: 'Line strip inspection' })).toBeVisible()

        const minimapBtn = displayControls.getByRole('button', { name: 'Minimap', exact: true })
        await minimapBtn.click()
        await expect(minimapBtn).toHaveAttribute('aria-pressed', 'true')
        await expect(page.getByRole('region', { name: 'Page overview minimap' })).toBeVisible()

        const fontSelect = displayControls.getByLabel('Font')
        await fontSelect.selectOption('dyslexic')
        await expect(fontSelect).toHaveValue('dyslexic')
    })
})
