import AxeBuilder from '@axe-core/playwright'
import { expect, test } from '@playwright/test'
import type { Page } from '@playwright/test'

const WCAG_TAGS = ['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa'] as const

const ROUTES: ReadonlyArray<{ path: string; label: string }> = [
    { path: '/quick-scan', label: 'Quick scan' },
    { path: '/vault', label: 'Vault' },
    { path: '/importer', label: 'Importer' },
    { path: '/records', label: 'Records' },
    { path: '/audit-logs', label: 'Audit logs' },
]

async function ensureDarkMode(page: Page): Promise<void> {
    const hasDarkClass = await page.evaluate(() =>
        document.documentElement.classList.contains('dark'),
    )
    if (!hasDarkClass) {
        await page.getByRole('button', { name: /Switch to dark theme/i }).click()
    }
    await expect(page.locator('html')).toHaveClass(/\bdark\b/)
}

async function assertNoCriticalOrSeriousViolations(page: Page, contextLabel: string): Promise<void> {
    const results = await new AxeBuilder({ page })
        .withTags([...WCAG_TAGS])
        .analyze()

    const blocking = results.violations.filter(
        (violation) => violation.impact === 'critical' || violation.impact === 'serious',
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
        `WCAG 2.2 AA critical/serious violations on ${contextLabel}:\n${JSON.stringify(summary, null, 2)}`,
    ).toEqual([])
}

test.describe('Accessibility (axe-core WCAG 2.2 AA)', () => {
    for (const route of ROUTES) {
        test(`${route.label} (${route.path}) has 0 critical/serious violations in light mode`, async ({ page }) => {
            await page.emulateMedia({ colorScheme: 'light' })
            await page.goto(route.path)
            await page.waitForLoadState('networkidle')
            await expect(page.getByRole('heading', { level: 1 })).toBeVisible()

            await assertNoCriticalOrSeriousViolations(page, `${route.path} (light)`)
        })
    }

    test('Quick scan Word sync tab has 0 critical/serious violations', async ({ page }) => {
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

        await assertNoCriticalOrSeriousViolations(page, 'Quick scan Word sync tab (light)')
    })

    test('Vault import JSON pack panel has 0 critical/serious violations', async ({ page }) => {
        await page.emulateMedia({ colorScheme: 'light' })
        await page.goto('/vault')
        await page.waitForLoadState('networkidle')

        await page.getByRole('button', { name: 'Import JSON pack', exact: true }).click()
        await expect(page.getByLabel(/Import portable Template Pack/i)).toBeVisible()

        await assertNoCriticalOrSeriousViolations(page, 'Vault import JSON pack panel (light)')
    })

    test('Records detail drawer has 0 critical/serious violations', async ({ page }) => {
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
        await assertNoCriticalOrSeriousViolations(page, 'Records detail drawer (light)')
    })

    test('GuidedTour modal has 0 critical/serious violations', async ({ page }) => {
        await page.emulateMedia({ colorScheme: 'light' })
        await page.goto('/quick-scan')
        await page.waitForLoadState('networkidle')

        await page.getByRole('button', { name: 'Guided tour' }).click()
        await expect(page.getByRole('dialog', { name: 'Local-first OCR' })).toBeVisible()

        await assertNoCriticalOrSeriousViolations(page, 'GuidedTour modal (light)')
    })

    test('OcrQuickFillButton dialog has 0 critical/serious violations', async ({ page }) => {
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
        await assertNoCriticalOrSeriousViolations(page, 'OcrQuickFillButton dialog (light)')
    })

    test('mobile navigation drawer has 0 critical/serious violations', async ({ page }) => {
        await page.setViewportSize({ width: 390, height: 844 })
        await page.emulateMedia({ colorScheme: 'light' })
        await page.goto('/quick-scan')
        await page.waitForLoadState('networkidle')

        await page.getByRole('button', { name: 'Open workspace navigation' }).click()
        await expect(page.getByRole('dialog', { name: 'Workspace navigation' })).toBeVisible()

        await assertNoCriticalOrSeriousViolations(page, 'Mobile navigation drawer (light)')
    })

    test('open <OcrAiConsentModal> has 0 critical/serious violations', async ({ page }) => {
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
        await aiPanel.getByLabel('Prompt').fill('Check statement summary.')
        await aiPanel.getByRole('button', { name: 'Run prompt' }).click()

        const dialog = page.getByRole('dialog', { name: /External AI Processing Consent/i })
        await expect(dialog).toBeVisible()

        await assertNoCriticalOrSeriousViolations(page, 'open <OcrAiConsentModal> (light)')
    })

    for (const route of ROUTES) {
        test(`${route.label} (${route.path}) has 0 critical/serious violations in dark mode`, async ({ page }) => {
            await page.emulateMedia({ colorScheme: 'dark' })
            await page.goto(route.path)
            await page.waitForLoadState('networkidle')
            await expect(page.getByRole('heading', { level: 1 })).toBeVisible()

            await ensureDarkMode(page)

            await assertNoCriticalOrSeriousViolations(page, `${route.path} (dark)`)
        })
    }

    test('expanded <OcrTemplateMatchBanner> has 0 critical/serious violations in dark mode', async ({ page }) => {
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

        await assertNoCriticalOrSeriousViolations(page, 'expanded <OcrTemplateMatchBanner> (dark)')
    })
})
