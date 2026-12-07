<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The cost budget of a project by type of cost, kept in revisions: the approved revision with the highest number is
 * the budget in force, earlier ones stay as they were approved.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('project_budgets', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('project_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('revision');
            $table->date('date');
            $table->string('status', 20)->default('draft'); // draft, approved
            $table->decimal('total', 15, 2)->default(0);
            $table->string('notes', 1000)->nullable();
            $table->foreignId('created_by')->nullable();
            $table->foreignId('approved_by')->nullable();
            $table->timestamp('approved_at')->nullable();
            $table->timestamps();

            $table->unique(['project_id', 'revision']);
        });

        Schema::create('project_budget_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('project_budget_id')->constrained()->cascadeOnDelete();
            $table->string('category', 20); // material, labour, equipment, subcontract, overhead, other
            $table->decimal('amount', 15, 2)->default(0);
            $table->string('notes', 500)->nullable();
            $table->timestamps();

            $table->unique(['project_budget_id', 'category']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('project_budget_lines');
        Schema::dropIfExists('project_budgets');
    }
};
