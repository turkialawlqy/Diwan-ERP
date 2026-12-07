<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Subcontractor certificates get a cycle of their own: a draft that somebody else approves, and deductions
 * (delay penalties, back-charges for materials or work done on his behalf) taken off what is payable.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('subcontract_certificates', 'deductions')) {
            Schema::table('subcontract_certificates', function (Blueprint $table) {
                $table->decimal('deductions', 15, 2)->default(0);
                $table->foreignId('approved_by')->nullable();
                $table->timestamp('approved_at')->nullable();
            });
        }
        Schema::dropIfExists('subcontract_certificate_deductions');

        Schema::create('subcontract_certificate_deductions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            // The default foreign key name would pass MySQL's 64 characters.
            $table->foreignId('subcontract_certificate_id')->constrained(indexName: 'sub_cert_deductions_certificate_fk')->cascadeOnDelete();
            $table->string('kind', 20); // penalty, backcharge, other
            $table->string('description', 500);
            $table->decimal('amount', 15, 2);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('subcontract_certificate_deductions');
        Schema::table('subcontract_certificates', fn (Blueprint $table) => $table->dropColumn(['deductions', 'approved_by', 'approved_at']));
    }
};
