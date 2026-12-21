<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Stage E1: results of the local technical SEO auditor (seo:audit).
 * The auditor writes only to these two tables.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('seo_audit_runs', function (Blueprint $table) {
            $table->id();
            $table->string('status', 20)->default('running');
            $table->string('algorithm_version', 20);
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->unsignedInteger('pages_checked')->default(0);
            $table->unsignedInteger('records_checked')->default(0);
            $table->unsignedInteger('critical_count')->default(0);
            $table->unsignedInteger('warning_count')->default(0);
            $table->unsignedInteger('info_count')->default(0);
            $table->unsignedInteger('not_verified_count')->default(0);
            $table->json('options')->nullable();
            $table->text('error')->nullable();
            $table->timestamps();

            $table->index('status');
        });

        Schema::create('seo_audit_issues', function (Blueprint $table) {
            $table->id();
            $table->foreignId('seo_audit_run_id')->constrained('seo_audit_runs')->cascadeOnDelete();
            $table->string('check_group', 40);
            $table->string('check_code', 80);
            $table->string('severity', 20);
            $table->string('subject_type', 30);
            $table->string('subject_key', 512);
            $table->text('description');
            $table->text('recommendation');
            $table->json('details')->nullable();
            $table->timestamp('created_at')->nullable();

            $table->index(['seo_audit_run_id', 'severity']);
            $table->index(['seo_audit_run_id', 'check_group']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('seo_audit_issues');
        Schema::dropIfExists('seo_audit_runs');
    }
};
