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
        Schema::connection(OcrSchema::connection())->create('ocr_extractions', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('batch_id')->nullable()->constrained('ocr_batches')->nullOnDelete();
            $table->foreignUuid('document_id')->constrained('ocr_documents')->cascadeOnDelete();
            $table->foreignUuid('template_id')->nullable()->constrained('ocr_templates')->nullOnDelete();
            $table->string('target_key', 120)->nullable()->index();
            $table->string('status', 32)->default('draft')->index();
            $table->json('mapped_payload')->nullable();
            $table->json('validation_errors')->nullable();
            $table->json('soft_warnings')->nullable();
            $table->json('reviewer_notes')->nullable();
            OcrSchema::userColumn($table, 'locked_by_user_id');
            $table->timestamp('locked_at')->nullable();
            $table->unsignedInteger('version_lock')->default(1);
            OcrSchema::userColumn($table, 'committed_by_user_id');
            OcrSchema::userColumn($table, 'approved_by_user_id');
            $table->timestamp('approved_at')->nullable();
            OcrSchema::nullableMorphs($table, 'committed_model', 'ocr_extractions_committed_model_idx');
            $table->timestamps();

            $table->index('batch_id');
            $table->index('document_id');
            $table->index('template_id');
        });
    }

    public function down(): void
    {
        Schema::connection(OcrSchema::connection())->dropIfExists('ocr_extractions');
    }
};
