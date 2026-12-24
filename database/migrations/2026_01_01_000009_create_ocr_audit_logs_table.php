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
        // Append-only compliance log: intentionally omits updated_at.
        Schema::connection(OcrSchema::connection())->create('ocr_audit_logs', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            OcrSchema::userColumn($table, 'user_id');
            OcrSchema::nullableMorphs($table, 'owner');
            $table->string('action', 40)->index();
            $table->string('driver', 64)->nullable();
            $table->string('ai_provider', 64)->nullable();
            $table->string('data_locality', 32)->index();
            $table->timestamp('consent_accepted_at')->nullable();
            $table->string('consent_policy_hash', 64)->nullable();
            $table->string('file_hash', 64)->nullable()->index();
            $table->string('payload_scope', 32)->nullable();
            $table->unsignedInteger('estimated_tokens')->nullable();
            $table->string('ip_hash', 64)->nullable();
            $table->json('metadata')->nullable();
            $table->timestamp('created_at')->useCurrent()->index();
        });
    }

    public function down(): void
    {
        Schema::connection(OcrSchema::connection())->dropIfExists('ocr_audit_logs');
    }
};
