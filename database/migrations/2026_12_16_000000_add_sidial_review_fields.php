<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sidial_events', function (Blueprint $table) {
            $table->string('reason')->nullable();
            $table->boolean('needs_review')->default(false)->index();
        });
        Schema::table('customers', function (Blueprint $table) {
            $table->text('sidial_disposition')->nullable();
            $table->dateTime('sidial_event_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('customers', fn (Blueprint $table) => $table->dropColumn(['sidial_disposition', 'sidial_event_at']));
        Schema::table('sidial_events', function (Blueprint $table) {
            $table->dropIndex(['needs_review']);
            $table->dropColumn(['reason', 'needs_review']);
        });
    }
};
