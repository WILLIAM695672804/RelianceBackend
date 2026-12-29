<?php

namespace Tests\Feature;

use App\Modules\Auth\Models\User;
use App\Modules\Matching\Services\MatchingService;
use App\Modules\Notification\Models\Notification;
use App\Modules\Profile\Models\Agency;
use App\Modules\Profile\Models\AgencyInvitation;
use App\Modules\Profile\Models\AgencyMembership;
use App\Notifications\InvitationAgence;
use App\Notifications\NotificationParCourriel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification as Courriels;
use Tests\Concerns\BuildsWorld;
use Tests\TestCase;

/** Rattachement d'un technicien : invitation, confirmation, départ et mention de l'agence. */
class AgencyInvitationTest extends TestCase
{
    use BuildsWorld, RefreshDatabase;

    private User $owner;
    private Agency $agency;
    private User $tech;

    protected function setUp(): void
    {
        parent::setUp();
        Courriels::fake();
        $this->seedRoles();
        $this->owner = $this->makeUser('agence');
        $this->agency = Agency::createFor($this->owner, ['name' => 'Froid Services']);
        $this->tech = $this->makeTechnician();
    }

    private function as(User $user): static
    {
        return $this->actingAs($user, 'sanctum');
    }

    private function invite(array $body, ?Agency $agency = null, ?User $by = null)
    {
        return $this->as($by ?? $this->owner)->postJson('/api/v1/agencies/' . ($agency ?? $this->agency)->id . '/invitations', $body);
    }

    private function invitationFor(User $tech): string
    {
        return $this->invite(['user_id' => $tech->id])->assertCreated()->json('data.id');
    }

    public function test_le_technicien_n_est_membre_qu_apres_son_acceptation(): void
    {
        $id = $this->invitationFor($this->tech);
        $this->assertFalse($this->agency->hasMember($this->tech->id));
        $this->assertSame('agency_invitation', Notification::where('user_id', $this->tech->id)->sole()->payload['type']);
        Courriels::assertSentTo($this->tech, NotificationParCourriel::class);

        $this->as($this->tech)->getJson('/api/v1/agency-invitations')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.agency.name', 'Froid Services');
        $this->as($this->tech)->postJson("/api/v1/agency-invitations/{$id}/accept")->assertOk();

        $this->assertTrue($this->agency->hasMember($this->tech->id));
        $this->assertSame('agency_invitation_accepted', Notification::where('user_id', $this->owner->id)->sole()->payload['type']);
        $this->as($this->tech)->getJson('/api/v1/agency-invitations')->assertJsonCount(0, 'data');
        $this->as($this->tech)->postJson("/api/v1/agency-invitations/{$id}/accept")->assertStatus(422);
        $this->assertSame(2, AgencyMembership::count());
    }

    public function test_l_ancienne_route_d_ajout_direct_demande_aussi_confirmation(): void
    {
        $this->as($this->owner)->postJson("/api/v1/agencies/{$this->agency->id}/members", ['user_id' => $this->tech->id])->assertCreated();
        $this->assertFalse($this->agency->hasMember($this->tech->id));
        $this->assertSame(1, AgencyInvitation::count());
    }

    public function test_refus_annulation_et_expiration(): void
    {
        $refusee = $this->invitationFor($this->tech);
        $this->as($this->tech)->postJson("/api/v1/agency-invitations/{$refusee}/decline")->assertOk();
        $this->as($this->tech)->postJson("/api/v1/agency-invitations/{$refusee}/accept")->assertStatus(422);
        $this->assertSame('agency_invitation_declined', Notification::where('user_id', $this->owner->id)->sole()->payload['type']);

        $this->travel(1)->minutes();
        $annulee = $this->invitationFor($this->tech);
        $this->as($this->owner)->deleteJson("/api/v1/agencies/{$this->agency->id}/invitations/{$annulee}")->assertOk();
        $this->as($this->tech)->postJson("/api/v1/agency-invitations/{$annulee}/accept")->assertStatus(422);

        $expiree = $this->invitationFor($this->tech);
        $this->travel(15)->days();
        $this->as($this->tech)->getJson('/api/v1/agency-invitations')->assertJsonCount(0, 'data');
        $this->as($this->tech)->postJson("/api/v1/agency-invitations/{$expiree}/accept")->assertStatus(422);
        $this->as($this->owner)->getJson("/api/v1/agencies/{$this->agency->id}/invitations")->assertOk()
            ->assertJsonPath('data.0.status', 'expired')->assertJsonPath('data.1.status', 'declined')->assertJsonCount(2, 'data');
        $this->invitationFor($this->tech);
        $this->assertFalse($this->agency->hasMember($this->tech->id));
    }

