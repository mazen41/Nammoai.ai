<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        // Both plans carried placeholder junk ("sdfgsdfg") shown on pricing page.
        DB::table('plans')->where('features', 'sdfgsdfg')->update([
            'features' => 'AI Chatbot,Social Media Management,WhatsApp and Messenger Bot,Arabic and English Support,AI Content Generation',
        ]);
    }

    public function down(): void
    {
        // No rollback: previous value was placeholder junk.
    }
};
