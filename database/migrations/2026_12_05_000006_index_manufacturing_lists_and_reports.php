<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The reads a large plant repeats all day (shop floor, capacity, dashboard, production reports, MRP lists)
 * each find their rows through an index instead of scanning the table.
 */
return new class extends Migration
{
    /** @var array<string, array<string, array<int, string>>> table => index name => columns */
    protected const INDEXES = [
        'production_orders' => [
            'po_company_status_end_idx' => ['company_id', 'status', 'actual_end'],
            'po_company_status_due_idx' => ['company_id', 'status', 'planned_end'],
            'po_company_start_idx' => ['company_id', 'planned_start'],
        ],
        'production_order_operations' => [
            'poo_company_status_date_idx' => ['company_id', 'status', 'planned_date'],
            'poo_center_date_idx' => ['work_center_id', 'planned_date'],
        ],
        'production_time_logs' => ['ptl_company_date_center_idx' => ['company_id', 'date', 'work_center_id']],
        'production_receipts' => ['pr_company_status_date_idx' => ['company_id', 'status', 'date']],
        'qc_inspections' => ['qci_company_result_idx' => ['company_id', 'result']],
        'subcontract_orders' => ['sco_company_status_idx' => ['company_id', 'status']],
        'mrp_suggestions' => [
            'mrps_run_type_date_idx' => ['mrp_run_id', 'type', 'need_date'],
            'mrps_company_status_idx' => ['company_id', 'status', 'converted_type'],
        ],
    ];

    public function up(): void
    {
        foreach (self::INDEXES as $table => $indexes) {
            foreach ($indexes as $name => $columns) {
                if (Schema::hasTable($table) && ! Schema::hasIndex($table, $name)) {
                    Schema::table($table, fn (Blueprint $t) => $t->index($columns, $name));
                }
            }
        }
    }

    public function down(): void
    {
        foreach (self::INDEXES as $table => $indexes) {
            foreach ($indexes as $name => $columns) {
                if (Schema::hasTable($table) && Schema::hasIndex($table, $name)) {
                    Schema::table($table, fn (Blueprint $t) => $t->dropIndex($name));
                }
            }
        }
    }
};
