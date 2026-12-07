<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::dropIfExists('project_timesheets');
        // Hours an employee worked on a project on a day: the month's pay is charged to the projects by them.
        Schema::create('project_timesheets', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('project_id')->constrained()->cascadeOnDelete();
            $table->foreignId('employee_id')->constrained()->cascadeOnDelete();
            $table->foreignId('boq_item_id')->nullable();
            $table->date('date');
            $table->decimal('hours', 6, 2);
            $table->string('notes', 255)->nullable();
            $table->foreignId('created_by')->nullable();
            $table->timestamps();
            $table->unique(['project_id', 'employee_id', 'date'], 'project_timesheets_day_unique');
            $table->index(['company_id', 'employee_id', 'date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('project_timesheets');
    }
};
