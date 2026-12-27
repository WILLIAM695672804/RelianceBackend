<?php

namespace Tests\Feature;

use App\Modules\Auth\Models\User;
use App\Modules\Finance\Models\Hold;
use App\Modules\Matching\Models\ClientRequest;
use App\Modules\Operations\Models\Invoice;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsWorld;
use Tests\TestCase;

/** Transport bloqué, devis négocié puis validé, annulation en cas de désaccord. */
class TravelAndNegotiationTest extends TestCase
{
    use RefreshDatabase, BuildsWorld;

    private User $client;
    private User $tech;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();
        $this->client = $this->makeUser('client');
        $this->tech = $this->makeTechnician([], 9.77, 4.05, 2000);
    }

    private function as(User $user): static
    {
        return $this->actingAs($user, 'sanctum');
    }

    /** Mission acceptée, transport bloqué ; renvoie la demande et le suivi au statut voulu. */
    private function mission(string $jobStatus, float $balance = 50000): array
    {
        $this->fund($this->client, $balance);
        [$request] = $this->assignedMission($this->client, $this->tech);
        $job = $this->as($this->tech)->postJson('/api/v1/jobs', ['request_id' => $request->id])->json('data.id');
        if ($jobStatus !== 'pending') {
            $this->patchJson("/api/v1/jobs/{$job}/status", ['status' => $jobStatus])->assertSuccessful();
        }

        return [$request, $job];
    }

    private function cancelByClient(ClientRequest $request)
    {
        return $this->as($this->client)->postJson("/api/v1/requests/{$request->id}/cancel", ['reason' => 'Désaccord']);
    }

    public function test_le_client_ne_choisit_un_technicien_que_s_il_peut_payer_son_transport(): void
    {
        $request = $this->makeRequestFor($this->client);
        $select = fn () => $this->as($this->client)->postJson("/api/v1/requests/{$request->id}/select-technician", [
            'technician_id' => $this->tech->id, 'price' => 5000, 'travel_fee' => 0,
        ]);
        $this->fund($this->client, 500);
        $select()->assertStatus(402)->assertJsonPath('data.missing', 1500);

        $this->fund($this->client, 2000);
        $select()->assertCreated()->assertJsonPath('data.travel_fee', '2000.00');
        $this->assertSame(0, Hold::count());
    }

    public function test_l_acceptation_du_technicien_bloque_le_transport(): void
    {
        $this->mission('pending');
        $hold = Hold::sole();
        $this->assertEquals(2000, $hold->amount);

        $this->as($this->client)->getJson('/api/v1/mission/active')->assertJsonPath('data.travel', ['status' => 'held', 'amount' => 2000]);
        $this->getJson('/api/v1/holds')->assertJsonPath('data.0.request_id', null);
        // Le client ne peut ni reprendre ni détourner cette somme.
        $this->postJson("/api/v1/holds/{$hold->id}/release")->assertStatus(422);
        $this->postJson("/api/v1/holds/{$hold->id}/capture", ['payee_id' => $this->client->id, 'method' => 'x'])->assertStatus(422);
        $this->postJson('/api/v1/holds', ['amount' => 100, 'reason' => 'travel:x'])->assertStatus(422);
    }

    public function test_un_solde_depense_entre_temps_empeche_l_acceptation_et_previent_le_client(): void
    {
        $request = $this->makeRequestFor($this->client);
        $this->fund($this->client, 2000);
        $proposal = $this->as($this->client)->postJson("/api/v1/requests/{$request->id}/select-technician", [
            'technician_id' => $this->tech->id, 'price' => 5000,
        ])->json('data.id');
        $this->fund($this->client, 0);

        $this->as($this->tech)->postJson("/api/v1/proposals/{$proposal}/accept")->assertStatus(422);
        $this->assertSame('quoted', $request->fresh()->status);
        $this->assertDatabaseHas('notifications', ['user_id' => $this->client->id, 'title' => 'Rechargez votre portefeuille']);

        $this->fund($this->client, 2000);
        $this->as($this->tech)->postJson("/api/v1/proposals/{$proposal}/accept")->assertSuccessful();
    }

    public function test_negociation_puis_accord_et_transport_verse_au_debut_des_travaux(): void
    {
        [$request, $job] = $this->mission('arrived');
        $quote = $this->sentQuote($this->tech, $request, 20000);

        $this->as($this->tech)->postJson("/api/v1/quotes/{$quote}/negotiate", ['amount' => 15000])->assertForbidden();
        $this->as($this->client)->postJson("/api/v1/quotes/{$quote}/negotiate", ['amount' => 20000])->assertStatus(422);
        $this->postJson("/api/v1/quotes/{$quote}/negotiate", ['amount' => 15000, 'message' => 'Un peu cher'])
            ->assertOk()->assertJsonPath('data.status', 'countered');
        $this->as($this->makeUser('client'))->getJson("/api/v1/requests/{$request->id}/quotes")->assertForbidden();
        $this->getJson("/api/v1/quotes/{$quote}")->assertForbidden();
        $this->as($this->client);
        // Rien ne s'accepte ni ne commence pendant la négociation.
        $this->postJson("/api/v1/quotes/{$quote}/accept")->assertStatus(422);
        $this->postJson("/api/v1/quotes/{$quote}/answer-counter", ['accept' => true])->assertForbidden();
        $this->as($this->tech)->patchJson("/api/v1/jobs/{$job}/status", ['status' => 'in_progress'])->assertStatus(422);
        $this->getJson('/api/v1/proposals/active-mission')->assertJsonPath('data.quote.counter_amount', 15000);

        $this->postJson("/api/v1/quotes/{$quote}/answer-counter", ['accept' => true])
            ->assertOk()->assertJsonPath('data.status', 'sent')->assertJsonPath('data.total_amount', '15000.00');
        $this->patchJson("/api/v1/jobs/{$job}/status", ['status' => 'in_progress'])->assertStatus(422);

        $this->as($this->client)->postJson("/api/v1/quotes/{$quote}/accept")->assertSuccessful();
        $this->assertEquals(15000, Invoice::sole()->amount);
        $this->as($this->tech)->patchJson("/api/v1/jobs/{$job}/status", ['status' => 'in_progress'])->assertSuccessful();
        $this->assertEquals(2000, $this->balanceOf($this->tech));
        $this->patchJson("/api/v1/jobs/{$job}/status", ['status' => 'completed'])->assertSuccessful();
        $this->assertEquals(2000, $this->balanceOf($this->tech));
        $this->cancelByClient($request)->assertStatus(422);
    }

    public function test_le_technicien_maintient_son_prix_puis_remplace_son_devis(): void
    {
        [$request] = $this->mission('arrived');
        $first = $this->sentQuote($this->tech, $request, 20000);
        $this->as($this->client)->postJson("/api/v1/quotes/{$first}/negotiate", ['amount' => 5000])->assertOk();
        $this->as($this->tech)->postJson("/api/v1/quotes/{$first}/answer-counter", ['accept' => false])
            ->assertJsonPath('data.total_amount', '20000.00')->assertJsonPath('data.status', 'sent');

        $second = $this->sentQuote($this->tech, $request, 17000);
        $this->as($this->client)->postJson("/api/v1/quotes/{$first}/accept")->assertStatus(422);
        $this->postJson("/api/v1/quotes/{$second}/accept")->assertSuccessful();
        $this->as($this->tech)->postJson('/api/v1/quotes', ['request_id' => $request->id, 'total_amount' => 9000])->assertStatus(422);
    }

    public function test_desaccord_le_client_annule_et_ne_paie_que_le_transport(): void
    {
        [$request, $job] = $this->mission('arrived');
        $quote = $this->sentQuote($this->tech, $request, 20000);
        $this->as($this->client)->postJson("/api/v1/quotes/{$quote}/reject")->assertOk();

        $this->cancelByClient($request)->assertOk()->assertJsonPath('data.travel_paid', true);
        $this->assertEquals(48000, $this->balanceOf($this->client));
        $this->assertEquals(2000, $this->balanceOf($this->tech));
        $this->assertSame(0, Hold::where('status', 'held')->count());
        $this->assertDatabaseHas('technician_jobs', ['id' => $job, 'status' => 'cancelled']);
        $this->cancelByClient($request)->assertStatus(422);
    }

    public function test_annulation_avant_le_deplacement_tout_est_rendu(): void
    {
        [$request] = $this->mission('pending');
        $quote = $this->sentQuote($this->tech, $request, 20000);
        $this->as($this->client)->postJson("/api/v1/quotes/{$quote}/accept")->assertSuccessful();

        $this->as($this->makeUser('client'))->postJson("/api/v1/requests/{$request->id}/cancel")->assertNotFound();
        $this->cancelByClient($request)->assertOk()->assertJsonPath('data.travel_paid', false);
        $this->assertEquals(50000, $this->balanceOf($this->client));
        $this->assertSame(0, Hold::where('status', 'held')->count());
        $this->assertSame('cancelled', Invoice::sole()->status);
    }

    public function test_le_technicien_qui_annule_n_est_paye_qu_en_cas_de_desaccord(): void
    {
        [, $job] = $this->mission('arrived');
        $this->as($this->tech)->patchJson("/api/v1/jobs/{$job}/status", ['status' => 'cancelled'])->assertSuccessful();
        $this->assertEquals(50000, $this->balanceOf($this->client));

        [$request, $job] = $this->mission('arrived');
        $quote = $this->sentQuote($this->tech, $request, 20000);
        $this->as($this->client)->postJson("/api/v1/quotes/{$quote}/reject")->assertOk();
        $this->as($this->tech)->patchJson("/api/v1/jobs/{$job}/status", ['status' => 'cancelled'])->assertSuccessful();
        $this->assertEquals(48000, $this->balanceOf($this->client));
        $this->assertDatabaseMissing('sla_events', ['request_id' => $request->id]);
    }
}
