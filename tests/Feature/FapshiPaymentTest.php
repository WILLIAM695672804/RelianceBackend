<?php

namespace Tests\Feature;

use App\Modules\Auth\Models\User;
use App\Modules\Finance\Models\Payment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\BuildsWorld;
use Tests\TestCase;

class FapshiPaymentTest extends TestCase
{
    use RefreshDatabase, BuildsWorld;

    private User $client;
    private string $state = 'PENDING';
    private int $amount = 5000;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();
        config([
            'services.paiement.fournisseur' => 'fapshi', 'services.paiement_simule.actif' => false,
            'services.fapshi' => ['base_url' => 'https://fapshi.test', 'api_user' => 'u', 'api_key' => 'k', 'webhook_secret' => 'secret'],
            'reliance.require_2fa_clients' => false,
        ]);
        $this->client = $this->makeUser('client');
        $this->fund($this->client, 0);
    }

    private function fakeFapshi(): void
    {
        Http::fake([
            'fapshi.test/direct-pay' => Http::response(['message' => 'Accepted', 'transId' => 'TRANS1']),
            'fapshi.test/payment-status/*' => fn () => Http::response($this->transaction()),
            'fapshi.test/transaction/*' => fn () => Http::response([$this->transaction()]),
        ]);
    }

    private function transaction(): array
    {
        return ['transId' => 'TRANS1', 'status' => $this->state, 'amount' => $this->amount, 'externalId' => Payment::first()->id, 'financialTransId' => '99'];
    }

    private function recharge(array $data = [])
    {
        return $this->actingAs($this->client, 'sanctum')
            ->postJson('/api/v1/wallet/recharge', $data + ['amount' => 5000, 'method' => 'momo', 'phone_number' => '+237 670 00 00 00']);
    }

    private function notify(array $body = ['transId' => 'TRANS1', 'status' => 'SUCCESSFUL'], string $secret = 'secret')
    {
        return $this->postJson('/api/v1/webhooks/fapshi', $body, ['x-wh-secret' => $secret]);
    }

    public function test_la_recharge_demande_le_paiement_sans_redirection_puis_credite_une_seule_fois(): void
    {
        $this->fakeFapshi();
        $id = $this->recharge()->assertOk()->assertJson(['status' => 'pending', 'external_ref' => 'TRANS1'])->json('payment_id');
        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/direct-pay') && $r['phone'] === '670000000' && $r['amount'] === 5000
            && $r['medium'] === 'mobile money' && $r['externalId'] === $id && $r['userId'] === $id && $r->hasHeader('apikey', 'k'));

        $this->getJson("/api/v1/payments/{$id}")->assertJsonPath('data.status', 'pending');
        $this->state = 'SUCCESSFUL';
        $this->notify()->assertOk()->assertJson(['status' => 'settled']);
        $this->notify()->assertOk();
        $this->artisan('paiements:rapprocher');
        $this->assertEqualsWithDelta(5000, $this->balanceOf($this->client), 0.01);
    }

    public function test_une_notification_ne_fait_pas_foi(): void
    {
        $this->fakeFapshi();
        $this->recharge()->assertOk();

        $this->notify(secret: 'faux')->assertStatus(401);
        $this->notify()->assertOk()->assertJson(['status' => 'pending']);
        $this->notify(['transId' => ['x'], 'externalId' => 3])->assertNotFound();
        $this->assertEqualsWithDelta(0, $this->balanceOf($this->client), 0.01);

        config(['services.fapshi.webhook_secret' => null]);
        $this->app['env'] = 'production';
        $this->notify()->assertStatus(503);
    }

    public function test_un_montant_different_n_est_jamais_credite(): void
    {
        $this->fakeFapshi();
        $this->recharge()->assertOk();
        $this->state = 'SUCCESSFUL';
        $this->amount = 100;

        $this->notify()->assertJson(['status' => 'pending']);
        $this->assertEqualsWithDelta(0, $this->balanceOf($this->client), 0.01);
    }

    public function test_un_refus_de_l_operateur_clot_le_paiement(): void
    {
        $this->fakeFapshi();
        $id = $this->recharge()->json('payment_id');
        $this->state = 'FAILED';

        $this->postJson("/api/v1/payments/{$id}/confirm")->assertStatus(422)->assertJson(['status' => 'failed']);
        $this->getJson("/api/v1/payments/{$id}")->assertJsonPath('data.status', 'failed');
    }

    public function test_un_double_appui_ne_debite_pas_deux_fois(): void
    {
        $this->fakeFapshi();
        $first = $this->recharge()->json('payment_id');

        $this->assertSame($first, $this->recharge()->assertOk()->json('payment_id'));
        Http::assertSentCount(1);
    }

    public function test_une_reponse_perdue_est_retrouvee_sans_nouvelle_demande(): void
    {
        Http::fake([
            'fapshi.test/direct-pay' => fn () => throw new ConnectionException('délai dépassé'),
            'fapshi.test/transaction/*' => fn () => Http::response([$this->transaction()]),
        ]);
        $this->recharge()->assertOk()->assertJson(['status' => 'pending']);
        $this->state = 'SUCCESSFUL';

        $this->travel(2)->minutes();
        $this->artisan('paiements:rapprocher')->assertSuccessful();

        $this->assertSame('TRANS1', Payment::first()->external_ref);
        $this->assertEqualsWithDelta(5000, $this->balanceOf($this->client), 0.01);
    }

    public function test_une_demande_jamais_recue_echoue_apres_une_heure(): void
    {
        Http::fake(['fapshi.test/direct-pay' => fn () => throw new ConnectionException('x'), 'fapshi.test/transaction/*' => Http::response([])]);
        $this->recharge()->assertOk();

        $this->travel(5)->minutes();
        $this->artisan('paiements:rapprocher');
        $this->assertSame('pending', Payment::first()->status);
        $this->travel(1)->hours();
        $this->artisan('paiements:rapprocher');
        $this->assertSame('failed', Payment::first()->status);
    }

    public function test_une_consultation_en_erreur_ne_vaut_pas_echec_et_reste_limitee(): void
    {
        Http::fake(['fapshi.test/direct-pay' => Http::response(['transId' => 'TRANS1']), 'fapshi.test/payment-status/*' => Http::response(['message' => 'x'], 404)]);
        $id = $this->recharge()->json('payment_id');
        Cache::flush();

        foreach (range(1, 4) as $_) {
            $this->getJson("/api/v1/payments/{$id}")->assertJsonPath('data.status', 'pending');
        }
        Http::assertSentCount(2);
    }

    public function test_un_numero_refuse_est_explique_et_la_carte_n_est_pas_proposee(): void
    {
        Http::fake(['*' => Http::response(['message' => 'Phone number must be a valid MTN or Orange'], 400)]);
        $this->recharge()->assertStatus(422)->assertJsonFragment(['message' => 'Ce numéro n\'est pas reconnu par MTN ou Orange. Vérifiez-le.']);

        $this->recharge(['method' => 'card'])->assertStatus(422)->assertJsonValidationErrors('method');
        $this->getJson('/api/v1/wallet')->assertJsonPath('data.payment_methods', ['momo', 'om', 'bank_transfer']);
    }
}
