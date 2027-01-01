<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable("menus")) {
            return;
        }

        $socialId = DB::table("menus")->where("key", "ext_social_media_dropdown")->value("id");

        if ($socialId) {
            DB::table("menus")
                ->whereIn("key", [
                    "ext_social_media_agent_agents",
                    "ext_social_media_agent_agents_archived_posts",
                    "ext_social_media_agent_analytics",
                    "ext_social_media_agent_chat",
                ])
                ->update(["parent_id" => $socialId, "is_active" => true]);
        }

        DB::table("menus")
            ->whereIn("key", [
                "ext_social_media_agent_dropdown",
                "ext_social_media_agent_dashboard",
                "ext_social_media_agent_calendar",
                "ext_social_media_agent_accounts",
                "ai_social_media_extension",
                "scheduled_posts_extension",
                "social_media_agent_chat_settings_extension",
                "salla",
            ])
            ->update(["is_active" => false]);

        $labels = [
            "ext_social_media_agent_agents" => "Social Agents",
            "ext_social_media_agent_agents_archived_posts" => "Agent History",
            "ext_social_media_agent_analytics" => "Social Analytics",
            "ext_social_media_agent_chat" => "Agent Chat",
            "admin_salla" => "Salla Store",
            "marketing_bot_campaigns_whatsapp" => "WhatsApp Campaigns",
            "marketing_bot_campaigns_telegram" => "Telegram Campaigns",
            "marketing_bot_telegram" => "Telegram Contacts",
            "marketing_bot_whatsapp" => "WhatsApp Contacts",
            "marketing_bot_admin_settings" => "Marketing Bot Admin Settings",
        ];

        foreach ($labels as $key => $label) {
            DB::table("menus")->where("key", $key)->update(["label" => $label]);
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable("menus")) {
            return;
        }

        $agentId = DB::table("menus")->where("key", "ext_social_media_agent_dropdown")->value("id");

        if ($agentId) {
            DB::table("menus")
                ->whereIn("key", [
                    "ext_social_media_agent_agents",
                    "ext_social_media_agent_agents_archived_posts",
                    "ext_social_media_agent_analytics",
                    "ext_social_media_agent_chat",
                ])
                ->update(["parent_id" => $agentId]);
        }

        DB::table("menus")
            ->whereIn("key", [
                "ext_social_media_agent_dropdown",
                "ext_social_media_agent_dashboard",
                "ext_social_media_agent_calendar",
                "ext_social_media_agent_accounts",
                "social_media_agent_chat_settings_extension",
            ])
            ->update(["is_active" => true]);
    }
};
