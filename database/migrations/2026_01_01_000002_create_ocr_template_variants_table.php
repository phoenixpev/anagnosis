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
        Schema::connection(OcrSchema::connection())->create('ocr_template_variants', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('template_id')->constrained('ocr_templates')->cascadeOnDelete();
            $table->string('label', 191);
            $table->json('definition');
            $table->json('visual_hashes')->nullable();
            $table->json('regression_snapshots')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->index(['template_id', 'is_active']);
        });
    }

    public function down(): void
    {
        Schema::connection(OcrSchema::connection())->dropIfExists('ocr_template_variants');
    }
};
