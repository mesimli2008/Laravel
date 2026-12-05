<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('tasks', function (Blueprint $table): void {
            $table->string('created_by_name')->nullable();
        });

        Schema::table('projects', function (Blueprint $table): void {
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('created_by_name')->nullable();
        });

        $creators = DB::table('users')->where('role', 'employee')->get(['id', 'name']);

        if ($creators->isEmpty()) {
            $creators = DB::table('users')->get(['id', 'name']);
        }

        if ($creators->isEmpty()) {
            return;
        }

        $creatorNames = $creators->pluck('name', 'id')->all();
        $creatorIds = array_keys($creatorNames);
        shuffle($creatorIds);

        $this->assignMixedCreators('tasks', $creatorIds, $creatorNames);
        $this->assignMixedCreators('projects', $creatorIds, $creatorNames);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('projects', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('created_by');
            $table->dropColumn('created_by_name');
        });

        Schema::table('tasks', function (Blueprint $table): void {
            $table->dropColumn('created_by_name');
        });
    }

    /**
     * @param  array<int, int|string>  $creatorIds
     * @param  array<int|string, string>  $creatorNames
     */
    private function assignMixedCreators(string $tableName, array $creatorIds, array $creatorNames): void
    {
        $creatorIndex = 0;

        DB::table($tableName)->select('id')->orderBy('id')->chunkById(500, function (Collection $items) use ($tableName, $creatorIds, $creatorNames, &$creatorIndex): void {
            $itemIdsByCreator = [];

            foreach ($items as $item) {
                $creatorId = $creatorIds[$creatorIndex % count($creatorIds)];
                $creatorIndex++;
                $itemIdsByCreator[$creatorId][] = $item->id;
            }

            foreach ($itemIdsByCreator as $creatorId => $itemIds) {
                DB::table($tableName)
                    ->whereIn('id', $itemIds)
                    ->update([
                        'created_by' => $creatorId,
                        'created_by_name' => $creatorNames[$creatorId],
                    ]);
            }
        });
    }
};
