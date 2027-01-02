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

        // Canonical hub: Integrations & Channels.
        DB::table("menus")->where("key", "integration")->update([
            "route"     => "dashboard.user.integrations.index",
            "label"     => "Integrations & Channels",
            "is_active" => true,
        ]);

        // Duplicate Platforms page entry.
        DB::table("menus")->where("key", "ext_social_media_platform")->update([
            "is_active" => false,
        ]);

        // Any other menu row still pointing at a duplicate page.
        DB::table("menus")
            ->whereIn("route", [
                "dashboard.user.integration.index",
                "dashboard.user.social-media.platforms",
            ])
            ->where("key", "!=", "integration")
            ->update(["is_active" => false]);
    }

    public function down(): void
    {
        if (! Schema::hasTable("menus")) {
            return;
        }

        DB::table("menus")->where("key", "integration")->update([
            "route" => "dashboard.user.integration.index",
            "label" => "Integration",
        ]);
        DB::table("menus")->where("key", "ext_social_media_platform")->update([
            "is_active" => true,
        ]);
    }
};
