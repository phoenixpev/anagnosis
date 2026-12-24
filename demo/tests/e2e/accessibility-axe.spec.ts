import AxeBuilder from '@axe-core/playwright'
import { expect, test } from '@playwright/test'
import type { Page } from '@playwright/test'

const WCAG_TAGS = ['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa'] as const

const ROUTES: ReadonlyArray<{ path: string; label: string }> = [
    { path: '/quick-scan', label: 'Quick scan' },
    { path: '/vault', label: 'Vault' },
    { path: '/importer', label: 'Importer' },
    { path: '/records', label: 'Records' },
    { path: '/batch', label: 'Batch' },
    { path: '/playground', label: 'Playground' },
    { path: '/audit-logs', label: 'Audit logs' },
]

async function ensureDarkMode(page: Page): Promise<void> {
    const toggle = page.getByRole('button', { name: 'Dark theme', exact: true })
    const hasDarkClass = await page.evaluate(() =>
        document.documentElement.classList.contains('dark'),
    )
    if (!hasDarkClass) {
        await toggle.click()
    }
    await expect(page.locator('html')).toHaveClass(/\bdark\b/)
    await expect(toggle).toHaveAttribute('aria-pressed', 'true')
}

async function assertNoBlockingViolations(page: Page, contextLabel: string): Promise<void> {
    const results = await new AxeBuilder({ page })
        .withTags([...WCAG_TAGS])
        .analyze()

    const blocking = results.violations.filter(
        (violation) =>
            violation.impact === 'critical' ||
            violation.impact === 'serious' ||
            violation.impact === 'moderate',
    )

    const summary = blocking.map((violation) => ({
        id: violation.id,
        impact: violation.impact,
        description: violation.description,
        helpUrl: violation.helpUrl,
        nodes: violation.nodes.map((node) => ({
            target: node.target,
            html: node.html,
            failureSummary: node.failureSummary,
        })),
    }))

    expect(
        blocking,
        `WCAG 2.2 AA critical/serious/moderate violations on ${contextLabel}:\n${JSON.stringify(summary, null, 2)}`,
    ).toEqual([])
}

