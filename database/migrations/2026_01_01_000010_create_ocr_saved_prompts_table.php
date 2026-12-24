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
        Schema::connection(OcrSchema::connection())->create('ocr_saved_prompts', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            OcrSchema::userColumn($table, 'user_id', nullable: false, indexed: true);
            $table->string('label', 120);
            $table->text('prompt');
            $table->string('default_scope', 32)->default('text_only');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::connection(OcrSchema::connection())->dropIfExists('ocr_saved_prompts');
    }
};
