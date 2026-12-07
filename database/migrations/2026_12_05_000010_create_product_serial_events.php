<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A serial number kept only its last document, so the order that made a unit was forgotten the day the unit
 * was sold. Every receipt and issue of a serial is now kept, which is what tracing a unit back to its
 * materials (and a material forward to the units made from it) reads.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('product_serial_events')) {
            return;
        }
        Schema::create('product_serial_events', function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->constrained()->cascadeOnDelete();
            $t->foreignId('product_serial_id')->constrained('product_serials')->cascadeOnDelete();
            $t->foreignId('product_id')->constrained();
            $t->string('direction', 3); // in, out
            $t->string('type', 30)->nullable(); // the stock movement's type
            $t->nullableMorphs('source');
            $t->string('reference')->nullable();
            $t->date('date')->nullable();
            $t->timestamps();
            $t->index(['company_id', 'source_type', 'source_id'], 'pse_source_idx');
        });
        // What is still known of the serials already there: the one document each remembers.
        DB::table('product_serials')->orderBy('id')->chunkById(1000, function ($serials) {
            DB::table('product_serial_events')->insert($serials->map(fn ($s) => [
                'company_id' => $s->company_id, 'product_serial_id' => $s->id, 'product_id' => $s->product_id,
                'direction' => $s->status === 'in_stock' ? 'in' : 'out', 'type' => null,
                'source_type' => $s->last_source_type, 'source_id' => $s->last_source_id, 'reference' => null,
                'date' => substr((string) $s->updated_at, 0, 10) ?: null, 'created_at' => $s->updated_at, 'updated_at' => $s->updated_at,
            ])->all());
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('product_serial_events');
    }
};
