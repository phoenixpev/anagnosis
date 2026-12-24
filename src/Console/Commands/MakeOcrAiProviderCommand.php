<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Console\Commands;

use Illuminate\Console\GeneratorCommand;
use Illuminate\Support\Str;

final class MakeOcrAiProviderCommand extends GeneratorCommand
{
    protected $name = 'make:ocr-ai-provider';

    protected $description = 'Create a new Anagnosis AiProvider implementation class.';

    protected $type = 'OCR AI provider';

    protected function getStub(): string
    {
        return dirname(__DIR__, 3).'/stubs/ocr-ai-provider.stub';
    }

    protected function getDefaultNamespace($rootNamespace): string
    {
        return $rootNamespace.'\\Ocr\\Ai';
    }

    protected function buildClass($name): string
    {
        $stub = parent::buildClass($name);
        $classBase = class_basename($name);
        $stripped = preg_replace('/Provider$/', '', $classBase);
        $key = Str::snake($stripped !== null && $stripped !== '' ? $stripped : $classBase);

        return str_replace('{{ provider_key }}', $key, $stub);
    }
}
