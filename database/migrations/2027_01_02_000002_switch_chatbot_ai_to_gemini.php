<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Switch the chatbot AI provider to Gemini.
 *
 * OpenAI/DeepSeek keys on this install are invalid and no xAI (Grok)
 * key is stored, so chat + embeddings move to Gemini
 * (gemini-2.5-flash + gemini-embedding-001). Existing trained vectors
 * from another embedding model are cleared so bots retrain cleanly
 * instead of comparing vectors across models/dimensions.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('ext_chatbots')) {
            DB::table('ext_chatbots')
                ->whereIn('title', ['بوت نمو التجريبي', 'بوت كوكي التجريبي', 'nammoaiBots'])
                ->update(['ai_model' => 'gemini-2.5-flash']);

            DB::table('ext_chatbots')->update(['ai_embedding_model' => 'gemini-embedding-001']);
        }

        if (Schema::hasTable('ext_chatbot_embeddings')) {
            // Vectors trained with OpenAI embeddings are not comparable
            // with Gemini query vectors; force a clean retrain.
            DB::table('ext_chatbot_embeddings')
                ->whereNotNull('embedding')
                ->update(['embedding' => null, 'trained_at' => null]);
        }

        if (Schema::hasTable('app_settings')) {
            foreach ([
                'default_external_chatbot_engine' => 'gemini',
                'gemini_default_model'            => 'gemini-2.5-flash',
            ] as $key => $value) {
                DB::table('app_settings')->updateOrInsert(['key' => $key], ['value' => $value]);
            }
        }

        // Plan gating: besic subscribers may use the Gemini chat +
        // embedding models without a separate credit purchase.
        if (Schema::hasTable('plans')) {
            foreach (DB::table('plans')->where('name', 'besic')->get() as $plan) {
                $models = json_decode($plan->ai_models ?? '{}', true) ?: [];
                $models['gemini']['gemini-2__5-flash'] = ['credit' => 100000, 'isUnlimited' => true];
                $models['gemini']['gemini-embedding-001'] = ['credit' => 100000, 'isUnlimited' => true];

                DB::table('plans')->where('id', $plan->id)->update([
                    'ai_models'        => json_encode($models),
                    'default_ai_model' => 'gemini-2.5-flash',
                ]);
            }
        }

        // Existing test/admin users: grant the new Gemini models so
        // credit checks pass immediately (admin already unlimited on
        // every other Gemini model; Koky Flow is the besic test user).
        if (Schema::hasTable('users') && Schema::hasColumn('users', 'entity_credits')) {
            foreach (DB::table('users')->whereIn('email', ['koky-flow@ai.nammoai.com'])->orWhere('id', 1)->get() as $user) {
                $credits = json_decode($user->entity_credits ?? '{}', true) ?: [];
                $credits['gemini']['gemini-2__5-flash'] = ['credit' => 100000, 'isUnlimited' => true];
                $credits['gemini']['gemini-embedding-001'] = ['credit' => 100000, 'isUnlimited' => true];

                DB::table('users')->where('id', $user->id)->update([
                    'entity_credits' => json_encode($credits),
                ]);
            }
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('app_settings')) {
            DB::table('app_settings')
                ->where('key', 'default_external_chatbot_engine')
                ->update(['value' => 'openai']);
        }
    }
};
