<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('resource_rate_schema_additions')) {
            Schema::create('resource_rate_schema_additions', function (Blueprint $table) {
                $table->string('column_name', 64)->primary();
            });
        }

        if (! Schema::hasColumn('resource_rates', 'location_id')) {
            Schema::table('resource_rates', function (Blueprint $table) {
                $table->foreignId('location_id')->nullable()->after('resource_id')->constrained('locations')->nullOnDelete();
            });
            DB::table('resource_rate_schema_additions')->insert(['column_name' => 'location_id']);
        }

        $missing = array_values(array_filter(
            ['resource_name', 'daily_rate', 'half_day_rate', 'photo_path'],
            fn (string $column) => ! Schema::hasColumn('resource_rates', $column),
        ));
        if ($missing !== []) {
            Schema::table('resource_rates', function (Blueprint $table) use ($missing) {
                foreach ($missing as $column) {
                    match ($column) {
                        'resource_name' => $table->string('resource_name', 190)->default(''),
                        'daily_rate', 'half_day_rate' => $table->decimal($column, 12, 2)->nullable(),
                        'photo_path' => $table->string('photo_path')->nullable(),
                    };
                }
            });
            DB::table('resource_rate_schema_additions')->insert(array_map(fn ($column) => ['column_name' => $column], $missing));
        }

        if (Schema::hasColumn('resource_rates', 'base_fee')) {
            DB::table('resource_rates')->whereNull('daily_rate')->update(['daily_rate' => DB::raw('base_fee')]);
        }

        if (Schema::hasTable('resources') && Schema::hasColumn('resources', 'name_model')) {
            DB::table('resource_rates')
                ->where(function ($query) {
                    $query->whereNull('resource_name')->orWhere('resource_name', '');
                })
                ->whereNotNull('resource_id')
                ->orderBy('id')
                ->chunkById(200, function ($rates) {
                    $names = DB::table('resources')->whereIn('id', $rates->pluck('resource_id')->filter())->pluck('name_model', 'id');
                    foreach ($rates as $rate) {
                        if ($names->has($rate->resource_id)) {
                            DB::table('resource_rates')->where('id', $rate->id)->update(['resource_name' => $names[$rate->resource_id]]);
                        }
                    }
                });
        }
    }

    public function down(): void
    {
        $columns = Schema::hasTable('resource_rate_schema_additions')
            ? DB::table('resource_rate_schema_additions')->pluck('column_name')->all()
            : [];
        $columns = array_values(array_filter(
            $columns,
            fn (string $column) => Schema::hasColumn('resource_rates', $column),
        ));
        if ($columns !== []) {
            Schema::table('resource_rates', function (Blueprint $table) use ($columns) {
                if (in_array('location_id', $columns, true)) $table->dropForeign(['location_id']);
                $table->dropColumn($columns);
            });
        }
        Schema::dropIfExists('resource_rate_schema_additions');
    }
};
