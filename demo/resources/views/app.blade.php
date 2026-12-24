<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
    <head>
        <meta charset="utf-8" />
        <meta name="viewport" content="width=device-width, initial-scale=1" />
        <meta name="theme-color" content="#0f766e" />
        <link rel="manifest" href="/manifest.webmanifest" />
        <title inertia>Anagnosis Demo</title>
        <script>
            (() => {
                try {
                    const stored = window.localStorage.getItem('anagnosis-demo-theme');
                    const prefersDark = window.matchMedia('(prefers-color-scheme: dark)').matches;
                    const isDark = stored === 'dark' || (stored === null && prefersDark);
                    document.documentElement.classList.toggle('dark', isDark);
                } catch {
                    // Ignore storage access errors in restricted browser contexts.
                }
            })();
        </script>
        @vite('resources/js/app.ts')
        @inertiaHead
    </head>
    <body class="antialiased bg-(--demo-canvas) text-(--ocr-text)">
        @inertia
    </body>
</html>