    public function test_une_invitation_en_attente_n_est_pas_doublee(): void
    {
        $this->invitationFor($this->tech);
        $this->invite(['user_id' => $this->tech->id])->assertStatus(422);
        $this->invite(['contact' => $this->tech->email])->assertStatus(422);
        $this->assertSame(1, AgencyInvitation::count());
    }

    public function test_invitation_par_courriel_ou_telephone_sans_reveler_le_titulaire(): void
    {
        $this->tech->forceFill(['phone' => '+237 6 90 00 00 01'])->save();
        $r = $this->invite(['contact' => '690000001'])->assertCreated()->assertJsonPath('data.technician', null)->assertJsonPath('data.contact', '690000001');
        $this->as($this->tech)->getJson('/api/v1/agency-invitations')->assertJsonCount(1, 'data');

        // Même réponse, que le compte existe ou non.
        $inconnu = $this->invite(['contact' => 'inconnu@test.local'])->assertCreated();
        $this->assertSame($r->json('message'), $inconnu->json('message'));
        $this->assertSame(array_keys($r->json('data')), array_keys($inconnu->json('data')));
        Courriels::assertSentOnDemand(InvitationAgence::class);
        $this->invite(['contact' => 'ni-courriel-ni-numero'])->assertStatus(422);
        $this->invite([])->assertStatus(422);
    }

    public function test_un_technicien_inscrit_apres_coup_retrouve_son_invitation_si_son_adresse_est_verifiee(): void
    {
        $id = $this->invite(['contact' => 'Nouveau@test.local'])->assertCreated()->json('data.id');
        $nouveau = $this->makeUser('technicien', ['email' => 'nouveau@test.local', 'email_verified_at' => null]);
        $this->as($nouveau)->getJson('/api/v1/agency-invitations')->assertJsonCount(0, 'data');
        $this->as($nouveau)->postJson("/api/v1/agency-invitations/{$id}/accept")->assertNotFound();

        $nouveau->forceFill(['email_verified_at' => now()])->save();
        $this->as($nouveau->fresh())->postJson("/api/v1/agency-invitations/{$id}/accept")->assertOk();
        $this->assertTrue($this->agency->hasMember($nouveau->id));
    }

    public function test_une_seule_agence_a_la_fois(): void
    {
        $rivale = $this->makeUser('agence');
        $autre = Agency::createFor($rivale, ['name' => 'Rivale']);
        $a = $this->invitationFor($this->tech);
        $b = $this->invite(['user_id' => $this->tech->id], $autre, $rivale)->assertCreated()->json('data.id');

        $this->as($this->tech)->postJson("/api/v1/agency-invitations/{$a}/accept")->assertOk();
        $this->as($this->tech)->postJson("/api/v1/agency-invitations/{$b}/accept")->assertStatus(422);
        $this->assertFalse($autre->hasMember($this->tech->id));

        $this->as($this->tech)->postJson('/api/v1/my-agency/leave')->assertOk();
        $this->as($this->tech)->postJson("/api/v1/agency-invitations/{$b}/accept")->assertOk();
        $this->assertTrue($autre->hasMember($this->tech->id));
    }

