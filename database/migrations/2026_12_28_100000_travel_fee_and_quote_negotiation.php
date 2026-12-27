<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Transport figé à l'envoi de la demande au technicien ; contre-proposition du client sur un devis. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('proposals', function (Blueprint $table) {
            $table->decimal('travel_fee', 12, 2)->default(0);
        });
        Schema::table('quotes', function (Blueprint $table) {
            $table->decimal('counter_amount', 12, 2)->nullable();
            $table->string('counter_message', 500)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('proposals', fn (Blueprint $table) => $table->dropColumn('travel_fee'));
        Schema::table('quotes', fn (Blueprint $table) => $table->dropColumn(['counter_amount', 'counter_message']));
    }
};
