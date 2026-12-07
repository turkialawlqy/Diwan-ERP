<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::dropIfExists('project_variation_items');
        // Lines of a variation order: a change of quantity on a BOQ line of the contract, or a new line.
        Schema::create('project_variation_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('project_variation_id')->constrained('project_variations', 'id', 'variation_items_variation_fk')->cascadeOnDelete();
            $table->foreignId('boq_item_id')->nullable();
            $table->string('description', 500)->nullable();
            $table->string('unit', 30)->nullable();
            $table->decimal('quantity', 15, 4);
            $table->decimal('unit_price', 15, 4)->default(0);
            $table->decimal('unit_cost', 15, 4)->default(0);
            $table->timestamps();
        });

        Schema::dropIfExists('project_claims');
        // Claims raised to the client (extra cost, extension of time): followed until accepted and turned into a variation.
        Schema::create('project_claims', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('project_id')->constrained()->cascadeOnDelete();
            $table->string('number', 60);
            $table->date('date');
            $table->string('title', 255);
            $table->text('details')->nullable();
            $table->decimal('amount', 15, 2)->default(0);
            $table->unsignedInteger('time_days')->default(0);
            $table->string('status', 20)->default('submitted');   // submitted, accepted, rejected, converted
            $table->date('decided_on')->nullable();
            $table->decimal('approved_amount', 15, 2)->nullable();
            $table->unsignedInteger('approved_days')->nullable();
            $table->string('decision_notes', 1000)->nullable();
            $table->foreignId('variation_id')->nullable();
            $table->foreignId('created_by')->nullable();
            $table->foreignId('decided_by')->nullable();
            $table->timestamps();
            $table->index(['project_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('project_claims');
        Schema::dropIfExists('project_variation_items');
    }
};
