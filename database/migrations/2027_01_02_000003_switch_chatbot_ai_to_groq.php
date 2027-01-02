<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Switch chatbot chat to Groq (openai/gpt-oss-120b).
 *
 * Gemini free tier is blocked for this project (403 billing) and
 * OpenAI/DeepSeek keys are invalid. Groq is OpenAI-compatible and
 * answers Arabic well. The Groq API key itself is NOT in this
 * migration/repo — it is stored only in app_settings on the server.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('ext_chatbots')) {
            DB::table('ext_chatbots')
                ->whereIn('title', ['بوت نمو التجريبي', 'بوت كوكي التجريبي', 'nammoaiBots'])
                ->update(['ai_model' => 'openai/gpt-oss-120b']);
        }

        if (Schema::hasTable('app_settings')) {
            foreach ([
                'default_external_chatbot_engine' => 'groq',
                'groq_default_model'              => 'openai/gpt-oss-120b',
            ] as $key => $value) {
                DB::table('app_settings')->updateOrInsert(['key' => $key], ['value' => $value]);
            }
        }

        if (Schema::hasTable('plans')) {
            foreach (DB::table('plans')->where('name', 'besic')->get() as $plan) {
                $models = json_decode($plan->ai_models ?? '{}', true) ?: [];
                $models['groq']['openai/gpt-oss-120b'] = ['credit' => 100000, 'isUnlimited' => true];
                $models['groq']['openai/gpt-oss-20b'] = ['credit' => 100000, 'isUnlimited' => true];

                DB::table('plans')->where('id', $plan->id)->update([
                    'ai_models'        => json_encode($models),
                    'default_ai_model' => 'openai/gpt-oss-120b',
                ]);
            }
        }

        if (Schema::hasTable('users') && Schema::hasColumn('users', 'entity_credits')) {
            foreach (DB::table('users')->whereIn('email', ['koky-flow@ai.nammoai.com'])->orWhere('id', 1)->get() as $user) {
                $credits = json_decode($user->entity_credits ?? '{}', true) ?: [];
                $credits['groq']['openai/gpt-oss-120b'] = ['credit' => 100000, 'isUnlimited' => true];
                $credits['groq']['openai/gpt-oss-20b'] = ['credit' => 100000, 'isUnlimited' => true];

                DB::table('users')->where('id', $user->id)->update([
                    'entity_credits' => json_encode($credits),
                ]);
            }
        }

        if (Schema::hasTable('entities')) {
            foreach ([
                'openai/gpt-oss-120b' => 'Groq GPT-OSS 120B',
                'openai/gpt-oss-20b'  => 'Groq GPT-OSS 20B',
            ] as $key => $title) {
                DB::table('entities')->updateOrInsert(
                    ['key' => $key],
                    ['title' => $title, 'selected_title' => $title, 'engine' => 'groq', 'status' => 'enabled', 'updated_at' => now()]
                );
            }
        }

        // Admin settings menu item, mirroring Deepseek's row.
        if (Schema::hasTable('menus')) {
            $exists = DB::table('menus')->where('key', 'api_integration_groq')->exists();
            $template = DB::table('menus')->where('key', 'api_integration_deepseek')->first();

            if (! $exists && $template) {
                $row = (array) $template;
                unset($row['id']);
                $row['key'] = 'api_integration_groq';
                $row['route'] = 'dashboard.admin.settings.groq';
                $row['label'] = 'Groq';
                if (array_key_exists('active_condition', $row)) {
                    $row['active_condition'] = json_encode(['dashboard.admin.settings.groq']);
                }
                DB::table('menus')->insert($row);
            }
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('app_settings')) {
            DB::table('app_settings')
                ->where('key', 'default_external_chatbot_engine')
                ->update(['value' => 'gemini']);
        }
    }
};
