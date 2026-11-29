<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The SSH host keys each application trusted on first use (known_hosts lines), for Git hosts
 * whose keys are not pinned: deployments refuse such a host when its key changes, on any server.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('applications', function (Blueprint $table) {
            $table->text('git_known_hosts')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('applications', function (Blueprint $table) {
            $table->dropColumn('git_known_hosts');
        });
    }
};
