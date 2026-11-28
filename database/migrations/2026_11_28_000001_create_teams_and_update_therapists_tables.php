<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('teams', function (Blueprint $table) {
            $table->id();
            $table->foreignId('spa_id')->constrained('spas')->cascadeOnDelete();
            $table->string('name', 120);
            $table->string('slug', 140)->nullable();
            $table->text('description')->nullable();
            $table->string('color', 32)->default('violet');
            $table->boolean('is_active')->default(true);
            $table->integer('sort_order')->default(0);
            $table->timestamps();

            $table->index(['spa_id', 'is_active', 'sort_order']);
            $table->unique(['spa_id', 'name']);
        });

        Schema::table('therapists', function (Blueprint $table) {
            $table->foreignId('team_id')->nullable()->constrained('teams')->nullOnDelete();
            $table->string('role_tag', 80)->nullable();

            $table->index(['spa_id', 'team_id']);
        });
    }

    public function down(): void
    {
        Schema::table('therapists', function (Blueprint $table) {
            $table->dropForeign(['team_id']);
            $table->dropIndex(['spa_id', 'team_id']);
            $table->dropColumn(['team_id', 'role_tag']);
        });

        Schema::dropIfExists('teams');
    }
};
