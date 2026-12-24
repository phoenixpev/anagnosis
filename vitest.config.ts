import vue from '@vitejs/plugin-vue'
import { defineConfig } from 'vitest/config'

export default defineConfig({
    plugins: [vue()],
    test: {
        environment: 'happy-dom',
        include: ['resources/js/**/*.{test,spec}.ts'],
        exclude: ['node_modules', 'dist', 'demo', 'vendor'],
        restoreMocks: true,
        clearMocks: true,
        globals: false,
    },
})
