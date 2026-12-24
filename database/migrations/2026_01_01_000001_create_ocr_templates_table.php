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
        Schema::connection(OcrSchema::connection())->create('ocr_templates', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            OcrSchema::nullableMorphs($table, 'owner');
            $table->string('owner_scope_key', 191)->default(OcrSchema::GLOBAL_OWNER_SCOPE_KEY);
            $table->string('slug', 120);
            $table->string('name', 191);
            $table->text('description')->nullable();
            $table->foreignUuid('parent_template_id')->nullable()->constrained('ocr_templates')->nullOnDelete();
            $table->string('target_key', 120)->nullable()->index();
            $table->string('ocr_profile', 64)->default('balanced');
            $table->string('mode', 32)->default('standard');
            $table->unsignedSmallInteger('schema_version')->default(1);
            $table->unsignedInteger('version')->default(1);
            $table->json('definition');
            $table->string('filename_pattern', 255)->nullable();
            $table->json('auto_tags')->nullable();
            $table->json('auto_approve_config')->nullable();
            $table->boolean('is_active')->default(true)->index();
            $table->unsignedBigInteger('match_count')->default(0);
            $table->float('manual_override_rate')->default(0.0);
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['owner_scope_key', 'slug']);
            $table->index(['owner_type', 'owner_id', 'is_active'], 'ocr_templates_owner_active_idx');
            $table->index('parent_template_id');
        });
    }

    public function down(): void
    {
        Schema::connection(OcrSchema::connection())->dropIfExists('ocr_templates');
    }
};
