<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Phoenixpev\Anagnosis\Support\OcrSchema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::connection(OcrSchema::connection())->create('ocr_batches', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            OcrSchema::nullableMorphs($table, 'owner');
            $table->string('status', 32)->default('pending')->index();
            $table->unsignedInteger('total_files')->default(0);
            $table->unsignedInteger('processed_files')->default(0);
            $table->unsignedInteger('failed_files')->default(0);
            $table->string('target_key', 120)->nullable();
            $table->json('metadata')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::connection(OcrSchema::connection())->dropIfExists('ocr_batches');
    }
};
