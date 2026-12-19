<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('book_translations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('book_id')->constrained()->cascadeOnDelete();
            $table->string('locale', 16);
            $table->string('title');
            $table->text('summary')->nullable();
            $table->timestamps();
            $table->unique(['book_id', 'locale']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('book_translations');
    }
};
