<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::dropIfExists('project_milestones');
        // The programme of a project: its stages with planned and actual dates, each with a weight in the whole.
        Schema::create('project_milestones', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('project_id')->constrained()->cascadeOnDelete();
            $table->string('name', 255);
            $table->unsignedInteger('sort')->default(0);
            $table->date('planned_start');
            $table->date('planned_end');
            $table->decimal('weight', 9, 2)->default(1);
            $table->date('actual_start')->nullable();
            $table->date('actual_end')->nullable();
            $table->decimal('progress_percent', 5, 2)->default(0);
            $table->string('notes', 500)->nullable();
            $table->timestamps();
            $table->index(['project_id', 'sort']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('project_milestones');
    }
};
