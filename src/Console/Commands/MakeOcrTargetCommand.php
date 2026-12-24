<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Console\Commands;

use Illuminate\Console\GeneratorCommand;
use Illuminate\Support\Str;

final class MakeOcrTargetCommand extends GeneratorCommand
{
    protected $name = 'make:ocr-target';

    protected $description = 'Create a new Anagnosis OcrTarget mapping class.';

    protected $type = 'OCR target';

    protected function getStub(): string
    {
        return dirname(__DIR__, 3).'/stubs/ocr-target.stub';
    }

    protected function getDefaultNamespace($rootNamespace): string
    {
        return $rootNamespace.'\\Ocr\\Targets';
    }

    protected function buildClass($name): string
    {
        $stub = parent::buildClass($name);
        $classBase = class_basename($name);
        $stripped = preg_replace('/Target$/', '', $classBase);
        $label = Str::headline($stripped !== null && $stripped !== '' ? $stripped : $classBase);

        return str_replace('{{ label }}', $label, $stub);
    }
}
