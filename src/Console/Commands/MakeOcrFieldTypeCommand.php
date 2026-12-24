<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Console\Commands;

use Illuminate\Console\GeneratorCommand;
use Illuminate\Support\Str;
use Symfony\Component\Console\Input\InputOption;

final class MakeOcrFieldTypeCommand extends GeneratorCommand
{
    protected $name = 'make:ocr-field-type';

    protected $description = 'Create a new Anagnosis OcrFieldType implementation class.';

    protected $type = 'OCR field type';

    protected function getStub(): string
    {
        return dirname(__DIR__, 3).'/stubs/ocr-field-type.stub';
    }

    protected function getDefaultNamespace($rootNamespace): string
    {
        return $rootNamespace.'\\Ocr\\FieldTypes';
    }

    protected function buildClass($name): string
    {
        $stub = parent::buildClass($name);
        $classBase = class_basename($name);
        $stripped = preg_replace('/FieldType$/', '', $classBase);
        $key = Str::snake($stripped !== null && $stripped !== '' ? $stripped : $classBase);

        return str_replace('{{ field_type_key }}', $key, $stub);
    }

    /**
     * @return list<array{0: string, 1: ?string, 2: int, 3: string}>
     */
    protected function getOptions(): array
    {
        return [
            ['force', 'f', InputOption::VALUE_NONE, 'Create the class even if the OCR field type already exists'],
        ];
    }
}
