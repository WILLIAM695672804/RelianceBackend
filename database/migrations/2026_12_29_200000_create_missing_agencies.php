<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Jusqu'au 29 décembre 2026, l'inscription d'une agence ne gardait son nom que dans les métadonnées du
 * compte : l'agence n'existait pas. Un compte sans nom d'agence la créera depuis son espace.
 */
return new class extends Migration
{
    public function up(): void
    {
        // L'inscription accepte 500 caractères.
        Schema::table('agencies', fn (Blueprint $table) => $table->string('address', 500)->nullable()->change());

        DB::table('users')
            ->whereNull('deleted_at')
            ->whereRaw("COALESCE(TRIM(meta->>'agency_name'), '') <> ''")
            ->whereExists(fn ($q) => $q->from('model_has_roles')->join('roles', 'roles.id', '=', 'model_has_roles.role_id')
                ->whereColumn('model_has_roles.model_id', 'users.id')->where('roles.name', 'agence'))
            ->whereNotExists(fn ($q) => $q->from('agency_memberships')->whereColumn('user_id', 'users.id')->where('role', 'admin'))
            ->orderBy('id')->get(['id', 'email', 'phone', 'meta', 'created_at'])
            ->each(function ($user) {
                $meta = json_decode($user->meta, true);
                $id = (string) Str::uuid();
                DB::table('agencies')->insert([
                    'id' => $id,
                    'name' => mb_substr(trim($meta['agency_name']), 0, 255),
                    'description' => $meta['description'] ?? null,
                    'address' => isset($meta['address']) ? mb_substr($meta['address'], 0, 500) : null,
                    'contact_email' => $user->email,
                    'contact_phone' => $user->phone,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
                DB::table('agency_memberships')->insert([
                    'id' => (string) Str::uuid(),
                    'agency_id' => $id,
                    'user_id' => $user->id,
                    'role' => 'admin',
                    'joined_at' => $user->created_at ?? now(),
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            });
    }

    /** Les agences créées ne se distinguent plus des autres : rien n'est retiré. */
    public function down(): void
    {
    }
};
