<?php

namespace Tests\Feature;

use App\Modules\Auth\Models\User;
use App\Modules\Profile\Models\Agency;
use App\Modules\Profile\Models\AgencyMembership;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsWorld;
use Tests\TestCase;

/** Agence : création à l'inscription, fiche, équipe et contrôle d'accès. */
class AgencyTest extends TestCase
{
    use BuildsWorld, RefreshDatabase;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();
        $this->owner = $this->makeUser('agence');
    }

    private function agency(?User $owner = null): Agency
    {
        $id = $this->as($owner ?? $this->owner)->postJson('/api/v1/agencies', ['name' => 'Froid Services'])
            ->assertCreated()->json('data.id');

        return Agency::findOrFail($id);
    }

    private function as(User $user): static
    {
        return $this->actingAs($user, 'sanctum');
    }

    public function test_l_inscription_cree_l_agence_et_son_administrateur(): void
    {
        $adresse = str_repeat('Rue ', 100);
        $this->postJson('/api/v1/auth/register', [
            'name' => 'Responsable', 'email' => 'agence@test.local', 'phone' => '+237690000000',
            'password' => 'Passw0rd!123', 'password_confirmation' => 'Passw0rd!123', 'role' => 'agence',
            'agency_name' => 'Dépann Express', 'address' => $adresse, 'description' => 'Froid et climatisation',
        ])->assertCreated();

        $user = User::where('email', 'agence@test.local')->sole();
        $this->as($user)->getJson('/api/v1/my-agency')->assertOk()
            ->assertJsonPath('data.name', 'Dépann Express')
            ->assertJsonPath('data.address', trim($adresse))
            ->assertJsonPath('data.description', 'Froid et climatisation')
            ->assertJsonPath('data.contact_email', 'agence@test.local')
            ->assertJsonPath('data.contact_phone', '+237690000000')
            ->assertJsonPath('data.members.0.pivot.role', 'admin');
    }

    public function test_les_autres_inscriptions_ne_creent_pas_d_agence(): void
    {
        $this->postJson('/api/v1/auth/register', [
            'name' => 'Client', 'email' => 'client@test.local', 'password' => 'Passw0rd!123',
            'password_confirmation' => 'Passw0rd!123', 'role' => 'client', 'agency_name' => 'Ignorée',
        ])->assertCreated();
        $this->assertSame(0, Agency::count());
    }

    public function test_le_profil_complete_cree_puis_met_a_jour_l_agence(): void
    {
        $this->as($this->owner)->putJson('/api/v1/auth/profile', ['agency_name' => 'Première'])->assertOk();
        $this->as($this->owner)->putJson('/api/v1/auth/profile', ['agency_name' => 'Seconde', 'address' => 'Akwa'])->assertOk();

        $this->assertSame(['Seconde', 'Akwa'], [Agency::sole()->name, Agency::sole()->address]);
    }

    public function test_la_fiche_enregistre_les_coordonnees_et_permet_de_les_effacer(): void
    {
        $agency = $this->agency();
        $this->as($this->owner)->putJson("/api/v1/agencies/{$agency->id}", [
            'name' => 'Nouveau nom', 'email' => 'contact@test.local', 'phone' => '+237690000000', 'address' => 'Bonapriso',
        ])->assertOk()->assertJsonPath('data.contact_email', 'contact@test.local')->assertJsonPath('data.contact_phone', '+237690000000');
        $this->assertSame('Nouveau nom', $this->owner->fresh()->meta['agency_name']);

        $this->as($this->owner)->putJson("/api/v1/agencies/{$agency->id}", ['phone' => null])->assertOk();
        $this->assertNull($agency->fresh()->contact_phone);
        $this->assertSame('contact@test.local', $agency->fresh()->contact_email);
        $this->as($this->owner)->putJson("/api/v1/agencies/{$agency->id}", ['name' => null])->assertStatus(422);
    }

    public function test_seul_un_compte_agence_cree_une_agence_et_une_seule(): void
    {
        foreach (['client', 'technicien'] as $role) {
            $this->as($this->makeUser($role))->postJson('/api/v1/agencies', ['name' => 'X'])->assertForbidden();
        }
        $this->agency();
        $this->as($this->owner)->postJson('/api/v1/agencies', ['name' => 'Seconde'])->assertStatus(422);
        $this->assertSame(1, Agency::count());
    }

    public function test_l_equipe_n_est_lisible_que_par_ses_membres_et_sans_donnees_personnelles(): void
    {
        $agency = $this->agency();
        $technicien = $this->makeUser('technicien');
        $this->as($this->owner)->postJson("/api/v1/agencies/{$agency->id}/members", ['user_id' => $technicien->id])->assertCreated()
            ->assertJsonMissingPath('data.user.email');

        foreach ([$this->makeUser('client'), $this->makeUser('technicien'), $this->makeUser('agence')] as $etranger) {
            $this->as($etranger)->getJson("/api/v1/agencies/{$agency->id}")->assertForbidden();
            $this->as($etranger)->getJson("/api/v1/agencies/{$agency->id}/members")->assertForbidden();
            $this->as($etranger)->getJson('/api/v1/agencies')->assertForbidden();
        }
        foreach ([$this->owner, $technicien, $this->makeUser('admin')] as $autorise) {
            $this->as($autorise)->getJson("/api/v1/agencies/{$agency->id}/members")->assertOk()->assertJsonCount(2, 'data')
                ->assertJsonMissingPath('data.0.user.email')->assertJsonMissingPath('data.0.user.phone')->assertJsonMissingPath('data.0.user.meta');
            $this->as($autorise)->getJson("/api/v1/agencies/{$agency->id}")->assertOk()->assertJsonMissingPath('data.members.0.email');
        }
        $this->as($technicien)->getJson('/api/v1/my-agency')->assertOk()->assertJsonPath('data.id', $agency->id)
            ->assertJsonMissingPath('data.members.0.email');
        $this->as($this->makeUser('admin'))->getJson('/api/v1/agencies')->assertOk()->assertJsonPath('total', 1);
    }

    public function test_seul_un_technicien_actif_peut_etre_rattache(): void
    {
        $agency = $this->agency();
        foreach ([$this->makeUser('client'), $this->makeUser('agence'), $this->makeUser('technicien', ['is_active' => false])] as $refuse) {
            $this->as($this->owner)->postJson("/api/v1/agencies/{$agency->id}/members", ['user_id' => $refuse->id])->assertStatus(422);
        }
        $this->as($this->makeUser('agence'))->postJson("/api/v1/agencies/{$agency->id}/members", ['user_id' => $this->makeUser('technicien')->id])->assertForbidden();
        $this->assertSame(1, AgencyMembership::count());
    }

    public function test_un_administrateur_delegue_ne_peut_evincer_le_titulaire(): void
    {
        $agency = $this->agency();
        $delegue = $this->makeUser('technicien');
        $this->as($this->owner)->postJson("/api/v1/agencies/{$agency->id}/members", ['user_id' => $delegue->id, 'role' => 'admin'])->assertCreated();

        $this->as($delegue)->deleteJson("/api/v1/agencies/{$agency->id}/members/{$this->owner->id}")->assertStatus(422);
        $this->as($this->owner)->deleteJson("/api/v1/agencies/{$agency->id}/members/{$delegue->id}")->assertOk();
        $this->assertSame([$this->owner->id], AgencyMembership::pluck('user_id')->all());
    }

    public function test_la_migration_regularise_les_comptes_existants_une_seule_fois(): void
    {
        $this->owner->forceFill(['meta' => ['agency_name' => 'Ancienne', 'address' => 'Deïdo']])->save();
        $sansNom = $this->makeUser('agence');
        $client = $this->makeUser('client');
        $client->forceFill(['meta' => ['agency_name' => 'Intrus']])->save();

        $migration = require database_path('migrations/2026_12_29_200000_create_missing_agencies.php');
        $migration->up();
        $migration->up();

        $agency = Agency::sole();
        $this->assertSame(['Ancienne', 'Deïdo', $this->owner->email], [$agency->name, $agency->address, $agency->contact_email]);
        $this->assertTrue($agency->isAdmin($this->owner->id));
        $this->assertFalse(AgencyMembership::whereIn('user_id', [$sansNom->id, $client->id])->exists());
    }
}
