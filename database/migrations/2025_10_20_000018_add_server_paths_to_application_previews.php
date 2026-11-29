<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What the deployments of a preview of a Docker Compose application mounted inside the directory
 * of the application (the paths with -pr-N the parser gives it), removed with the preview.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('application_previews', function (Blueprint $table) {
            $table->json('server_paths')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('application_previews', function (Blueprint $table) {
            $table->dropColumn('server_paths');
        });
    }
};
