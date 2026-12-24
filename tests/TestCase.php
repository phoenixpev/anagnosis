<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Tests;

use Illuminate\Foundation\Application;
use Orchestra\Testbench\TestCase as OrchestraTestCase;
use Phoenixpev\Anagnosis\Facades\Ocr;
use Phoenixpev\Anagnosis\Facades\OcrAi;
use Phoenixpev\Anagnosis\OcrServiceProvider;

abstract class TestCase extends OrchestraTestCase
{
    /**
     * @param  Application  $app
     * @return list<class-string>
     */
    protected function getPackageProviders($app): array
    {
        return [
            OcrServiceProvider::class,
        ];
    }

    /**
     * @param  Application  $app
     * @return array<string, class-string>
     */
    protected function getPackageAliases($app): array
    {
        return [
            'Ocr' => Ocr::class,
            'OcrAi' => OcrAi::class,
        ];
    }

    /**
     * @param  Application  $app
     */
    protected function getEnvironmentSetUp($app): void
    {
        $config = $app['config'];

        $config->set('database.default', 'sqlite');
        $config->set('database.connections.sqlite', [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
            'foreign_key_constraints' => true,
        ]);

        // Preserve config/ocr.php defaults (ocr.default = 'fixture', ocr.ai.default = null via phpunit.xml.dist).
    }
}
