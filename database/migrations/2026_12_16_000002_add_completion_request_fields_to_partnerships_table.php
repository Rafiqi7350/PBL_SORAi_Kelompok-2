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
        Schema::table('partnerships', function (Blueprint $table) {
            $table->string('completion_status')->nullable()->after('rejection_reason');
            $table->text('completion_reason')->nullable()->after('completion_status');
            $table->timestamp('completion_requested_at')->nullable()->after('completion_reason');
            $table->timestamp('completion_responded_at')->nullable()->after('completion_requested_at');
            $table->text('completion_rejection_reason')->nullable()->after('completion_responded_at');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('partnerships', function (Blueprint $table) {
            $table->dropColumn([
                'completion_status',
                'completion_reason',
                'completion_requested_at',
                'completion_responded_at',
                'completion_rejection_reason',
            ]);
        });
    }
};
