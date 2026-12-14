<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Lookout\Services\Sources;

// A project of its own NightOwl database has its own "existing NightOwl" service, so the flag is unique per project.
return new class extends Migration
{
    public function getConnection(): string
    {
        return Sources::connectionName();
    }

    public function up(): void
    {
        Schema::connection($this->getConnection())->table('lookout_sources', function (Blueprint $table): void {
            $table->dropUnique(['existing_nightowl']);
            $table->unique(['project', 'existing_nightowl']);
        });
    }

    public function down(): void
    {
        // The old schema has room for one NightOwl service: the host's own.
        DB::connection($this->getConnection())->table('lookout_sources')->where('existing_nightowl', true)
            ->where('project', '!=', (string) config('lookout.sources.nightowl_project', 'default'))->delete();

        Schema::connection($this->getConnection())->table('lookout_sources', function (Blueprint $table): void {
            $table->dropUnique(['project', 'existing_nightowl']);
            $table->unique('existing_nightowl');
        });
    }
};
