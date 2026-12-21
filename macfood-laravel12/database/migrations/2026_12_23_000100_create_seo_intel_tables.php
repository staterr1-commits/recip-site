<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Stage E2.1: SEO Intelligence Core. Recommendations built from completed
 * runs of the E1 auditor, the decisions people take on them, and the runs of
 * the analysis. E2.1 writes only to these three tables. Every link to an E1
 * run is restrictOnDelete: an audit run that a recommendation relies on cannot
 * be deleted.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('seo_intel_runs', function (Blueprint $table) {
            $table->id();
            $table->string('status', 20)->default('running');
            $table->string('algorithm_version', 20);
            $table->string('source_channel', 30);
            $table->foreignId('audit_run_id')->constrained('seo_audit_runs')->restrictOnDelete();
            $table->unsignedInteger('created_count')->default(0);
            $table->unsignedInteger('seen_count')->default(0);
            $table->unsignedInteger('regression_count')->default(0);
            $table->unsignedInteger('verified_count')->default(0);
            $table->unsignedInteger('skipped_count')->default(0);
            $table->json('not_verified')->nullable();
            $table->text('error')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();

            $table->index('status');
        });

        Schema::create('seo_recommendations', function (Blueprint $table) {
            $table->id();
            $table->string('source_channel', 30);
            $table->string('rule_code', 40);
            $table->string('rule_version', 20);
            $table->string('priority', 4);
            $table->string('confidence', 20);
            $table->string('status', 20);
            $table->string('check_group', 40);
            $table->string('check_code', 80);
            $table->string('severity', 20);
            $table->string('subject_type', 30);
            $table->string('subject_key', 512);
            $table->char('issue_key', 64);
            $table->char('dedupe_key', 64);
            $table->char('open_key', 64)->nullable()->unique();
            $table->json('evidence');
            $table->char('evidence_hash', 64);
            $table->text('problem');
            $table->text('proposed_action');
            $table->foreignId('first_audit_run_id')->constrained('seo_audit_runs')->restrictOnDelete();
            $table->foreignId('last_seen_audit_run_id')->constrained('seo_audit_runs')->restrictOnDelete();
            $table->foreignId('intel_run_id')->constrained('seo_intel_runs')->restrictOnDelete();
            $table->foreignId('previous_recommendation_id')->nullable()->constrained('seo_recommendations')->restrictOnDelete();
            $table->string('verification', 20)->nullable();
            $table->foreignId('verified_audit_run_id')->nullable()->constrained('seo_audit_runs')->restrictOnDelete();
            $table->string('reviewed_by')->nullable();
            $table->timestamp('reviewed_at')->nullable();
            $table->string('decided_by')->nullable();
            $table->timestamp('decided_at')->nullable();
            $table->string('done_by')->nullable();
            $table->timestamp('done_at')->nullable();
            $table->timestamps();

            $table->index('status');
            $table->index('issue_key');
            $table->index('dedupe_key');
            $table->index(['check_group', 'check_code']);
        });

        Schema::create('seo_recommendation_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('recommendation_id')->constrained('seo_recommendations')->restrictOnDelete();
            $table->string('event', 20);
            $table->string('from_status', 20)->nullable();
            $table->string('to_status', 20)->nullable();
            $table->string('actor');
            $table->foreignId('audit_run_id')->nullable()->constrained('seo_audit_runs')->restrictOnDelete();
            $table->foreignId('intel_run_id')->nullable()->constrained('seo_intel_runs')->restrictOnDelete();
            $table->text('note')->nullable();
            $table->json('meta')->nullable();
            $table->timestamp('created_at')->nullable();

            $table->index('recommendation_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('seo_recommendation_events');
        Schema::dropIfExists('seo_recommendations');
        Schema::dropIfExists('seo_intel_runs');
    }
};
