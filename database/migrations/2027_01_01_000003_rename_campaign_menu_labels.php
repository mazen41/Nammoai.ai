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

        // Two distinct features both labelled "Campaigns":
        // MarketingBot WhatsApp/Telegram campaigns vs Social Media campaigns.
        DB::table("menus")->where("key", "marketing_bot_campaigns")
            ->update(["label" => "Marketing Campaigns"]);
        DB::table("menus")->where("key", "ext_social_media_campaign")
            ->update(["label" => "Social Campaigns"]);
    }

    public function down(): void
    {
        if (! Schema::hasTable("menus")) {
            return;
        }

        DB::table("menus")
            ->whereIn("key", ["marketing_bot_campaigns", "ext_social_media_campaign"])
            ->update(["label" => "Campaigns"]);
    }
};
