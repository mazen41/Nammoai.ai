<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable("settings_two") && Schema::hasColumn("settings_two", "languages_default")) {
            DB::table("settings_two")->update(["languages_default" => "ar"]);
        }
    }

    public function down(): void
    {
        if (Schema::hasTable("settings_two") && Schema::hasColumn("settings_two", "languages_default")) {
            DB::table("settings_two")->update(["languages_default" => "en"]);
        }
    }
};