    public function test_depart_et_retrait_sont_notifies_et_le_titulaire_ne_peut_partir(): void
    {
        $this->as($this->tech)->postJson('/api/v1/my-agency/leave')->assertStatus(422);
        AgencyMembership::create(['agency_id' => $this->agency->id, 'user_id' => $this->tech->id, 'role' => 'member']);
        $this->as($this->tech)->postJson('/api/v1/my-agency/leave')->assertOk();
        $this->assertSame('agency_member_left', Notification::where('user_id', $this->owner->id)->sole()->payload['type']);
        $this->as($this->owner)->postJson('/api/v1/my-agency/leave')->assertStatus(422);
        $this->assertTrue($this->agency->isAdmin($this->owner->id));

        AgencyMembership::create(['agency_id' => $this->agency->id, 'user_id' => $this->tech->id, 'role' => 'member']);
        $this->as($this->owner)->deleteJson("/api/v1/agencies/{$this->agency->id}/members/{$this->tech->id}")->assertOk();
        $this->assertSame('agency_member_removed', Notification::where('user_id', $this->tech->id)->sole()->payload['type']);
    }

    public function test_seuls_les_interesses_agissent_sur_une_invitation(): void
    {
        $id = $this->invitationFor($this->tech);
        $url = "/api/v1/agencies/{$this->agency->id}/invitations";
        foreach ([$this->makeUser('technicien'), $this->makeUser('client'), $this->makeUser('agence')] as $etranger) {
            $this->as($etranger)->getJson($url)->assertForbidden();
            $this->as($etranger)->postJson($url, ['user_id' => $this->tech->id])->assertForbidden();
            $this->as($etranger)->deleteJson("{$url}/{$id}")->assertForbidden();
            $statut = $this->as($etranger)->postJson("/api/v1/agency-invitations/{$id}/accept")->status();
            $this->assertContains($statut, [403, 404]);
        }
        $this->assertSame('pending', AgencyInvitation::sole()->status);

        // Une autre agence n'annule pas l'invitation par sa propre adresse.
        $rivale = $this->makeUser('agence');
        $autre = Agency::createFor($rivale, ['name' => 'Rivale']);
        $this->as($rivale)->deleteJson("/api/v1/agencies/{$autre->id}/invitations/{$id}")->assertNotFound();
    }

    public function test_la_mention_de_l_agence_n_apparait_qu_apres_sa_validation(): void
    {
        AgencyMembership::create(['agency_id' => $this->agency->id, 'user_id' => $this->tech->id, 'role' => 'member']);
        $client = $this->makeUser('client');
        $demande = $this->makeRequestFor($client);
        $lire = fn () => [
            $this->getJson("/api/v1/technicians/{$this->tech->id}/profile")->assertOk()->json('data.agency'),
            $this->getJson('/api/v1/technicians')->assertOk()->json('data.0.agency'),
            app(MatchingService::class)->match($demande->fresh())['technicians'][0]['agency'],
        ];
        $this->assertSame([null, null, null], $lire());

        $url = "/api/v1/admin/agencies/{$this->agency->id}/validation";
        $this->as($this->owner)->putJson($url, ['validated' => true])->assertForbidden();
        $admin = $this->makeUser('admin');
        $this->as($admin)->putJson($url, ['validated' => true])->assertOk();
        $mention = ['id' => $this->agency->id, 'name' => 'Froid Services'];
        $this->assertSame([$mention, $mention, $mention], $lire());
        $this->as($admin)->getJson('/api/v1/agencies')->assertOk()->assertJsonPath('data.0.members_count', 2);
        $this->assertNotNull($this->agency->fresh()->validated_at);

        // Le nom affiché aux clients est celui que l'administrateur a validé.
        $this->as($this->owner)->putJson("/api/v1/agencies/{$this->agency->id}", ['address' => 'Akwa'])->assertOk();
        $this->assertNotNull($this->agency->fresh()->validated_at);
        $this->as($this->owner)->putJson("/api/v1/agencies/{$this->agency->id}", ['name' => 'Reliance officiel'])->assertOk();
        $this->assertSame([null, null, null], $lire());

        $this->as($admin)->putJson($url, ['validated' => true])->assertOk();
        $this->as($admin)->putJson($url, ['validated' => false])->assertOk();
        $this->assertSame([null, null, null], $lire());
    }
}
