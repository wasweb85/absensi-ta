<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('staff_push_subscriptions')) {
            Schema::create('staff_push_subscriptions', function (Blueprint $table) {
                $table->id();
                $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
                $table->text('endpoint');
                $table->string('endpoint_hash', 64)->unique();
                $table->string('public_key', 255);
                $table->string('auth_token', 255);
                $table->string('user_agent', 255)->nullable();
                $table->boolean('is_active')->default(true);
                $table->timestamp('last_used_at')->nullable();
                $table->timestamps();

                $table->index(['user_id', 'is_active']);
            });
        }

        if (! Schema::hasTable('staff_push_dispatch_logs')) {
            Schema::create('staff_push_dispatch_logs', function (Blueprint $table) {
                $table->id();
                $table->string('dispatch_key', 120)->unique();
                $table->string('event_type', 50);
                $table->unsignedInteger('sent_count')->default(0);
                $table->unsignedInteger('failed_count')->default(0);
                $table->json('meta')->nullable();
                $table->timestamp('dispatched_at')->useCurrent();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('staff_push_dispatch_logs');
        Schema::dropIfExists('staff_push_subscriptions');
    }
};
