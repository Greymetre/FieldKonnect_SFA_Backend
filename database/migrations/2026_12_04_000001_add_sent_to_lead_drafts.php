<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The agent marks an approved email / LinkedIn draft as sent, so it leaves the
 * "Drafts approved" list on their Lead Dashboard.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('lead_notes', function (Blueprint $table) {
            if (! Schema::hasColumn('lead_notes', 'sent_at')) {
                $table->timestamp('sent_at')->nullable()->after('rejection_reason');
            }
            if (! Schema::hasColumn('lead_notes', 'sent_by')) {
                $table->unsignedBigInteger('sent_by')->nullable()->after('sent_at');
            }
        });
    }

    public function down(): void
    {
        Schema::table('lead_notes', function (Blueprint $table) {
            foreach (['sent_by', 'sent_at'] as $column) {
                if (Schema::hasColumn('lead_notes', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
