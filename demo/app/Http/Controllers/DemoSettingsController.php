<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Middleware\DemoRuntimeSettingsMiddleware;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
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

        return back()->with('success', 'Demo state reset to defaults.');
    }
}
