<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('quote_requests', function (Blueprint $table) {
            $table->id();
            $table->string('full_name', 120);
            $table->string('spa_name', 150);
            $table->string('email', 150)->index();
            $table->string('phone', 30);
            $table->string('city', 100)->nullable();
            $table->unsignedSmallInteger('branches_count')->default(1);
            $table->string('team_size', 50)->nullable();
            $table->string('plan_interest', 40)->default('enterprise');
            $table->text('message')->nullable();
            $table->string('status', 30)->default('new')->index();
            $table->text('admin_notes')->nullable();
            $table->string('ip_address', 45)->nullable();
            $table->string('user_agent', 255)->nullable();
            $table->timestamp('contacted_at')->nullable();
            $table->timestamps();

            $table->index(['status', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('quote_requests');
    }
};
