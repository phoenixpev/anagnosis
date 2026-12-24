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
        Schema::connection(OcrSchema::connection())->create('ocr_date_triggers', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            OcrSchema::nullableMorphs($table, 'owner');
            $table->foreignUuid('document_id')->nullable()->constrained('ocr_documents')->cascadeOnDelete();
            $table->foreignUuid('extraction_id')->nullable()->constrained('ocr_extractions')->nullOnDelete();
            $table->string('field_key', 120);
            $table->date('target_date')->index();
            $table->integer('offset_days')->default(-30);
            $table->timestamp('trigger_at')->index();
            $table->timestamp('fired_at')->nullable()->index();
            $table->json('payload')->nullable();
            $table->timestamps();

            $table->index('document_id');
            $table->index('extraction_id');
            $table->index(['fired_at', 'trigger_at', 'id']);
        });
    }

    public function down(): void
    {
        Schema::connection(OcrSchema::connection())->dropIfExists('ocr_date_triggers');
    }
};
