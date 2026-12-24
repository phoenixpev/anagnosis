import { expect, test } from '@playwright/test'
import type { Page } from '@playwright/test'

interface RuntimeGuards {
    allowExpected403: () => void
    disallowExpected403: () => void
    assertClean: () => void
}

function attachRuntimeGuards(page: Page, baseOrigin: string): RuntimeGuards {
    const consoleErrors: string[] = []
    const pageErrors: string[] = []
    const externalRequests: string[] = []
    let expect403 = false

    page.on('console', (message) => {
        if (message.type() !== 'error') {
            return
        }
        const text = message.text()
        if (
            expect403 &&
            /403|Forbidden/i.test(text) &&
            /Failed to load resource/i.test(text)
        ) {
            return
        }
        consoleErrors.push(text)
    })

    page.on('pageerror', (error) => {
        pageErrors.push(error.message)
    })

    page.on('request', (request) => {
        const url = request.url()
        if (
            url.startsWith('data:') ||
            url.startsWith('blob:') ||
            url.startsWith('about:')
        ) {
            return
        }
        try {
            const origin = new URL(url).origin
            if (origin !== baseOrigin) {
                externalRequests.push(url)
            }
        } catch {
            externalRequests.push(url)
        }
    })

    return {
        allowExpected403: () => {
            expect403 = true
        },
        disallowExpected403: () => {
            expect403 = false
        },
        assertClean: () => {
            expect(consoleErrors, `Unexpected console errors:\n${consoleErrors.join('\n')}`).toEqual([])
            expect(pageErrors, `Unexpected page errors:\n${pageErrors.join('\n')}`).toEqual([])
            expect(externalRequests, `Unexpected external network requests:\n${externalRequests.join('\n')}`).toEqual([])
        },
    }
}

async function readXsrfToken(page: Page): Promise<string | null> {
    const cookies = await page.context().cookies()
    const match = cookies.find((cookie) => cookie.name === 'XSRF-TOKEN')
    if (!match) {
        return null
    }
    try {
        return decodeURIComponent(match.value)
    } catch {
        return match.value
    }
}

async function cleanupBatch(page: Page, batchId: string): Promise<void> {
    const xsrf = await readXsrfToken(page)
    const headers: Record<string, string> = {
        Accept: 'application/json',
        'X-Requested-With': 'XMLHttpRequest',
    }
    if (xsrf !== null) {
        headers['X-XSRF-TOKEN'] = xsrf
    }
    await page.request.delete(`/ocr/batches/${encodeURIComponent(batchId)}`, { headers })
}

async function switchDemoReviewerViaApi(page: Page, email: string): Promise<void> {
    const xsrf = await readXsrfToken(page)
    const headers: Record<string, string> = {
        Accept: 'application/json',
        'Content-Type': 'application/json',
        'X-Requested-With': 'XMLHttpRequest',
    }
    if (xsrf !== null) {
        headers['X-XSRF-TOKEN'] = xsrf
    }
    await page.request.post('/batch/switch-reviewer', {
        headers,
        data: { email },
    })
}

const EXPECTED_V10_FORMAT_VALUES = ['txt', 'md', 'json', 'csv', 'tsv', 'pdf'] as const
const EXPECTED_V20_FORMAT_VALUES = [
    'xlsx',
    'vcf',
    'ics',
    'pdfa',
    'hocr',
    'alto',
    'page_xml',
    'audit_pdf',
] as const

