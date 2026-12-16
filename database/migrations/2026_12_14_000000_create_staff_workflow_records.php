<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('staff_attendance', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->dateTime('clock_in_at', 6);
            $table->dateTime('clock_out_at', 6)->nullable();
            $table->boolean('open_slot')->nullable();
            $table->unsignedInteger('version')->default(1);
            $table->unique(['user_id', 'open_slot']);
            $table->index(['user_id', 'clock_in_at']);
            $table->index(['clock_in_at', 'id']);
        });

        Schema::create('staff_help_desk_requests', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->string('kind', 24);
            $table->string('status', 16);
            $table->text('message')->nullable();
            $table->text('response')->nullable();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->dateTime('created_at', 6);
            $table->dateTime('closed_at', 6)->nullable();
            $table->boolean('pending_restriction')->nullable();
            $table->unsignedInteger('version')->default(1);
            $table->unique(['user_id', 'pending_restriction']);
            $table->index(['user_id', 'id']);
            $table->index(['status', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('staff_help_desk_requests');
        Schema::dropIfExists('staff_attendance');
    }
};
