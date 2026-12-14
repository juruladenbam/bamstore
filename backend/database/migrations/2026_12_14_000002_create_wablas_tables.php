<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('wa_monitored_groups', function (Blueprint $table) {
            $table->id();
            $table->string('group_id')->unique();
            $table->string('name')->nullable();
            $table->boolean('is_active')->default(false);
            $table->json('product_ids')->nullable();
            $table->timestamp('last_seen_at')->nullable();
            $table->timestamps();
        });

        Schema::create('wa_messages', function (Blueprint $table) {
            $table->id();
            $table->string('wablas_message_id')->unique();
            $table->string('group_id')->nullable()->index();
            $table->string('group_name')->nullable();
            $table->string('sender_phone')->nullable()->index();
            $table->string('sender_name')->nullable();
            $table->string('message_type')->default('text');
            $table->longText('body')->nullable();
            $table->string('media_url', 2048)->nullable();
            $table->boolean('is_from_me')->default(false);
            $table->timestamp('sent_at')->nullable()->index();
            $table->longText('raw_payload')->nullable();
            $table->timestamps();

            $table->index(['group_id', 'sent_at']);
        });

        Schema::create('wa_summary_runs', function (Blueprint $table) {
            $table->id();
            $table->date('summary_date')->index();
            $table->string('group_id')->nullable()->index();
            $table->string('status')->default('pending')->index();
            $table->string('trigger')->default('schedule');
            $table->string('ai_provider')->nullable();
            $table->string('ai_model')->nullable();
            $table->string('prompt_version')->nullable();
            $table->integer('message_count')->default(0);
            $table->json('token_usage')->nullable();
            $table->longText('redaction_map')->nullable();
            $table->text('error')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
        });

        Schema::create('wa_order_candidates', function (Blueprint $table) {
            $table->id();
            $table->foreignId('summary_run_id')->nullable()->constrained('wa_summary_runs')->nullOnDelete();
            $table->string('group_id')->nullable()->index();
            $table->string('group_name')->nullable();
            $table->date('candidate_date')->nullable()->index();
            $table->string('checkout_name')->nullable();
            $table->string('phone_number')->nullable()->index();
            $table->string('qobilah')->nullable();
            $table->string('payment_method')->nullable();
            $table->string('format_source')->nullable();
            $table->decimal('confidence', 5, 2)->nullable();
            $table->string('status')->default('needs_review')->index();
            $table->text('notes')->nullable();
            $table->text('excerpt')->nullable();
            $table->json('source_message_ids')->nullable();
            $table->text('ai_notes')->nullable();
            $table->longText('raw_ai_json')->nullable();
            $table->boolean('duplicate_flag')->default(false);
            $table->string('duplicate_reason')->nullable();
            $table->foreignId('duplicate_of_candidate_id')->nullable()->constrained('wa_order_candidates')->nullOnDelete();
            $table->foreignId('duplicate_of_order_id')->nullable()->constrained('orders')->nullOnDelete();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->foreignId('imported_order_id')->nullable()->unique()->constrained('orders')->nullOnDelete();
            $table->text('import_error')->nullable();
            $table->timestamp('rolled_back_at')->nullable();
            $table->timestamps();
        });

        Schema::create('wa_order_candidate_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('candidate_id')->constrained('wa_order_candidates')->cascadeOnDelete();
            $table->foreignId('product_id')->nullable()->constrained('products')->nullOnDelete();
            $table->string('sku')->nullable();
            $table->string('matched_name')->nullable();
            $table->string('recipient_name')->nullable();
            $table->integer('quantity')->default(1);
            $table->decimal('price_hint', 12, 2)->nullable();
            $table->json('variant_ids')->nullable();
            $table->json('variant_labels')->nullable();
            $table->decimal('confidence', 5, 2)->nullable();
            $table->string('resolution_status')->default('needs_review');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('wa_order_candidate_items');
        Schema::dropIfExists('wa_order_candidates');
        Schema::dropIfExists('wa_summary_runs');
        Schema::dropIfExists('wa_messages');
        Schema::dropIfExists('wa_monitored_groups');
    }
};
