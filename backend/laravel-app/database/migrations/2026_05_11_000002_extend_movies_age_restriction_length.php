<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('movies', function (Blueprint $table) {
            $table->string('age_restriction', 50)->default('Bez ierobežojuma')->change();
        });
    }

    public function down(): void
    {
        // The new default has an equivalent in the original age-rating format.
        // Refuse to truncate other values that cannot fit in the old column.
        $lengthFunction = DB::getDriverName() === 'sqlite' ? 'length' : 'char_length';

        if (DB::table('movies')
            ->where('age_restriction', '!=', 'Bez ierobežojuma')
            ->whereRaw("{$lengthFunction}(age_restriction) > 10")
            ->exists()) {
            throw new \RuntimeException('Cannot shorten movies.age_restriction: values longer than 10 characters exist.');
        }

        DB::table('movies')
            ->where('age_restriction', 'Bez ierobežojuma')
            ->update(['age_restriction' => 'U']);

        Schema::table('movies', function (Blueprint $table) {
            $table->string('age_restriction', 10)->default('U')->change();
        });
    }
};
