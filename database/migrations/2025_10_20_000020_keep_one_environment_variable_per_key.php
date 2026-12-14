<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * One variable per name on a resource, and one per name for its preview deployments. The parser
 * creates the variables of a compose file with firstOrCreate, a lookup and then an insert: two
 * parses at the same time (a deployment and the configuration page, a page reloaded while the
 * compose file was still loading) both found nothing and both inserted the variable. With the
 * index the second insert fails and firstOrCreate returns the row of the first.
 *
 * The copies already there go first, the table locked against writes meanwhile: of each name the
 * row changed last stays, the value the user set last. So do the rows of no resource, which no
 * screen or deployment reaches: the guards of the platform made one each time they loaded a
 * Redis database for its team (it creates its REDIS_USERNAME variable when it is loaded).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::transaction(function () {
            DB::statement('LOCK TABLE environment_variables IN SHARE ROW EXCLUSIVE MODE');
            $removed = DB::delete(<<<'SQL'
                DELETE FROM environment_variables WHERE id IN (
                    SELECT id FROM (
                        SELECT id, ROW_NUMBER() OVER (
                            PARTITION BY resourceable_type, resourceable_id, is_preview, key
                            ORDER BY updated_at DESC NULLS LAST, id DESC
                        ) AS position
                        FROM environment_variables
                        WHERE resourceable_type IS NOT NULL AND resourceable_id IS NOT NULL
                    ) AS copies
                    WHERE position > 1
                )
                SQL);
            if ($removed > 0) {
                Log::warning("Removed {$removed} copies of environment variables (the same name twice on a resource): of each name, the one changed last was kept.");
            }
            $orphans = DB::delete('DELETE FROM environment_variables WHERE resourceable_type IS NULL OR resourceable_id IS NULL');
            if ($orphans > 0) {
                Log::warning("Removed {$orphans} environment variables of no resource.");
            }
            Schema::table('environment_variables', function (Blueprint $table) {
                $table->unique(['resourceable_type', 'resourceable_id', 'is_preview', 'key'], 'environment_variables_one_per_key');
            });
        });
    }

    public function down(): void
    {
        Schema::table('environment_variables', function (Blueprint $table) {
            $table->dropUnique('environment_variables_one_per_key');
        });
    }
};
