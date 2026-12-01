<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('articles', function (Blueprint $table) {
            $table->unsignedBigInteger('page_views')->default(0);
        });

        Schema::create('article_referrers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('article_id')->constrained()->cascadeOnDelete();
            $table->string('host');
            $table->unsignedInteger('count')->default(1);
            $table->timestamp('last_seen_at')->nullable();
            $table->unique(['article_id', 'host']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('article_referrers');

        Schema::table('articles', function (Blueprint $table) {
            $table->dropColumn('page_views');
        });
    }
};
