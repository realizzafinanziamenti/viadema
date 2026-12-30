<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sidial_checkpoint', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('cursor');
            $t->dateTime('activated_at');
        });
        Schema::create('sidial_operators', function (Blueprint $t) {
            $t->unsignedBigInteger('operator_id')->primary();
            $t->foreignId('user_id')->unique()->constrained()->cascadeOnDelete();
        });
        Schema::create('sidial_gaps', function (Blueprint $t) {
            $t->unsignedBigInteger('first_id')->primary();
            $t->unsignedBigInteger('last_id');
            $t->timestamp('retry_at')->index();
        });
        Schema::create('sidial_events', function (Blueprint $t) {
            $t->unsignedBigInteger('event_id')->primary();
            $t->unsignedInteger('attempts')->default(0);
            $t->timestamp('retry_at')->index();
        });
        Schema::table('customers', function (Blueprint $t) {
            $t->unsignedBigInteger('sidial_id')->nullable()->unique();
            $t->unsignedBigInteger('sidial_event_id')->nullable();
            $t->json('sidial_hashes')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('customers', function (Blueprint $t) {
            $t->dropUnique(['sidial_id']);
            $t->dropColumn(['sidial_id', 'sidial_event_id', 'sidial_hashes']);
        });
        Schema::dropIfExists('sidial_events');
        Schema::dropIfExists('sidial_gaps');
        Schema::dropIfExists('sidial_operators');
        Schema::dropIfExists('sidial_checkpoint');
    }
};
