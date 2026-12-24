<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Middleware\DemoRuntimeSettingsMiddleware;
use Database\Seeders\DemoSeeder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator as ValidatorInstance;

class DemoSettingsController extends Controller
{
    public function update(Request $request): RedirectResponse
    {
        $sandboxMode = (bool) config('demo.sandbox_mode', true);

        $validator = Validator::make($request->all(), [
            'ocr_driver' => [
                'sometimes',
                'required',
                'string',
                Rule::in(DemoRuntimeSettingsMiddleware::ALLOWED_OCR_DRIVERS),
            ],
            'ai_provider' => [
                'sometimes',
                'nullable',
                'string',
                Rule::in(DemoRuntimeSettingsMiddleware::ALLOWED_AI_PROVIDERS),
            ],
        ]);

        $validator->after(static function (ValidatorInstance $instance) use ($request, $sandboxMode): void {
            if (! $sandboxMode || ! $request->exists('ai_provider')) {
                return;
            }

            $requestedProvider = $request->input('ai_provider');

            if (
                is_string($requestedProvider)
                && $requestedProvider !== ''
                && ! in_array($requestedProvider, DemoRuntimeSettingsMiddleware::SANDBOX_AI_PROVIDERS, true)
            ) {
                $instance->errors()->add(
                    'ai_provider',
                    'External AI providers are disabled while sandbox mode is active. Select Disabled or Mock External AI (Sandbox).'
                );
            }
        });

        /** @var array{ocr_driver?: string, ai_provider?: string|null} $validated */
        $validated = $validator->validate();

        if (array_key_exists('ocr_driver', $validated)) {
            $request->session()->put(DemoRuntimeSettingsMiddleware::SESSION_OCR_DRIVER, $validated['ocr_driver']);
        }

        if (array_key_exists('ai_provider', $validated)) {
            $provider = $validated['ai_provider'];
            $request->session()->put(
                DemoRuntimeSettingsMiddleware::SESSION_AI_PROVIDER,
                ($provider === '' || $provider === null) ? null : $provider
            );
        }

        return back()->with('success', 'Demo runtime settings updated.');
    }

    public function reset(Request $request): RedirectResponse
    {
        $request->session()->forget([
            DemoRuntimeSettingsMiddleware::SESSION_OCR_DRIVER,
            DemoRuntimeSettingsMiddleware::SESSION_AI_PROVIDER,
        ]);

        $this->clearTemporaryScans();
        $this->clearUserTemplates();
        $this->reseedCoreRecords();

        return back()->with('success', 'Demo state reset to defaults.');
    }

    private function clearTemporaryScans(): void
    {
        $tempDisk = config('ocr.storage.temp_disk', 'local');
        if (is_string($tempDisk) && $tempDisk !== '') {
            try {
                $disk = Storage::disk($tempDisk);
                if ($disk->exists('anagnosis/scans')) {
                    $disk->deleteDirectory('anagnosis/scans');
                }
            } catch (\Throwable) {
                // Ignore storage cleanup failures when optional temp disk is unavailable.
            }
        }

        $scratchPath = config('ocr.storage.scratch_path');
        if (is_string($scratchPath) && $scratchPath !== '') {
            $this->clearDirectoryContentsSafely($scratchPath);
        }
    }

    private function clearUserTemplates(): void
    {
        if (config('ocr.templates.store') !== 'json_files') {
            return;
        }

        $templatesPath = config('ocr.templates.json_path');
        if (! is_string($templatesPath) || $templatesPath === '') {
            return;
        }

        $baseReal = realpath($templatesPath);
        if ($baseReal === false || ! is_dir($baseReal)) {
            return;
        }

        // Preserve committed flat seeded template packs (*.json) and remove runtime overrides only.
        foreach (['global', 'owners'] as $runtimeDir) {
            $candidate = $baseReal.DIRECTORY_SEPARATOR.$runtimeDir;
            if (is_link($candidate) || ! is_dir($candidate)) {
                continue;
            }

            $candidateReal = realpath($candidate);
            if ($candidateReal !== false && $this->isPathWithin($candidateReal, $baseReal)) {
                File::deleteDirectory($candidateReal);
            }
        }
    }

    private function reseedCoreRecords(): void
    {
        try {
            if (
                Schema::hasTable('users')
                && Schema::hasTable('vendors')
                && Schema::hasTable('tags')
                && Schema::hasTable('invoices')
            ) {
                (new DemoSeeder)->run();
            }
        } catch (\Throwable) {
            // Preserve request stability if demo domain tables have not been migrated yet.
        }
    }

    private function clearDirectoryContentsSafely(string $directory): void
    {
        $baseReal = realpath($directory);
        if ($baseReal === false || is_link($directory) || ! is_dir($baseReal)) {
            return;
        }

        $entries = @scandir($baseReal);
        if (! is_array($entries)) {
            return;
        }

        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }

            $child = $baseReal.DIRECTORY_SEPARATOR.$entry;
            if (is_link($child)) {
                @unlink($child);

                continue;
            }

            $childReal = realpath($child);
            if ($childReal === false || ! $this->isPathWithin($childReal, $baseReal)) {
                continue;
            }

            if (is_dir($childReal)) {
                File::deleteDirectory($childReal);
            } else {
                @unlink($childReal);
            }
        }
    }

    private function isPathWithin(string $candidate, string $directory): bool
    {
        $normalizedCandidate = str_replace('\\', '/', $candidate);
        $normalizedDirectory = rtrim(str_replace('\\', '/', $directory), '/').'/';

        if (PHP_OS_FAMILY === 'Windows') {
            $normalizedCandidate = strtolower($normalizedCandidate);
            $normalizedDirectory = strtolower($normalizedDirectory);
        }

        return str_starts_with($normalizedCandidate, $normalizedDirectory);
    }
}
