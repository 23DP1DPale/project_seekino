<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const ALLOWED_RATINGS = '1, 1.5, 2, 2.5, 3, 3.5, 4, 4.5, 5';

    public function up(): void
    {
        $driver = DB::getDriverName();
        $ratings = self::ALLOWED_RATINGS;

        if ($driver === 'sqlite') {
            DB::transaction(function () use ($ratings): void {
                $this->ensureExistingRatingsAreValid();

                DB::unprepared(<<<SQL
                    CREATE TRIGGER IF NOT EXISTS feedbacks_rating_step_insert
                    BEFORE INSERT ON feedbacks
                    FOR EACH ROW WHEN NEW.rating IS NULL OR NEW.rating NOT IN ($ratings)
                    BEGIN
                        SELECT RAISE(ABORT, 'feedbacks.rating must be between 1 and 5 in steps of 0.5');
                    END
                    SQL);

                DB::unprepared(<<<SQL
                    CREATE TRIGGER IF NOT EXISTS feedbacks_rating_step_update
                    BEFORE UPDATE ON feedbacks
                    FOR EACH ROW WHEN NEW.rating IS NULL OR NEW.rating NOT IN ($ratings)
                    BEGIN
                        SELECT RAISE(ABORT, 'feedbacks.rating must be between 1 and 5 in steps of 0.5');
                    END
                    SQL);
            });

            return;
        }

        if (in_array($driver, ['mysql', 'mariadb'], true)) {
            $this->ensureExistingRatingsAreValid();

            // DECIMAL(2,1) can round incoming SQL values before CHECK evaluates them.
            // The API validates the original input before sending it to the database.
            DB::statement("ALTER TABLE feedbacks ADD CONSTRAINT feedbacks_rating_step_check CHECK (rating IS NOT NULL AND rating IN ($ratings))");

            return;
        }

        throw new RuntimeException("Unsupported driver for feedback rating validation: $driver");
    }

    public function down(): void
    {
        $driver = DB::getDriverName();

        if ($driver === 'sqlite') {
            DB::transaction(function (): void {
                DB::unprepared('DROP TRIGGER IF EXISTS feedbacks_rating_step_insert');
                DB::unprepared('DROP TRIGGER IF EXISTS feedbacks_rating_step_update');
            });

            return;
        }

        if (in_array($driver, ['mysql', 'mariadb'], true)) {
            $drop = DB::connection()->isMaria() ? 'DROP CONSTRAINT' : 'DROP CHECK';
            DB::statement("ALTER TABLE feedbacks $drop feedbacks_rating_step_check");
        }
    }

    private function ensureExistingRatingsAreValid(): void
    {
        $ratings = self::ALLOWED_RATINGS;

        if (DB::table('feedbacks')->whereRaw("rating IS NULL OR rating NOT IN ($ratings)")->exists()) {
            throw new RuntimeException('Cannot enforce feedback rating step: existing ratings are outside the allowed values.');
        }
    }
};
