<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;

Artisan::command('demo:health', function (): void {
    $this->info('Anagnosis demo CLI is ready.');
})->purpose('Verify that the Anagnosis demo console kernel boots cleanly.');