test.describe('Accessibility (axe-core WCAG 2.2 AA)', () => {
    for (const route of ROUTES) {
        test(`${route.label} (${route.path}) has 0 critical/serious/moderate violations in light mode`, async ({ page }) => {
            await page.emulateMedia({ colorScheme: 'light' })
            await page.goto(route.path)
            await page.waitForLoadState('networkidle')
            await expect(page.getByRole('heading', { level: 1 })).toBeVisible()

            await assertNoBlockingViolations(page, `${route.path} (light)`)
        })
    }

    test('Quick scan Word sync tab has 0 critical/serious/moderate violations', async ({ page }) => {
        await page.emulateMedia({ colorScheme: 'light' })
        await page.goto('/quick-scan')
        await page.waitForLoadState('networkidle')

        const scanPromise = page.waitForResponse(
            (response) =>
                response.url().includes('/ocr/scans') &&
                response.request().method() === 'POST',
        )
        await page.getByRole('button', { name: /Clean Retail Receipt/i }).click()
        await scanPromise

        const resultPane = page.getByRole('region', { name: 'OCR result split view' })
        await resultPane.getByRole('tab', { name: /Word sync/i }).click()
        await expect(resultPane.getByRole('tabpanel', { name: /Word sync/i })).toBeVisible()

        await assertNoBlockingViolations(page, 'Quick scan Word sync tab (light)')
    })

    test('Vault import JSON pack panel has 0 critical/serious/moderate violations', async ({ page }) => {
        await page.emulateMedia({ colorScheme: 'light' })
        await page.goto('/vault')
        await page.waitForLoadState('networkidle')

        await page.getByRole('button', { name: 'Import JSON pack', exact: true }).click()
        await expect(page.getByLabel(/Import portable Template Pack/i)).toBeVisible()

        await assertNoBlockingViolations(page, 'Vault import JSON pack panel (light)')
    })

    test('Records detail drawer has 0 critical/serious/moderate violations', async ({ page }) => {
        await page.emulateMedia({ colorScheme: 'light' })
        await page.goto('/records')
        await page.waitForLoadState('networkidle')

        const detailPromise = page.waitForResponse(
            (response) =>
                response.url().includes('/records/') &&
                response.request().method() === 'GET',
        )
        await page.getByRole('button', { name: /^Inspect invoice/i }).first().click()
        await detailPromise

        await expect(page.getByRole('dialog')).toBeVisible()
        await assertNoBlockingViolations(page, 'Records detail drawer (light)')
    })

    test('GuidedTour modal has 0 critical/serious/moderate violations', async ({ page }) => {
        await page.emulateMedia({ colorScheme: 'light' })
        await page.goto('/quick-scan')
        await page.waitForLoadState('networkidle')

        await page.getByRole('button', { name: 'Guided tour' }).click()
        await expect(page.getByRole('dialog', { name: 'Local-first OCR' })).toBeVisible()

        await assertNoBlockingViolations(page, 'GuidedTour modal (light)')
    })

    test('OcrQuickFillButton dialog has 0 critical/serious/moderate violations', async ({ page }) => {
        await page.emulateMedia({ colorScheme: 'light' })
        await page.goto('/quick-scan')
        await page.waitForLoadState('networkidle')

        const schemaPromise = page.waitForResponse(
            (response) =>
                response.url().includes('/ocr/targets/contact/schema') &&
                response.request().method() === 'GET',
        )
        await page.getByRole('button', { name: 'Scan to fill contact' }).click()
        await schemaPromise

        await expect(page.getByRole('dialog', { name: 'Scan to fill contact' })).toBeVisible()
        await assertNoBlockingViolations(page, 'OcrQuickFillButton dialog (light)')
    })

    test('mobile navigation drawer has 0 critical/serious/moderate violations', async ({ page }) => {
        await page.setViewportSize({ width: 390, height: 844 })
        await page.emulateMedia({ colorScheme: 'light' })
        await page.goto('/quick-scan')
        await page.waitForLoadState('networkidle')

        await page.getByRole('button', { name: 'Open workspace navigation' }).click()
        await expect(page.getByRole('dialog', { name: 'Workspace navigation' })).toBeVisible()

        await assertNoBlockingViolations(page, 'Mobile navigation drawer (light)')
    })

    test('open <OcrAiConsentModal> has 0 critical/serious/moderate violations', async ({ page }) => {
        await page.emulateMedia({ colorScheme: 'light' })
        await page.goto('/quick-scan')

        // Load utility bill PII sample so the PII alert inside the consent modal is audited too
        const scanPromise = page.waitForResponse(
            (response) =>
                response.url().includes('/ocr/scans') &&
                response.request().method() === 'POST',
        )
        await page.getByRole('button', { name: /Utility Bill \(Synthetic PII\)/i }).click()
        await scanPromise

        // Switch AI provider to fake sandbox
        const settingsPromise = page.waitForResponse(
            (response) =>
                response.url().includes('/demo/settings') &&
                response.request().method() === 'POST',
        )
        await page.getByLabel('AI provider').selectOption('fake')
        await settingsPromise

        // Register after settings POST resolves to avoid single-threaded php artisan serve race
        const capsPromise = page.waitForResponse(
            (response) =>
                response.url().includes('/ocr/capabilities') &&
                response.request().method() === 'GET',
        )
        await capsPromise

        const aiPanel = page.getByRole('region', { name: 'AI assistance panel' })
        await expect(aiPanel).toBeVisible()
        await aiPanel.getByRole('textbox', { name: 'Prompt', exact: true }).fill('Check statement summary.')
        await aiPanel.getByRole('button', { name: 'Run prompt' }).click()

        const dialog = page.getByRole('dialog', { name: /External AI Processing Consent/i })
        await expect(dialog).toBeVisible()

        await assertNoBlockingViolations(page, 'open <OcrAiConsentModal> (light)')
    })

    for (const route of ROUTES) {
        test(`${route.label} (${route.path}) has 0 critical/serious/moderate violations in dark mode`, async ({ page }) => {
            await page.emulateMedia({ colorScheme: 'dark' })
            await page.goto(route.path)
            await page.waitForLoadState('networkidle')
            await expect(page.getByRole('heading', { level: 1 })).toBeVisible()

            await ensureDarkMode(page)

            await assertNoBlockingViolations(page, `${route.path} (dark)`)
        })
    }

    test('expanded <OcrTemplateMatchBanner> has 0 critical/serious/moderate violations in dark mode', async ({ page }) => {
        await page.emulateMedia({ colorScheme: 'dark' })
        await page.goto('/vault')
        await page.waitForLoadState('networkidle')
        await expect(page.getByRole('heading', { level: 1 })).toBeVisible()

        await ensureDarkMode(page)

        const scanPromise = page.waitForResponse(
            (response) =>
                response.url().includes('/ocr/scans') &&
                response.request().method() === 'POST',
        )
        await page.getByRole('button', { name: /Utility Bill \(Synthetic PII\)/i }).click()
        await scanPromise

        const matchBanner = page.getByRole('region', { name: 'Template match status' })
        await expect(matchBanner).toBeVisible()
        await expect(matchBanner).toHaveAttribute('data-decision', 'auto_applied')

        const scoreDetailsBtn = matchBanner.getByRole('button', { name: 'Score details' })
        await scoreDetailsBtn.click()
        await expect(scoreDetailsBtn).toHaveAttribute('aria-expanded', 'true')

        await assertNoBlockingViolations(page, 'expanded <OcrTemplateMatchBanner> (dark)')
    })

    test('OcrQuickFillButton dialog has 0 critical/serious/moderate violations in dark mode', async ({ page }) => {
        await page.emulateMedia({ colorScheme: 'dark' })
        await page.goto('/quick-scan')
        await page.waitForLoadState('networkidle')
        await expect(page.getByRole('heading', { level: 1 })).toBeVisible()

        await ensureDarkMode(page)

        const schemaPromise = page.waitForResponse(
            (response) =>
                response.url().includes('/ocr/targets/contact/schema') &&
                response.request().method() === 'GET',
        )
        await page.getByRole('button', { name: 'Scan to fill contact' }).click()
        await schemaPromise

        await expect(page.getByRole('dialog', { name: 'Scan to fill contact' })).toBeVisible()
        await assertNoBlockingViolations(page, 'OcrQuickFillButton dialog (dark)')
    })

    test('Records detail drawer has 0 critical/serious/moderate violations in dark mode', async ({ page }) => {
        await page.emulateMedia({ colorScheme: 'dark' })
        await page.goto('/records')
        await page.waitForLoadState('networkidle')
        await expect(page.getByRole('heading', { level: 1 })).toBeVisible()

        await ensureDarkMode(page)

        const detailPromise = page.waitForResponse(
            (response) =>
                response.url().includes('/records/') &&
                response.request().method() === 'GET',
        )
        await page.getByRole('button', { name: /^Inspect invoice/i }).first().click()
        await detailPromise

        await expect(page.getByRole('dialog')).toBeVisible()
        await assertNoBlockingViolations(page, 'Records detail drawer (dark)')
    })

    test('OcrQuickFillButton traps Shift+Tab on open and restores focus on Escape', async ({ page }) => {
        await page.emulateMedia({ colorScheme: 'light' })
        await page.goto('/quick-scan')
        await page.waitForLoadState('networkidle')

        const trigger = page.getByRole('button', { name: 'Scan to fill contact' })
        const schemaPromise = page.waitForResponse(
            (response) =>
                response.url().includes('/ocr/targets/contact/schema') &&
                response.request().method() === 'GET',
        )
        await trigger.click()
        await schemaPromise

        const dialog = page.getByRole('dialog', { name: 'Scan to fill contact' })
        await expect(dialog).toBeVisible()
        await expect(dialog).toBeFocused()

        await page.keyboard.press('Shift+Tab')
        await expect(dialog.getByRole('button', { name: 'Cancel' })).toBeFocused()

        await page.keyboard.press('Escape')
        await expect(dialog).not.toBeVisible()
        await expect(trigger).toBeFocused()
    })

    test('Records detail drawer closes on Escape and restores focus', async ({ page }) => {
        await page.emulateMedia({ colorScheme: 'light' })
        await page.goto('/records')
        await page.waitForLoadState('networkidle')

        const inspectButton = page.getByRole('button', { name: /^Inspect invoice/i }).first()
        const detailPromise = page.waitForResponse(
            (response) =>
                response.url().includes('/records/') &&
                response.request().method() === 'GET',
        )
        await inspectButton.click()
        await detailPromise

        const dialog = page.getByRole('dialog')
        await expect(dialog).toBeVisible()

        await page.keyboard.press('Escape')
        await expect(dialog).not.toBeVisible()
        await expect(inspectButton).toBeFocused()
    })

    test('GuidedTour modal closes cleanly on Escape and restores focus', async ({ page }) => {
        await page.emulateMedia({ colorScheme: 'light' })
        await page.goto('/quick-scan')
        await page.waitForLoadState('networkidle')

        const tourTrigger = page.getByRole('button', { name: 'Guided tour' })
        await tourTrigger.click()

        const dialog = page.getByRole('dialog', { name: 'Local-first OCR' })
        await expect(dialog).toBeVisible()

        await page.keyboard.press('Escape')
        await expect(dialog).not.toBeVisible()
        await expect(tourTrigger).toBeFocused()
    })

    test('opened <OcrCommandPalette> has 0 critical/serious/moderate violations, traps Shift+Tab, and restores focus on Escape', async ({ page }) => {
        await page.emulateMedia({ colorScheme: 'light' })
        await page.goto('/quick-scan')
        await page.waitForLoadState('networkidle')

        const trigger = page.getByRole('button', { name: /Search commands/i })
        await trigger.click()

        const dialog = page.getByRole('dialog', { name: 'Command palette' })
        await expect(dialog).toBeVisible()
        await expect(dialog.getByRole('combobox')).toBeFocused()

        await assertNoBlockingViolations(page, 'opened <OcrCommandPalette> (light)')

        // First Shift+Tab moves to Close button (inside dialog); second Shift+Tab wraps to combobox (inside dialog).
        await page.keyboard.press('Shift+Tab')
        await expect(dialog.getByRole('button', { name: /Close Command palette/i })).toBeFocused()
        await page.keyboard.press('Shift+Tab')
        await expect(dialog.getByRole('combobox')).toBeFocused()

        await page.keyboard.press('Escape')
        await expect(dialog).not.toBeVisible()
        await expect(trigger).toBeFocused()
    })

    async function deleteBatchWithCsrf(page: Page, batchId: string): Promise<void> {
        const cookies = await page.context().cookies()
        const xsrfCookie = cookies.find((cookie) => cookie.name === 'XSRF-TOKEN')
        const headers: Record<string, string> = {
            Accept: 'application/json',
            'X-Requested-With': 'XMLHttpRequest',
        }
        if (xsrfCookie) {
            try {
                headers['X-XSRF-TOKEN'] = decodeURIComponent(xsrfCookie.value)
            } catch {
                headers['X-XSRF-TOKEN'] = xsrfCookie.value
            }
        }
        await page.request.delete(`/ocr/batches/${encodeURIComponent(batchId)}`, { headers })
    }

    async function expandPlaygroundV20Panels(page: Page): Promise<void> {
        const inspector = page.getByRole('region', { name: 'Pipeline Inspector' })
        await expect(inspector).toBeVisible()
        await inspector.getByRole('button', { name: 'Show details', exact: true }).first().click()
        await expect(inspector.getByRole('button', { name: 'Hide details', exact: true }).first()).toBeVisible()

        const shareSection = page.getByRole('region', {
            name: 'QR Mobile Handoff & Guest Drop Links',
        })
        const handoffPromise = page.waitForResponse(
            (response) =>
                response.url().includes('/ocr/handoff') &&
                response.request().method() === 'POST',
        )
        await shareSection.getByRole('button', { name: 'Create mobile handoff link', exact: true }).click()
        const handoffResponse = await handoffPromise
        expect(handoffResponse.status()).toBe(201)
        await expect(
            shareSection.getByRole('textbox', { name: 'Signed URL (copy to open on mobile)', exact: true }),
        ).toBeVisible()

        await shareSection.getByRole('button', { name: 'Try Live Camera Capture', exact: true }).click()
        const cameraSection = page.getByRole('region', { name: 'Camera capture' })
        await expect(cameraSection).toBeVisible()
        await expect(cameraSection.getByRole('alert')).toBeVisible()
    }

    async function seedBatchForFourEyesAudit(page: Page): Promise<string> {
        const seedPromise = page.waitForResponse(
            (response) =>
                response.url().includes('/demo/batches/seed-sample') &&
                response.request().method() === 'POST',
        )
        await page.getByRole('button', { name: 'Create sample batch (3 docs)', exact: true }).first().click()
        const seedResponse = await seedPromise
        expect(seedResponse.status()).toBe(201)
        const payload = (await seedResponse.json()) as { batch_id?: string }
        const batchId = typeof payload.batch_id === 'string' ? payload.batch_id : ''
        expect(batchId).not.toBe('')
        await page.waitForLoadState('networkidle')
        await expect(page.getByRole('region', { name: 'Four-Eyes Dual Approval' })).toBeVisible()
        return batchId
    }

    for (const scheme of ['light', 'dark'] as const) {
        test(`/playground v2.0 inspector, share link card, and camera fallback have 0 critical/serious/moderate violations in ${scheme} mode`, async ({ page }) => {
            await page.emulateMedia({ colorScheme: scheme })
            await page.goto('/playground')
            await page.waitForLoadState('networkidle')
            await expect(page.getByRole('heading', { level: 1 })).toBeVisible()

            if (scheme === 'dark') {
                await ensureDarkMode(page)
            }

            await expandPlaygroundV20Panels(page)
            await assertNoBlockingViolations(
                page,
                `/playground v2.0 expanded panels (${scheme})`,
            )
        })

        test(`/batch with Four-Eyes Dual Approval panel active has 0 critical/serious/moderate violations in ${scheme} mode`, async ({ page }) => {
            await page.emulateMedia({ colorScheme: scheme })
            await page.goto('/batch')
            await page.waitForLoadState('networkidle')
            await expect(page.getByRole('heading', { level: 1 })).toBeVisible()

            if (scheme === 'dark') {
                await ensureDarkMode(page)
            }

            const batchId = await seedBatchForFourEyesAudit(page)
            try {
                await assertNoBlockingViolations(
                    page,
                    `/batch Four-Eyes Dual Approval active (${scheme})`,
                )
            } finally {
                await deleteBatchWithCsrf(page, batchId)
            }
        })

        test(`/quick-scan with extended export controls and handoff card has 0 critical/serious/moderate violations in ${scheme} mode`, async ({ page }) => {
            await page.emulateMedia({ colorScheme: scheme })
            await page.goto('/quick-scan')
            await page.waitForLoadState('networkidle')
            await expect(page.getByRole('heading', { level: 1 })).toBeVisible()

            if (scheme === 'dark') {
                await ensureDarkMode(page)
            }

            await expect(page.getByRole('heading', { name: 'All export formats (14)', exact: true })).toBeVisible()
            const handoffPromise = page.waitForResponse(
                (response) =>
                    response.url().includes('/ocr/handoff') &&
                    response.request().method() === 'POST',
            )
            await page.getByRole('button', { name: 'Scan from mobile', exact: true }).click()
            const handoffResponse = await handoffPromise
            expect(handoffResponse.status()).toBe(201)
            await expect(
                page.getByRole('textbox', { name: 'Signed mobile handoff URL', exact: true }),
            ).toBeVisible()

            await assertNoBlockingViolations(
                page,
                `/quick-scan v2.0 extended exports & handoff (${scheme})`,
            )
        })

        test(`/importer with Read Aloud controls has 0 critical/serious/moderate violations in ${scheme} mode`, async ({ page }) => {
            await page.emulateMedia({ colorScheme: scheme })
            await page.goto('/importer')
            await page.waitForLoadState('networkidle')
            await expect(page.getByRole('heading', { level: 1 })).toBeVisible()

            if (scheme === 'dark') {
                await ensureDarkMode(page)
            }

            await expect(
                page.getByRole('region', { name: 'Voice read-aloud proofreading' }),
            ).toBeVisible()
            await assertNoBlockingViolations(
                page,
                `/importer v2.0 Read Aloud controls (${scheme})`,
            )
        })
    }
})
