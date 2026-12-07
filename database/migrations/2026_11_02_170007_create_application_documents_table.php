<?php
// ESや提出書類を保存する表を作る

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// ES原文と、設問・回答の組を応募先に関連付けて保存するテーブルを作成します。
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('application_documents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('career_application_id')->constrained()->cascadeOnDelete();
            $table->string('title');
            $table->longText('raw_text');
            $table->json('questions');
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('application_documents');
    }
};
