<?php

namespace Tests\Feature;

use App\Modules\Finance\Models\Hold;
use App\Modules\Matching\Models\ClientRequest;
use App\Modules\Operations\Models\Invoice;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsWorld;
use Tests\TestCase;

/**
 * Parcours métier de bout en bout : proposition → mandat → job → devis → séquestre → paiement → avis.
 */
class MissionWorkflowTest extends TestCase
{
    use RefreshDatabase, BuildsWorld;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();
    }

    // ── Propositions ───────────────────────────────────────

    public function test_refus_remet_la_demande_en_selection_et_notifie_le_client(): void
    {
        $client = $this->makeUser('client');
        $tech = $this->makeTechnician();
        $request = $this->makeRequestFor($client);

        $proposalId = $this->actingAs($client, 'sanctum')
            ->postJson("/api/v1/requests/{$request->id}/select-technician", ['technician_id' => $tech->id, 'price' => 9000])
            ->assertSuccessful()->json('data.id');

        $this->actingAs($tech, 'sanctum')->postJson("/api/v1/proposals/{$proposalId}/refuse")->assertSuccessful();

        $this->assertSame('analyzed', $request->fresh()->status);
        $this->assertNotEmpty($this->actingAs($client, 'sanctum')->getJson('/api/v1/notifications')->json('data'));

        // Nouveau choix possible après refus.
        $this->actingAs($client, 'sanctum')
            ->postJson("/api/v1/requests/{$request->id}/select-technician", ['technician_id' => $tech->id, 'price' => 9500])
            ->assertSuccessful();
    }

    public function test_la_selection_d_un_non_technicien_est_refusee(): void
    {
        $client = $this->makeUser('client');
        $request = $this->makeRequestFor($client);

        $this->actingAs($client, 'sanctum')
            ->postJson("/api/v1/requests/{$request->id}/select-technician", ['technician_id' => $client->id, 'price' => 1])
            ->assertStatus(422);
    }

    public function test_une_demande_deja_assignee_n_accepte_plus_de_selection(): void
    {
        $client = $this->makeUser('client');
        $tech = $this->makeTechnician();
        [$request] = $this->assignedMission($client, $tech);

        $this->actingAs($client, 'sanctum')
            ->postJson("/api/v1/requests/{$request->id}/select-technician", ['technician_id' => $tech->id, 'price' => 1000])
            ->assertStatus(422);
    }

    // ── Mandat ─────────────────────────────────────────────

    public function test_un_job_exige_une_proposition_acceptee_du_technicien(): void
    {
        $client = $this->makeUser('client');
        $tech = $this->makeTechnician();
        $other = $this->makeTechnician();
        [$request] = $this->assignedMission($client, $tech);

        $this->actingAs($client, 'sanctum')->postJson('/api/v1/jobs', ['request_id' => $request->id])->assertForbidden();
        $this->actingAs($other, 'sanctum')->postJson('/api/v1/jobs', ['request_id' => $request->id])->assertForbidden();
        $this->actingAs($tech, 'sanctum')->postJson('/api/v1/jobs', ['request_id' => $request->id])->assertSuccessful();
    }

    public function test_la_creation_du_job_est_idempotente(): void
    {
        $client = $this->makeUser('client');
        $tech = $this->makeTechnician();
        [$request] = $this->assignedMission($client, $tech);

        $first = $this->actingAs($tech, 'sanctum')->postJson('/api/v1/jobs', ['request_id' => $request->id])->json('data.id');
        $second = $this->actingAs($tech, 'sanctum')->postJson('/api/v1/jobs', ['request_id' => $request->id])->json('data.id');

        $this->assertNotNull($first);
        $this->assertSame($first, $second);
    }

    public function test_un_devis_exige_une_proposition_acceptee_du_technicien(): void
    {
        $client = $this->makeUser('client');
        $tech = $this->makeTechnician();
        $other = $this->makeTechnician();
        [$request] = $this->assignedMission($client, $tech);

        $payload = ['request_id' => $request->id, 'total_amount' => 1000, 'breakdown' => []];
        $this->actingAs($other, 'sanctum')->postJson('/api/v1/quotes', $payload)->assertForbidden();
    }

    // ── Séquestre et paiement ──────────────────────────────

    public function test_un_devis_ne_s_accepte_pas_sans_fonds_et_reste_acceptable_apres_recharge(): void
    {
        $client = $this->makeUser('client');
        $tech = $this->makeTechnician();
        [$request] = $this->assignedMission($client, $tech);
        $quoteId = $this->sentQuote($tech, $request, 12000);
        $this->fund($client, 2000);

        $this->actingAs($client, 'sanctum')->postJson("/api/v1/quotes/{$quoteId}/accept")
            ->assertStatus(402)
            ->assertJsonPath('data.escrow', 'insufficient_funds')
            ->assertJsonPath('data.missing', 10000);
        $this->assertSame(0, Hold::count());
        $this->assertSame(0, Invoice::count());

        $this->fund($client, 12000);
        $this->actingAs($client, 'sanctum')->postJson("/api/v1/quotes/{$quoteId}/accept")
            ->assertSuccessful()->assertJsonPath('data.escrow', 'held');
        $this->actingAs($client, 'sanctum')->postJson("/api/v1/quotes/{$quoteId}/accept")->assertStatus(422);
        $this->assertSame(1, Hold::count());
    }

    public function test_les_travaux_ne_commencent_qu_avec_des_fonds_bloques(): void
    {
        $client = $this->makeUser('client');
        $tech = $this->makeTechnician();
        [$request] = $this->assignedMission($client, $tech);
        $jobId = $this->actingAs($tech, 'sanctum')->postJson('/api/v1/jobs', ['request_id' => $request->id])->json('data.id');
        $status = fn (string $s) => $this->actingAs($tech, 'sanctum')->patchJson("/api/v1/jobs/{$jobId}/status", ['status' => $s]);

        $status('en_route')->assertSuccessful();
        $status('arrived')->assertSuccessful();
        $status('in_progress')->assertStatus(422)->assertJsonPath('code', 'payment_not_secured');
        $status('completed')->assertStatus(422);

        $this->fundQuote($client, $tech, $request);
        $status('in_progress')->assertSuccessful();
        $status('completed')->assertSuccessful();
    }

    public function test_la_mission_terminee_reste_suivie_jusqu_a_la_liberation_du_paiement(): void
    {
        $client = $this->makeUser('client');
        $tech = $this->makeTechnician();
        [$request] = $this->assignedMission($client, $tech);
        $this->fundQuote($client, $tech, $request);
        $jobId = $this->actingAs($tech, 'sanctum')->postJson('/api/v1/jobs', ['request_id' => $request->id])->json('data.id');
        $this->actingAs($tech, 'sanctum')->patchJson("/api/v1/jobs/{$jobId}/status", ['status' => 'completed'])->assertSuccessful();

        $this->actingAs($client, 'sanctum');
        foreach ([1, 2] as $_) {
            $this->getJson('/api/v1/mission/active')->assertOk()
                ->assertJsonPath('data.request.id', $request->id)
                ->assertJsonPath('data.job_status', 'completed')
                ->assertJsonPath('data.settlement.status', 'held');
        }
        $hold = $this->getJson('/api/v1/holds')->assertJsonPath('data.0.request_id', $request->id)->json('data.0.id');

        // Les fonds garantissent le technicien : le client ne peut pas les reprendre, ni les détourner.
        $this->postJson("/api/v1/holds/{$hold}/release")->assertStatus(422);
        $this->postJson("/api/v1/holds/{$hold}/capture", ['payee_id' => $client->id, 'method' => 'momo'])->assertOk();
        $this->assertGreaterThan(0, $this->balanceOf($tech));
        $this->assertSame('paid', Invoice::firstOrFail()->status);

        $this->getJson('/api/v1/mission/active')->assertOk()->assertJsonPath('data', null);
        $this->getJson("/api/v1/requests/{$request->id}")->assertJsonPath('data.settlement.status', 'paid');
    }

    public function test_une_demande_en_attente_ne_masque_pas_la_mission_attribuee(): void
    {
        $client = $this->makeUser('client');
        $tech = $this->makeTechnician();
        $other = $this->makeTechnician();
        [$assigned] = $this->assignedMission($client, $tech, 1500);
        $pending = $this->makeRequestFor($client);
        $this->travel(5)->minutes();
        $this->actingAs($client, 'sanctum')->postJson("/api/v1/requests/{$pending->id}/select-technician", [
            'technician_id' => $other->id, 'price' => 3000,
        ])->assertSuccessful();

        $this->getJson('/api/v1/mission/active')->assertJsonPath('data.request.id', $assigned->id);
        $this->getJson("/api/v1/mission/active?request_id={$pending->id}")->assertJsonPath('data.request.id', $pending->id);

        // Le client voit le tarif que le technicien a reçu, et non la seule estimation automatique.
        $this->assertEquals(1500, $this->getJson("/api/v1/requests/{$assigned->id}")->json('data.proposal_price'));

        $this->actingAs($this->makeUser('client'), 'sanctum')
            ->getJson("/api/v1/mission/active?request_id={$assigned->id}")->assertJsonPath('data', null);
    }

    public function test_paiement_d_une_facture_ancienne_sans_fonds_renvoie_402(): void
    {
        $client = $this->makeUser('client');
        $tech = $this->makeTechnician();
        [$request] = $this->assignedMission($client, $tech);
        $invoice = Invoice::create([
            'quote_id' => $this->sentQuote($tech, $request), 'client_id' => $client->id,
            'issuer_id' => $tech->id, 'amount' => 12000, 'status' => 'unpaid',
        ]);
        $this->fund($client, 0);

        $this->actingAs($client, 'sanctum')->postJson("/api/v1/invoices/{$invoice->id}/pay")->assertStatus(402);
        $this->assertSame('unpaid', $invoice->fresh()->status);
    }

    public function test_paiement_avec_fonds_debite_le_client_et_credite_le_technicien_une_seule_fois(): void
    {
        $client = $this->makeUser('client');
        $tech = $this->makeTechnician();
        $this->fund($tech, 0);
        [$request] = $this->assignedMission($client, $tech);
        $quoteId = $this->sentQuote($tech, $request, 12000);
        $this->fund($client, 50000);
        $invoiceId = $this->actingAs($client, 'sanctum')->postJson("/api/v1/quotes/{$quoteId}/accept")->json('data.invoice_id');

        $this->actingAs($client, 'sanctum')->postJson("/api/v1/invoices/{$invoiceId}/pay")->assertSuccessful();

        $this->assertEqualsWithDelta(38000, $this->balanceOf($client), 0.01);
        $this->assertGreaterThan(0, $this->balanceOf($tech));
        $this->assertSame('paid', Invoice::findOrFail($invoiceId)->status);

        // Idempotence : un second paiement est refusé et ne débite pas de nouveau.
        $this->actingAs($client, 'sanctum')->postJson("/api/v1/invoices/{$invoiceId}/pay")->assertStatus(422);
        $this->assertEqualsWithDelta(38000, $this->balanceOf($client), 0.01);
    }

    public function test_acceptation_du_devis_avec_fonds_pose_un_sequestre_libere_a_l_annulation(): void
    {
        $client = $this->makeUser('client');
        $tech = $this->makeTechnician();
        [$request] = $this->assignedMission($client, $tech);
        $quoteId = $this->sentQuote($tech, $request, 8000);
        $this->fund($client, 50000);

        $response = $this->actingAs($client, 'sanctum')->postJson("/api/v1/quotes/{$quoteId}/accept")->assertSuccessful();
        $invoiceId = $response->json('data.invoice_id');
        $this->assertSame('held', $response->json('data.escrow'));
        $this->assertSame(1, Hold::where('reason', "invoice:{$invoiceId}")->where('status', 'held')->count());

        $jobId = $this->actingAs($tech, 'sanctum')->postJson('/api/v1/jobs', ['request_id' => $request->id])->json('data.id');
        $this->actingAs($tech, 'sanctum')->patchJson("/api/v1/jobs/{$jobId}/status", ['status' => 'cancelled'])->assertSuccessful();

        $this->assertSame(0, Hold::where('reason', "invoice:{$invoiceId}")->where('status', 'held')->count());
    }

    // ── Avis ───────────────────────────────────────────────

    public function test_avis_pre_et_post_sont_distincts_et_uniques(): void
    {
        $client = $this->makeUser('client');
        $tech = $this->makeTechnician();
        [$request] = $this->assignedMission($client, $tech);
        $jobId = $this->actingAs($tech, 'sanctum')->postJson('/api/v1/jobs', ['request_id' => $request->id])->json('data.id');

        // « pre » autorisé dès que la mission est assignée ; « post » prématuré refusé.
        $this->actingAs($client, 'sanctum')
            ->postJson('/api/v1/reviews', ['request_id' => $request->id, 'rating' => 4, 'stage' => 'pre'])->assertSuccessful();
        $this->actingAs($client, 'sanctum')
            ->postJson('/api/v1/reviews', ['request_id' => $request->id, 'rating' => 5])->assertNotFound();

        $this->fundQuote($client, $tech, $request);
        $this->actingAs($tech, 'sanctum')->patchJson("/api/v1/jobs/{$jobId}/status", ['status' => 'completed'])->assertSuccessful();

        $this->actingAs($client, 'sanctum')
            ->postJson('/api/v1/reviews', ['request_id' => $request->id, 'rating' => 5, 'comment' => 'Parfait'])->assertSuccessful();
        $this->actingAs($client, 'sanctum')
            ->postJson('/api/v1/reviews', ['request_id' => $request->id, 'rating' => 5])->assertStatus(409);
    }

    public function test_la_reputation_ne_compte_que_les_avis_post(): void
    {
        $client = $this->makeUser('client');
        $tech = $this->makeTechnician();
        [$request] = $this->assignedMission($client, $tech);

        $this->actingAs($client, 'sanctum')
            ->postJson('/api/v1/reviews', ['request_id' => $request->id, 'rating' => 1, 'stage' => 'pre'])->assertSuccessful();

        $this->assertSame(0, \App\Modules\Gamification\Models\Review::where('stage', 'post')->count());
        $this->assertSame(1, \App\Modules\Gamification\Models\Review::where('stage', 'pre')->count());
    }

    public function test_les_etats_de_mission_notifient_le_client(): void
    {
        $client = $this->makeUser('client');
        $tech = $this->makeTechnician();
        [$request] = $this->assignedMission($client, $tech);
        $jobId = $this->actingAs($tech, 'sanctum')->postJson('/api/v1/jobs', ['request_id' => $request->id])->json('data.id');

        $this->actingAs($tech, 'sanctum')->patchJson("/api/v1/jobs/{$jobId}/status", ['status' => 'en_route'])->assertSuccessful();

        $titles = collect($this->actingAs($client, 'sanctum')->getJson('/api/v1/notifications')->json('data'))->pluck('title');
        $this->assertNotEmpty($titles);
    }

    public function test_le_suivi_expose_la_demande_et_n_est_visible_que_des_parties(): void
    {
        $client = $this->makeUser('client');
        $tech = $this->makeTechnician();
        $tiers = $this->makeUser('client');
        [$request] = $this->assignedMission($client, $tech);
        $jobId = $this->actingAs($tech, 'sanctum')->postJson('/api/v1/jobs', ['request_id' => $request->id])->json('data.id');

        $this->actingAs($client, 'sanctum')->getJson("/api/v1/jobs/{$jobId}/tracking")
            ->assertOk()->assertJsonPath('data.request_id', $request->id)->assertJsonPath('data.technician.id', $tech->id);
        $this->actingAs($tech, 'sanctum')->getJson("/api/v1/jobs/{$jobId}/tracking")->assertOk();
        $this->actingAs($tiers, 'sanctum')->getJson("/api/v1/jobs/{$jobId}/tracking")->assertForbidden();
    }
}
