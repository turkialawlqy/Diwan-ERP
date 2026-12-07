<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Contracting at scale: the cost register is read by date (VAT return, project file pages), by item (what a project
 * drew of a material) and by company and period; subcontractor certificates by company and period.
 */
return new class extends Migration
{
    protected const INDEXES = [
        ['project_costs', ['company_id', 'date'], 'project_costs_company_date_idx'],
        ['project_costs', ['project_id', 'date', 'id'], 'project_costs_project_date_idx'],
        ['project_costs', ['project_id', 'product_id', 'source'], 'project_costs_project_product_idx'],
        ['subcontract_certificates', ['company_id', 'date'], 'sub_certificates_company_date_idx'],
    ];

    public function up(): void
    {
        foreach (self::INDEXES as [$table, $columns, $name]) {
            if (! Schema::hasIndex($table, $name)) {
                Schema::table($table, fn (Blueprint $t) => $t->index($columns, $name));
            }
        }
    }

    public function down(): void
    {
        foreach (self::INDEXES as [$table, , $name]) {
            if (Schema::hasIndex($table, $name)) {
                Schema::table($table, fn (Blueprint $t) => $t->dropIndex($name));
            }
        }
    }
};
