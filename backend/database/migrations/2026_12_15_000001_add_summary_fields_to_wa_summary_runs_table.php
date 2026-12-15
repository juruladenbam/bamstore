<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('wa_summary_runs', function (Blueprint $table) {
            $table->longText('summary')->nullable()->after('status');
            $table->longText('conversation_summary')->nullable()->after('summary');
            $table->longText('order_summary')->nullable()->after('conversation_summary');
            $table->json('topics')->nullable()->after('order_summary');
        });
    }

    public function down(): void
    {
        Schema::table('wa_summary_runs', function (Blueprint $table) {
            $table->dropColumn(['summary', 'conversation_summary', 'order_summary', 'topics']);
        });
    }
};
