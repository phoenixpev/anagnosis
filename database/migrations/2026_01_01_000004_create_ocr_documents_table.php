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
        Schema::connection(OcrSchema::connection())->create('ocr_documents', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            OcrSchema::nullableMorphs($table, 'owner');
            $table->foreignUuid('dossier_id')->nullable()->constrained('ocr_dossiers')->nullOnDelete();
            OcrSchema::nullableMorphs($table, 'ocrable');
            $table->string('original_filename', 255);
            $table->string('mime_type', 120);
            $table->string('disk', 64);
            $table->string('original_path', 512)->nullable();
            $table->string('redacted_path', 512)->nullable();
            $table->string('searchable_pdf_path', 512)->nullable();
            $table->string('retention_policy', 32)->default('ephemeral');
            $table->timestamp('retain_until')->nullable()->index();
            $table->string('file_hash', 64)->index();
            $table->string('text_fingerprint', 64)->nullable()->index();
            $table->string('chain_of_custody_hash', 64)->nullable();
            $table->unsignedSmallInteger('page_count')->default(1);
            $table->float('average_confidence')->default(0.0);
            $table->longText('extracted_text')->nullable();
            $table->longText('extracted_markdown')->nullable();
            $table->json('result_payload')->nullable();
            $table->json('provenance')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->index('dossier_id');
        });
    }

    public function down(): void
    {
        Schema::connection(OcrSchema::connection())->dropIfExists('ocr_documents');
    }
};
