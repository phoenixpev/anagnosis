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
        Schema::connection(OcrSchema::connection())->create('ocr_drop_links', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('token_hash', 64)->unique();
            OcrSchema::nullableMorphs($table, 'owner');
            OcrSchema::userColumn($table, 'created_by_user_id');
            $table->string('target_key', 120)->nullable();
            $table->foreignUuid('batch_id')->nullable()->constrained('ocr_batches')->nullOnDelete();
            $table->unsignedInteger('max_uploads')->default(5);
            $table->unsignedInteger('upload_count')->default(0);
            $table->timestamp('expires_at')->index();
            $table->timestamps();

            $table->index('batch_id');
        });
    }

    public function down(): void
    {
        Schema::connection(OcrSchema::connection())->dropIfExists('ocr_drop_links');
    }
};