test.describe('v2.0 Ecosystem Workflows', () => {
    test('Playground (Workspace D) switches live OcrTarget schema, updates Pipeline Inspector dynamically, generates signed handoff/drop links, and opens camera fallback safely', async ({ page, baseURL }) => {
        const guards = attachRuntimeGuards(page, new URL(baseURL ?? 'http://127.0.0.1:8000').origin)

        await page.goto('/playground')
        await page.waitForLoadState('networkidle')
        await expect(
            page.getByRole('heading', { name: 'Playground & pipeline inspector', level: 1 }),
        ).toBeVisible()

        // 1. Live OcrTarget Playground renders targets and switches schema cleanly.
        const targetSection = page.getByRole('region', { name: 'Live OcrTarget Playground' })
        await expect(targetSection).toBeVisible()

        const invoiceTargetBtn = targetSection.getByRole('button', { name: 'invoice', exact: true })
        const contactTargetBtn = targetSection.getByRole('button', { name: 'contact_quick_fill', exact: true })
        await expect(invoiceTargetBtn).toHaveAttribute('aria-pressed', 'true')
        await expect(targetSection.getByRole('table')).toContainText('invoice_number')

        await contactTargetBtn.click()
        await expect(contactTargetBtn).toHaveAttribute('aria-pressed', 'true')
        await expect(targetSection.getByRole('table')).toContainText('tax_ref')

        // 2. <OcrPipelineInspector/> renders initial 6-stage trace and updates after Analyze match.
        const inspectorSection = page.getByRole('region', { name: 'Pipeline Inspector' })
        await expect(inspectorSection).toBeVisible()
        await expect(inspectorSection).toContainText('Layout segmentation')

        await page.getByLabel('Sample document').selectOption('10-acme-invoice-2-tilted')
        const debugPromise = page.waitForResponse(
            (response) =>
                response.url().includes('/demo/playground/debug-match') &&
                response.request().method() === 'POST',
        )
        await page.getByRole('button', { name: 'Analyze match', exact: true }).click()
        const debugResponse = await debugPromise
        expect(debugResponse.status()).toBe(200)

        await expect(inspectorSection).toContainText('Template matching')
        await expect(inspectorSection).not.toContainText('Layout segmentation')

        const inspectorToggle = page.getByRole('checkbox', {
            name: 'Show Pipeline Debug Inspector',
            exact: true,
        })
        await inspectorToggle.uncheck()
        await expect(inspectorSection).toHaveCount(0)
        await expect(page.getByText(/Debug inspector is hidden by default/i)).toBeVisible()

        await inspectorToggle.check()
        await expect(inspectorSection).toBeVisible()

        // 3. QR Mobile Handoff & Guest Drop-Link generator.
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

        const handoffInput = shareSection.getByRole('textbox', {
            name: 'Signed URL (copy to open on mobile)',
            exact: true,
        })
        await expect(handoffInput).toBeVisible()
        await expect(handoffInput).toHaveValue(/\/handoff\/.*signature=/)
        await expect(shareSection.getByRole('button', { name: 'Copy signed URL', exact: true })).toBeVisible()
        await expect(shareSection).toContainText('1 / 1')

        const dropLinkPromise = page.waitForResponse(
            (response) =>
                response.url().includes('/ocr/drop-links') &&
                response.request().method() === 'POST',
        )
        await shareSection.getByRole('button', { name: 'Create guest drop link', exact: true }).click()
        const dropLinkResponse = await dropLinkPromise
        expect(dropLinkResponse.status()).toBe(201)

        await expect(handoffInput).toHaveValue(/\/drop\/.*signature=/)
        await expect(shareSection).toContainText('5 / 5')
        await expect(shareSection).toContainText('Guest Drop Link')

        // 4. Collapsible Live Camera Capture opens cleanly with fallback UI on headless Chromium.
        const cameraToggle = shareSection.getByRole('button', {
            name: /Live Camera Capture/i,
        })
        await cameraToggle.click()
        await expect(cameraToggle).toHaveAttribute('aria-expanded', 'true')

        const cameraSection = page.getByRole('region', { name: 'Camera capture' })
        await expect(cameraSection).toBeVisible()
        await expect(cameraSection.getByRole('alert')).toContainText(
            /Live camera is unavailable|Camera permission was denied/i,
        )
        await expect(cameraSection.getByRole('button', { name: 'Upload photo', exact: true })).toBeVisible()

        await cameraSection.getByRole('button', { name: 'Cancel', exact: true }).click()
        await expect(cameraSection).toHaveCount(0)
        await expect(cameraToggle).toHaveAttribute('aria-expanded', 'false')

        guards.assertClean()
    })

    test('Batch Four-Eyes Dual Approval blocks self-approval with 403 and commits after switching to second demo reviewer', async ({ page, baseURL }) => {
        const guards = attachRuntimeGuards(page, new URL(baseURL ?? 'http://127.0.0.1:8000').origin)
        let createdBatchId: string | null = null

        await page.goto('/batch')
        await page.waitForLoadState('networkidle')

        try {
            const seedPromise = page.waitForResponse(
                (response) =>
                    response.url().includes('/demo/batches/seed-sample') &&
                    response.request().method() === 'POST',
            )
            await page.getByRole('button', { name: 'Create sample batch (3 docs)', exact: true }).first().click()
            const seedResponse = await seedPromise
            expect(seedResponse.status()).toBe(201)

            const seedPayload = (await seedResponse.json()) as { batch_id?: string }
            createdBatchId = typeof seedPayload.batch_id === 'string' ? seedPayload.batch_id : null
            expect(createdBatchId).not.toBeNull()

            await page.waitForLoadState('networkidle')

            const fourEyes = page.getByRole('region', { name: 'Four-Eyes Dual Approval' })
            await expect(fourEyes).toBeVisible()
            await expect(fourEyes).toContainText('Needs review')

            // 1. Request approval as first reviewer.
            const requestApprovalPromise = page.waitForResponse(
                (response) =>
                    response.url().includes('/ocr/extractions/') &&
                    response.url().endsWith('/request-approval') &&
                    response.request().method() === 'POST',
            )
            await fourEyes.getByRole('button', { name: 'Request approval', exact: true }).click()
            const requestApprovalResponse = await requestApprovalPromise
            expect(requestApprovalResponse.status()).toBe(200)
            await expect(fourEyes).toContainText('Pending approval')

            // 2. Attempt self-approval -> 403 alert with explicit self-approval text.
            guards.allowExpected403()
            const selfApprovePromise = page.waitForResponse(
                (response) =>
                    response.url().includes('/ocr/extractions/') &&
                    response.url().endsWith('/four-eyes/approve') &&
                    response.request().method() === 'POST',
            )
            await fourEyes.getByRole('button', { name: 'Approve (four-eyes)', exact: true }).click()
            const selfApproveResponse = await selfApprovePromise
            expect(selfApproveResponse.status()).toBe(403)

            const alert = fourEyes.getByRole('alert')
            await expect(alert).toBeVisible()
            await expect(alert).toContainText(/Four-eyes self-approval blocked \(HTTP 403\)/i)
            await expect(alert).toContainText(/Self-approval is forbidden under four-eyes dual control/i)
            guards.disallowExpected403()

            // 3. Switch to second demo reviewer account via reviewer switcher.
            const reviewerSelect = fourEyes.getByLabel('Demo reviewer', { exact: true })
            const secondOptionValue = await reviewerSelect.locator('option').evaluateAll((options) => {
                const match = options.find((opt) =>
                    (opt.textContent ?? '').includes('reviewer@anagnosis.test'),
                )
                return match instanceof HTMLOptionElement ? match.value : ''
            })
            expect(secondOptionValue).not.toBe('')

            await reviewerSelect.selectOption(secondOptionValue)
            const switchPromise = page.waitForResponse(
                (response) =>
                    response.url().includes('/batch/switch-reviewer') &&
                    response.request().method() === 'POST',
            )
            await fourEyes.getByRole('button', { name: 'Switch reviewer', exact: true }).click()
            await switchPromise
            await page.waitForLoadState('networkidle')

            await expect(fourEyes.getByRole('status')).toContainText(/Switched active reviewer/i)

            // 4. Approve via four-eyes as the second reviewer -> Committed status badge.
            const secondApprovePromise = page.waitForResponse(
                (response) =>
                    response.url().includes('/ocr/extractions/') &&
                    response.url().endsWith('/four-eyes/approve') &&
                    response.request().method() === 'POST',
            )
            await fourEyes.getByRole('button', { name: 'Approve (four-eyes)', exact: true }).click()
            const secondApproveResponse = await secondApprovePromise
            expect(secondApproveResponse.status()).toBe(200)

            await expect(fourEyes).toContainText('Committed')
            await expect(fourEyes.getByRole('button', { name: 'Approve (four-eyes)', exact: true })).toBeDisabled()
        } finally {
            await switchDemoReviewerViaApi(page, 'demo@anagnosis.test')
            if (createdBatchId !== null) {
                await cleanupBatch(page, createdBatchId)
            }
        }

        guards.assertClean()
    })

    test('QuickScan v2.0 exposes 14 export formats, zero-server-image toggle, handoff generator, and hides compare for single sandbox AI provider', async ({ page, baseURL }) => {
        const guards = attachRuntimeGuards(page, new URL(baseURL ?? 'http://127.0.0.1:8000').origin)

        const initialCapsPromise = page.waitForResponse(
            (response) =>
                response.url().includes('/ocr/capabilities') &&
                response.request().method() === 'GET',
        )
        await page.goto('/quick-scan')
        await initialCapsPromise

        // 1. Extended 14-format export options visible.
        await expect(page.getByRole('heading', { name: 'All export formats (14)', exact: true })).toBeVisible()
        const exportSelect = page.getByLabel('Export format', { exact: true })
        await expect(exportSelect.locator('option')).toHaveCount(14)
        await expect(exportSelect.locator('optgroup[label="Standard (v1.0)"] option')).toHaveCount(
            EXPECTED_V10_FORMAT_VALUES.length,
        )
        await expect(exportSelect.locator('optgroup[label="Extended (v2.0)"] option')).toHaveCount(
            EXPECTED_V20_FORMAT_VALUES.length,
        )
        const optionValues = await exportSelect.locator('option').evaluateAll((options) =>
            options.map((option) => (option instanceof HTMLOptionElement ? option.value : '')),
        )
        for (const formatValue of [...EXPECTED_V10_FORMAT_VALUES, ...EXPECTED_V20_FORMAT_VALUES]) {
            expect(optionValues).toContain(formatValue)
        }
        await expect(
            page.getByRole('list', { name: 'Available export formats' }).getByRole('button'),
        ).toHaveCount(14)

        // 2. <OcrDropzone/> zero-server-image toggle & create-handoff button.
        const zeroImageCheckbox = page.getByRole('checkbox', {
            name: 'Zero-server-image mode',
            exact: true,
        })
        await expect(zeroImageCheckbox).toBeVisible()
        await expect(zeroImageCheckbox).not.toBeChecked()
        await zeroImageCheckbox.check()
        await expect(zeroImageCheckbox).toBeChecked()
        await zeroImageCheckbox.uncheck()
        await expect(zeroImageCheckbox).not.toBeChecked()

        const handoffPromise = page.waitForResponse(
            (response) =>
                response.url().includes('/ocr/handoff') &&
                response.request().method() === 'POST',
        )
        await page.getByRole('button', { name: 'Scan from mobile', exact: true }).click()
        const handoffResponse = await handoffPromise
        expect(handoffResponse.status()).toBe(201)

        const handoffInput = page.getByRole('textbox', {
            name: 'Signed mobile handoff URL',
            exact: true,
        })
        await expect(handoffInput).toBeVisible()
        await expect(handoffInput).toHaveValue(/\/handoff\/.*signature=/)
        await expect(page.getByRole('button', { name: 'Copy handoff URL', exact: true })).toBeVisible()

        // 3. Enable fake sandbox AI and verify single-provider compare stays hidden with no object coercion bugs.
        const settingsPromise = page.waitForResponse(
            (response) =>
                response.url().includes('/demo/settings') &&
                response.request().method() === 'POST',
        )
        await page.getByLabel('AI provider', { exact: true }).selectOption('fake')
        await settingsPromise

        // Register after settings POST resolves to avoid single-threaded php artisan serve race.
        const capsPromise = page.waitForResponse(
            (response) =>
                response.url().includes('/ocr/capabilities') &&
                response.request().method() === 'GET',
        )
        const capsResponse = await capsPromise
        expect(capsResponse.status()).toBe(200)
        const capsPayload = (await capsResponse.json()) as {
            ai?: { enabled?: boolean; providers?: unknown[] }
        }
        expect(capsPayload.ai?.enabled).toBe(true)
        expect(capsPayload.ai?.providers).toEqual(['fake'])

        const aiPanel = page.getByRole('region', { name: 'AI assistance panel' })
        await expect(aiPanel).toBeVisible()
        await expect(aiPanel).not.toContainText('[object Object]')
        await expect(aiPanel.getByRole('checkbox', { name: /\[object Object\]/i })).toHaveCount(0)

        // Compare providers requires >= 2 configured providers (OcrAiAssistPanel showCompareTrigger).
        await expect(
            aiPanel.getByRole('button', { name: 'Compare providers', exact: true }),
        ).toHaveCount(0)
        await expect(
            aiPanel.getByRole('region', { name: 'Compare providers' }),
        ).toHaveCount(0)

        // Reset AI provider back to disabled.
        const resetSettingsPromise = page.waitForResponse(
            (response) =>
                response.url().includes('/demo/settings') &&
                response.request().method() === 'POST',
        )
        await page.getByLabel('AI provider', { exact: true }).selectOption('')
        await resetSettingsPromise
        await page.waitForLoadState('networkidle')

        guards.assertClean()
    })

    test('Importer v2.0 exposes 14 export formats and renders Voice Read Aloud region cleanly', async ({ page, baseURL }) => {
        const guards = attachRuntimeGuards(page, new URL(baseURL ?? 'http://127.0.0.1:8000').origin)

        await page.goto('/importer')
        await page.waitForLoadState('networkidle')
        await expect(
            page.getByRole('heading', { name: 'Structured model importer', level: 1 }),
        ).toBeVisible()

        // 1. Extended 14-format export options visible.
        await expect(page.getByRole('heading', { name: 'All export formats (14)', exact: true })).toBeVisible()
        const exportSelect = page.getByLabel('Export format', { exact: true })
        await expect(exportSelect.locator('option')).toHaveCount(14)
        await expect(exportSelect.locator('optgroup[label="Standard (v1.0)"] option')).toHaveCount(
            EXPECTED_V10_FORMAT_VALUES.length,
        )
        await expect(exportSelect.locator('optgroup[label="Extended (v2.0)"] option')).toHaveCount(
            EXPECTED_V20_FORMAT_VALUES.length,
        )

        // 2. Voice Read Aloud section renders either graceful unsupported notice or active controls.
        const voiceRegion = page.getByRole('region', { name: 'Voice read-aloud proofreading' })
        await expect(voiceRegion).toBeVisible()

        const unsupportedNotice = voiceRegion.getByText('Voice read-aloud is unavailable in this browser.', {
            exact: true,
        })
        const isUnsupported = (await unsupportedNotice.count()) > 0

        if (isUnsupported) {
            await expect(unsupportedNotice).toBeVisible()
        } else {
            await expect(voiceRegion.getByRole('button', { name: 'Play', exact: true })).toBeVisible()
            await expect(voiceRegion.getByRole('button', { name: 'Pause', exact: true })).toBeVisible()
            await expect(voiceRegion.getByRole('button', { name: 'Stop', exact: true })).toBeVisible()
            const rateSelect = voiceRegion.getByLabel('Rate', { exact: true })
            await expect(rateSelect).toBeVisible()
            await rateSelect.selectOption('1.25')
            await expect(rateSelect).toHaveValue('1.25')

            const scanPromise = page.waitForResponse(
                (response) =>
                    response.url().includes('/ocr/scans') &&
                    response.request().method() === 'POST',
            )
            await page.getByRole('button', { name: /Acme Supplies Invoice #INV-2026-001/i }).click()
            const scanResponse = await scanPromise
            expect(scanResponse.status()).toBe(200)
            await expect(voiceRegion.getByRole('button', { name: 'Play', exact: true })).toBeEnabled()
        }

        guards.assertClean()
    })

    test('GET /manifest.webmanifest returns 200 valid JSON with share_target pointing to /quick-scan', async ({ page, baseURL }) => {
        const guards = attachRuntimeGuards(page, new URL(baseURL ?? 'http://127.0.0.1:8000').origin)

        const response = await page.request.get('/manifest.webmanifest')
        expect(response.status()).toBe(200)

        const rawText = await response.text()
        const manifest = JSON.parse(rawText) as {
            start_url?: string
            display?: string
            share_target?: {
                action?: string
                method?: string
                enctype?: string
                params?: {
                    files?: Array<{ name?: string; accept?: string[] }>
                }
            }
        }

        expect(manifest.start_url).toBe('/')
        expect(manifest.display).toBe('standalone')
        expect(manifest.share_target?.action).toBe('/quick-scan')
        expect(manifest.share_target?.method).toBe('POST')
        expect(manifest.share_target?.enctype).toBe('multipart/form-data')
        expect(manifest.share_target?.params?.files?.[0]?.name).toBe('files')
        expect(manifest.share_target?.params?.files?.[0]?.accept).toContain('image/*')
        expect(manifest.share_target?.params?.files?.[0]?.accept).toContain('application/pdf')

        guards.assertClean()
    })
})
