import AxeBuilder from '@axe-core/playwright'
import { expect, test } from '@playwright/test'
import type { Page } from '@playwright/test'

const WCAG_TAGS = ['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa'] as const

const ROUTES: ReadonlyArray<{ path: string; label: string }> = [
    { path: '/quick-scan', label: 'Quick scan' },
    { path: '/vault', label: 'Vault' },
    { path: '/importer', label: 'Importer' },
    { path: '/records', label: 'Records' },
    { path: '/audit-logs', label: 'Audit logs' },
]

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
        `WCAG 2.1 AA critical/serious violations on ${contextLabel}:\n${JSON.stringify(summary, null, 2)}`,
    ).toEqual([])
}

test.describe('Accessibility (axe-core WCAG 2.1 AA)', () => {
    for (const route of ROUTES) {
        test(`${route.label} (${route.path}) has 0 critical/serious violations in light mode`, async ({ page }) => {
            await page.emulateMedia({ colorScheme: 'light' })
            await page.goto(route.path)
            await page.waitForLoadState('networkidle')
            await expect(page.getByRole('heading', { level: 1 })).toBeVisible()

            await assertNoCriticalOrSeriousViolations(page, `${route.path} (light)`)
        })
    }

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
        const capsPromise = page.waitForResponse(
            (response) =>
                response.url().includes('/ocr/capabilities') &&
                response.request().method() === 'GET',
        )
        await page.getByLabel('AI provider').selectOption('fake')
        await settingsPromise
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

            // Ensure dark class is active (toggle button if local state stayed light)
            const hasDarkClass = await page.evaluate(() =>
                document.documentElement.classList.contains('dark'),
            )
            if (!hasDarkClass) {
                await page.getByRole('button', { name: /Switch to dark theme/i }).click()
            }
            await expect(page.locator('html')).toHaveClass(/\bdark\b/)

            await assertNoCriticalOrSeriousViolations(page, `${route.path} (dark)`)
        })
    }
})
