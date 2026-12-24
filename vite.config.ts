import { readFileSync } from 'node:fs'
import { resolve } from 'node:path'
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
        generateBundle(_options, bundle) {
            if ('ocr.css' in bundle) {
                return
            }

            this.emitFile({
                type: 'asset',
                fileName: 'ocr.css',
                source: readFileSync(ocrCssPath, 'utf8'),
            })
        },
    }
}

export default defineConfig({
    plugins: [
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
            cssFileName: 'ocr',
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
