<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('agency_invitations', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('agency_id')->constrained('agencies')->cascadeOnDelete();
            // Nul tant qu'aucun compte de technicien ne correspond au contact saisi.
            $table->foreignUuid('technician_id')->nullable()->constrained('users')->cascadeOnDelete();
            $table->foreignUuid('invited_by')->nullable()->constrained('users')->nullOnDelete();
            // Courriel en minuscules ou téléphone tel que saisi ; nul si choisi dans l'annuaire.
            $table->string('contact')->nullable();
            $table->string('role', 20)->default('member');
            $table->string('status', 20)->default('pending');
            $table->timestamp('expires_at');
            $table->timestamp('responded_at')->nullable();
            $table->timestamps();

            $table->index(['technician_id', 'status']);
            $table->index(['agency_id', 'status']);
            $table->index('contact');
        });

        // Une agence n'est présentée aux clients qu'après validation par l'administrateur.
        Schema::table('agencies', fn (Blueprint $table) => $table->timestamp('validated_at')->nullable());
    }

    public function down(): void
    {
        Schema::table('agencies', fn (Blueprint $table) => $table->dropColumn('validated_at'));
        Schema::dropIfExists('agency_invitations');
    }
};
