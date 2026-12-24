import { readFileSync } from 'node:fs'
import { posix, resolve } from 'node:path'
import { fileURLToPath } from 'node:url'
import tailwindcss from '@tailwindcss/vite'
import vue from '@vitejs/plugin-vue'
import dts from 'unplugin-dts/vite'
import { defineConfig, type Plugin } from 'vite'

const rootDir = fileURLToPath(new URL('.', import.meta.url))
const ocrCssPath = resolve(rootDir, 'resources/css/ocr.css')

function emitPackageCss(): Plugin {
    return {
        name: 'anagnosis-emit-ocr-css',
        apply: 'build',
        generateBundle: {
            order: 'post',
            handler(_options, bundle) {
                const rawTokensCss = readFileSync(ocrCssPath, 'utf8')
                const tokensCss = rawTokensCss.replace(/^\s*@source\s+[^;]+;\s*/gm, '')
                const componentAsset = bundle['components.css']
                let componentCss = ''

                if (componentAsset && componentAsset.type === 'asset') {
                    componentCss =
                        typeof componentAsset.source === 'string'
                            ? componentAsset.source
                            : new TextDecoder().decode(componentAsset.source)
                    delete bundle['components.css']
                }

                const mergedCss = componentCss
                    ? `${tokensCss.trimEnd()}\n\n${componentCss.trimStart()}`
                    : tokensCss

                this.emitFile({
                    type: 'asset',
                    fileName: 'ocr.css',
                    source: mergedCss,
                })
            },
        },
    }
}

const WORKER_URL_SENTINEL = '__ANAGNOSIS_TESSERACT_WORKER_URL__'
const WORKER_ENTRY_FILE = 'workers/tesseract.js'
const WORKER_SOURCE_URL_RE =
    /new\s+URL\(\s*(['"])\.\.\/workers\/tesseract\.worker\.ts\1\s*,\s*import\.meta\.url\s*\)/g

function preserveRelativeWorkerEntry(): Plugin {
    return {
        name: 'anagnosis-preserve-relative-worker-entry',
        apply: 'build',
        enforce: 'pre',
        transform(code, id) {
            const normalizedId = (id.split('?', 1)[0] ?? '').replaceAll('\\', '/')
            if (!normalizedId.endsWith('/resources/js/composables/useOcr.ts')) {
                return null
            }

            const nextCode = code.replace(
                WORKER_SOURCE_URL_RE,
                `new URL(${WORKER_URL_SENTINEL}, import.meta.url)`,
            )
            if (nextCode === code) {
                return null
            }

            return {
                code: nextCode,
                map: { mappings: '' },
            }
        },
        renderChunk: {
            order: 'post',
            handler(code, chunk) {
                if (!code.includes(WORKER_URL_SENTINEL)) {
                    return null
                }

                const rawRelative = posix.relative(posix.dirname(chunk.fileName), WORKER_ENTRY_FILE)
                const workerSpecifier = rawRelative.startsWith('.') ? rawRelative : `./${rawRelative}`

                return {
                    code: code.replaceAll(WORKER_URL_SENTINEL, JSON.stringify(workerSpecifier)),
                    map: { mappings: '' },
                }
            },
        },
    }
}

const PDF_WORKER_SPECIFIER = 'pdfjs-dist/build/pdf.worker.min.mjs'
const PDF_WORKER_URL_SENTINEL = '__ANAGNOSIS_PDF_WORKER_URL__'
const PDF_WORKER_SOURCE_URL_RE =
    /new\s+URL\(\s*(['"])pdfjs-dist\/build\/pdf\.worker\.min\.mjs\1\s*,\s*import\.meta\.url\s*\)/g
const PDF_WORKER_DYNAMIC_IMPORT_RE = /\bimport\(\s*PDF_WORKER_SPECIFIER\s*\)/g

// Keep pdf.worker.min.mjs external in dist/ instead of letting Vite lib mode inline it or leave an unanalyzable import.
function preserveExternalPdfWorker(): Plugin {
    return {
        name: 'anagnosis-preserve-external-pdf-worker',
        apply: 'build',
        enforce: 'pre',
        transform(code, id) {
            const normalizedId = (id.split('?', 1)[0] ?? '').replaceAll('\\', '/')
            if (!normalizedId.endsWith('/resources/js/utils/pdfPreview.ts')) {
                return null
            }

            const nextCode = code
                .replace(PDF_WORKER_SOURCE_URL_RE, `new URL(${PDF_WORKER_URL_SENTINEL}, import.meta.url)`)
                .replace(PDF_WORKER_DYNAMIC_IMPORT_RE, `import(${JSON.stringify(PDF_WORKER_SPECIFIER)})`)

            if (nextCode === code) {
                return null
            }

            return {
                code: nextCode,
                map: { mappings: '' },
            }
        },
        renderChunk: {
            order: 'post',
            handler(code) {
                if (!code.includes(PDF_WORKER_URL_SENTINEL)) {
                    return null
                }

                return {
                    code: code.replaceAll(PDF_WORKER_URL_SENTINEL, JSON.stringify(PDF_WORKER_SPECIFIER)),
                    map: { mappings: '' },
                }
            },
        },
    }
}

export default defineConfig({
    plugins: [
        preserveRelativeWorkerEntry(),
        preserveExternalPdfWorker(),
        vue(),
        tailwindcss(),
        dts({
            tsconfigPath: './tsconfig.json',
            bundleTypes: true,
            include: ['resources/js/**/*.ts', 'resources/js/**/*.vue'],
            exclude: ['resources/js/**/__tests__/**', 'resources/js/**/*.{test,spec}.ts'],
        }),
        emitPackageCss(),
    ],
    worker: {
        format: 'es',
        rollupOptions: {
            external: [
                /^tesseract\.js($|\/)/,
                /^pdfjs-dist($|\/)/,
                /^@inertiajs\//,
                /^vue($|\/)/,
            ],
        },
    },
    build: {
        outDir: 'dist',
        emptyOutDir: true,
        sourcemap: true,
        target: 'es2022',
        lib: {
            entry: {
                index: resolve(rootDir, 'resources/js/index.ts'),
                components: resolve(rootDir, 'resources/js/components/index.ts'),
                'workers/tesseract': resolve(rootDir, 'resources/js/workers/tesseract.worker.ts'),
            },
            formats: ['es'],
            fileName: (_format, entryName) => `${entryName}.js`,
            cssFileName: 'components',
        },
        rollupOptions: {
            external: [
                'vue',
                'tailwindcss',
                '@inertiajs/vue3',
                'tesseract.js',
                'pdfjs-dist',
                /^vue\//,
                /^@inertiajs\/vue3\//,
                /^tesseract\.js\//,
                /^pdfjs-dist\//,
            ],
        },
    },
})
