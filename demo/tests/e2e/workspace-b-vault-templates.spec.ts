import { expect, test } from '@playwright/test'

test.describe('Workspace B — Vault & templates', () => {
    test('auto-applies seeded utility-bill template offline on 05-utility-bill-pii, generates redacted preview, and loads template builder cleanly', async ({ page }) => {
        await page.goto('/vault')
        await expect(page.getByRole('heading', { name: /Vault & templates/i, level: 1 })).toBeVisible()
        await expect(page.getByText('Example Utility Statement')).toBeVisible()

        // Load 05-utility-bill-pii sample
        const scanResponsePromise = page.waitForResponse(
            (response) =>
                response.url().includes('/ocr/scans') &&
                response.request().method() === 'POST',
        )
        await page.getByRole('button', { name: /Utility Bill \(Synthetic PII\)/i }).click()
        const scanResponse = await scanResponsePromise
        expect(scanResponse.status()).toBe(200)

        // Verify seeded utility-bill template auto-applied offline with Local Server badge
        const matchBanner = page.getByRole('region', { name: 'Template match status' })
        await expect(matchBanner).toBeVisible()
        await expect(matchBanner).toHaveAttribute('data-decision', 'auto_applied')
        await expect(matchBanner).toContainText('Template auto-applied: Example Utility Statement')
        await expect(matchBanner).toContainText('Local Server')

        // Generate redacted preview and verify masked output image renders
        const generateRedactionBtn = page.getByRole('button', {
            name: 'Generate redacted preview',
        })
        await expect(generateRedactionBtn).toBeEnabled()

        const redactResponsePromise = page.waitForResponse(
            (response) =>
                response.url().includes('/redact') &&
                response.request().method() === 'POST',
        )
        await generateRedactionBtn.click()
        const redactResponse = await redactResponsePromise
        expect(redactResponse.status()).toBe(200)

        const redactedImg = page.getByRole('img', {
            name: 'Redacted document preview with sensitive regions covered',
        })
        await expect(redactedImg).toBeVisible()
        await expect(
            page.getByText(/Redacted copy verified|Preview ready/i),
        ).toBeVisible()

        // Verify template builder UI loads cleanly with seeded utility-bill zones
        const utilityCard = page
            .getByRole('listitem')
            .filter({ hasText: 'Example Utility Statement' })
        await utilityCard.getByRole('button', { name: 'Edit in builder' }).click()

        const builder = page.locator('section[aria-label="Template builder"]')
        await expect(builder).toBeVisible()
        await expect(builder.getByLabel('Template name')).toHaveValue('Example Utility Statement')
        await expect(builder.getByLabel('Slug')).toHaveValue('utility-bill')
        await expect(
            builder.getByRole('group', { name: 'Zone drawing tool' }),
        ).toBeVisible()
        await expect(builder.getByRole('heading', { name: /Zones \(\d+\)/ })).toBeVisible()
        await expect(builder.getByRole('button', { name: 'anchor zone: Utility Header' })).toBeVisible()
        await expect(builder.getByRole('button', { name: 'Utility Header anchor' })).toBeVisible()
    })
})
