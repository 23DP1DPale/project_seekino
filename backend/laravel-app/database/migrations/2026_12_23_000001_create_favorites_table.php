<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('favorites', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_unicode_ci';

            $table->bigInteger('id', true);
            $table->bigInteger('user');
            $table->bigInteger('movie');
            $table->timestamps();

            $table->foreign('user')->references('id')->on('users')->cascadeOnDelete();
            $table->foreign('movie')->references('id')->on('movies')->cascadeOnDelete();
            $table->unique(['user', 'movie']);
            $table->index('movie');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('favorites');
    }
};
