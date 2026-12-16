<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('incidents', function (Blueprint $table) {
            $table->string('affected_service', 160)->default('');
            $table->dateTime('detected_at')->nullable();
            $table->dateTime('acknowledged_at')->nullable();
            $table->dateTime('mitigated_at')->nullable();
        });

        // Imported log lines: repeats collapse into one entry with a count and last time.
        Schema::table('evidence', function (Blueprint $table) {
            $table->dateTime('last_occurred_at')->nullable();
            $table->unsignedInteger('count')->default(1);
            $table->string('time_note', 200)->nullable();
        });

        Schema::table('hypotheses', function (Blueprint $table) {
            $table->dateTime('decided_at')->nullable();
        });

        Schema::create('evidence_hypothesis', function (Blueprint $table) {
            $table->foreignId('hypothesis_id')->constrained('hypotheses')->cascadeOnDelete();
            $table->foreignId('evidence_id')->constrained('evidence')->cascadeOnDelete();
            $table->primary(['hypothesis_id', 'evidence_id']);
        });

        Schema::create('contributing_factors', function (Blueprint $table) {
            $table->id();
            $table->foreignId('incident_id')->constrained()->cascadeOnDelete();
            $table->string('category', 16);
            $table->text('description');
            $table->timestamps();
        });

        Schema::create('action_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('incident_id')->constrained()->cascadeOnDelete();
            $table->string('title', 300);
            $table->string('kind', 16);
            $table->string('owner', 120);
            $table->date('due_on');
            $table->boolean('done')->default(false);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('action_items');
        Schema::dropIfExists('contributing_factors');
        Schema::dropIfExists('evidence_hypothesis');
        Schema::table('hypotheses', fn (Blueprint $t) => $t->dropColumn('decided_at'));
        Schema::table('evidence', fn (Blueprint $t) => $t->dropColumn(['last_occurred_at', 'count', 'time_note']));
        Schema::table('incidents', fn (Blueprint $t) => $t->dropColumn(['affected_service', 'detected_at', 'acknowledged_at', 'mitigated_at']));
    }
};
