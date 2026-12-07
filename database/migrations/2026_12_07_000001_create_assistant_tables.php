<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The AI assistant's incoming channels: who may write to the system from WhatsApp / Telegram, and every message received. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('assistant_senders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->string('channel', 20);              // telegram, whatsapp
            $table->string('identifier', 60);           // Telegram user id, or the WhatsApp number in international digits
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('label', 120)->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->unique(['company_id', 'channel', 'identifier'], 'assistant_senders_unique');
        });

        Schema::create('assistant_messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->string('channel', 20);
            $table->string('identifier', 60);
            $table->string('sender_name', 120)->nullable();
            $table->string('external_id', 120);         // the provider's message id: a redelivered message is received once
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->text('body')->nullable();
            $table->string('attachment_path')->nullable();
            $table->string('attachment_mime', 100)->nullable();
            $table->string('attachment_name')->nullable();
            $table->json('meta')->nullable();           // the provider's file reference until it is downloaded
            // received, processing, needs_info, review (waits for a reviewer), done, rejected, failed
            $table->string('status', 20)->default('received');
            $table->string('operation', 40)->nullable();
            $table->json('results')->nullable();        // documents created: [{operation, label, number, url}]
            $table->json('payload')->nullable();        // what was read from the message when a reviewer completes it
            $table->text('reply')->nullable();
            $table->text('error')->nullable();
            $table->unsignedInteger('input_tokens')->default(0);
            $table->unsignedInteger('output_tokens')->default(0);
            $table->timestamp('processed_at')->nullable();
            $table->timestamps();
            $table->unique(['company_id', 'channel', 'external_id'], 'assistant_messages_unique');
            $table->index(['company_id', 'status'], 'assistant_messages_status');
            $table->index(['company_id', 'channel', 'identifier', 'id'], 'assistant_messages_thread');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('assistant_messages');
        Schema::dropIfExists('assistant_senders');
    }
};
