<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $driver = DB::getDriverName();

        if ($driver === 'sqlite') {
            DB::transaction(function (): void {
                if (DB::table('feedbacks')->whereRaw('rating IS NULL OR rating NOT BETWEEN 1 AND 5')->exists()) {
                    throw new \RuntimeException('Cannot enforce feedback rating range: existing ratings are outside 1–5.');
                }

                DB::unprepared(<<<'SQL'
                    CREATE TRIGGER IF NOT EXISTS feedbacks_rating_check_insert
                    BEFORE INSERT ON feedbacks
                    FOR EACH ROW WHEN NEW.rating IS NULL OR NEW.rating NOT BETWEEN 1 AND 5
                    BEGIN
                        SELECT RAISE(ABORT, 'feedbacks.rating must be between 1 and 5');
                    END
                    SQL);

                DB::unprepared(<<<'SQL'
                    CREATE TRIGGER IF NOT EXISTS feedbacks_rating_check_update
                    BEFORE UPDATE OF rating ON feedbacks
                    FOR EACH ROW WHEN NEW.rating IS NULL OR NEW.rating NOT BETWEEN 1 AND 5
                    BEGIN
                        SELECT RAISE(ABORT, 'feedbacks.rating must be between 1 and 5');
                    END
                    SQL);
            });

            return;
        }

        if (in_array($driver, ['mysql', 'mariadb'], true)) {
            $hasConstraint = DB::table('information_schema.TABLE_CONSTRAINTS')
                ->where('TABLE_SCHEMA', DB::getDatabaseName())
                ->where('TABLE_NAME', 'feedbacks')
                ->where('CONSTRAINT_NAME', 'feedbacks_rating_check')
                ->where('CONSTRAINT_TYPE', 'CHECK')
                ->exists();

            if (! $hasConstraint) {
                DB::statement('ALTER TABLE feedbacks ADD CONSTRAINT feedbacks_rating_check CHECK (rating >= 1.0 AND rating <= 5.0)');
            }
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'sqlite') {
            DB::unprepared('DROP TRIGGER IF EXISTS feedbacks_rating_check_insert');
            DB::unprepared('DROP TRIGGER IF EXISTS feedbacks_rating_check_update');
        }

        // On MySQL/MariaDB the constraint belongs to the original create migration.
    }
};
