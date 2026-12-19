<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('book_github_files', function (Blueprint $table) {
            $table->id();
            $table->foreignId('book_id')->constrained()->cascadeOnDelete();
            $table->string('repository');
            $table->string('branch');
            $table->string('path');
            $table->string('remote_sha', 40);
            $table->timestamps();
            $table->unique(['repository', 'branch', 'path']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('book_github_files');
    }
};
