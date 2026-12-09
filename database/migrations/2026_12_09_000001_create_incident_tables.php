<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // All timestamps are stored as UTC (config app.timezone = UTC).
        Schema::create('incidents', function (Blueprint $table) {
            $table->id();
            $table->string('title', 160);
            $table->string('severity', 8);
            $table->string('status', 16);
            $table->text('summary');
            $table->text('customer_impact');
            $table->string('timezone', 64);
            $table->dateTime('started_at');
            $table->dateTime('resolved_at')->nullable();
            $table->timestamps();
        });

        Schema::create('evidence', function (Blueprint $table) {
            $table->id();
            $table->foreignId('incident_id')->constrained()->cascadeOnDelete();
            $table->dateTime('occurred_at');
            $table->string('visibility', 16);
            $table->string('source', 120);
            $table->text('body');
            $table->timestamps();
            $table->index(['incident_id', 'occurred_at', 'id']);
        });

        Schema::create('hypotheses', function (Blueprint $table) {
            $table->id();
            $table->foreignId('incident_id')->constrained()->cascadeOnDelete();
            $table->text('statement');
            $table->string('disposition', 16);
            $table->text('note')->nullable();
            $table->dateTime('recorded_at');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('hypotheses');
        Schema::dropIfExists('evidence');
        Schema::dropIfExists('incidents');
    }
};
