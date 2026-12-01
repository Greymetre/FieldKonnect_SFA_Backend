<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Calling issues: a call feedback remark the agent flagged with
 * "Mark this remark as an issue". One issue per call log.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('call_issues', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('call_management_entry_id')->nullable()->index();
            $table->unsignedBigInteger('call_log_id')->nullable()->unique();
            $table->unsignedBigInteger('client_call_log_id')->nullable()->unique();
            $table->string('calling_type', 30)->default('customer_calling');
            $table->string('project_name')->nullable()->index();
            $table->unsignedBigInteger('feedback_status_id')->nullable();
            $table->text('remark')->nullable();
            $table->unsignedInteger('duration')->default(0);
            $table->timestamp('call_started_at')->nullable();
            $table->unsignedBigInteger('raised_by')->nullable()->index();
            $table->string('status', 20)->default('open')->index();
            $table->text('resolution_note')->nullable();
            $table->unsignedBigInteger('resolved_by')->nullable();
            $table->timestamp('resolved_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('call_issues');
    }
};
