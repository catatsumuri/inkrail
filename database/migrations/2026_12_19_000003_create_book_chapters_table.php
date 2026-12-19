<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('book_chapters', function (Blueprint $table) {
            $table->id();
            $table->foreignId('book_id')->constrained()->cascadeOnDelete();
            $table->string('slug', 50);
            $table->unsignedInteger('position');
            $table->boolean('free')->default(false);
            $table->timestamps();
            $table->unique(['book_id', 'slug']);
            $table->index(['book_id', 'position']);
        });

        Schema::create('book_chapter_translations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('book_chapter_id')->constrained()->cascadeOnDelete();
            $table->string('locale', 16);
            $table->string('title');
            $table->longText('content');
            $table->timestamps();
            $table->unique(['book_chapter_id', 'locale']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('book_chapter_translations');
        Schema::dropIfExists('book_chapters');
    }
};
