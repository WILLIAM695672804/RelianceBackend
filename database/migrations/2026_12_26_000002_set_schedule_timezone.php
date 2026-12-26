<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Les horaires et absences sont saisis en heure du Cameroun, mais les plannings étaient créés
 * en UTC : le rapprochement les appliquait avec une heure de retard. Aucun écran ne permet de choisir le
 * fuseau : « UTC » n'est donc jamais un choix du technicien.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('schedules', fn ($table) => $table->string('tz')->default('Africa/Douala')->change());
        DB::table('schedules')->where('tz', 'UTC')->update(['tz' => 'Africa/Douala']);
    }

    public function down(): void
    {
        // Les lignes corrigées ne se distinguent plus : seule la valeur par défaut est rétablie.
        Schema::table('schedules', fn ($table) => $table->string('tz')->default('UTC')->change());
    }
};
