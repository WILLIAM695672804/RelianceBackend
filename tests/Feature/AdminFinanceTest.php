<?php

namespace Tests\Feature;

use App\Modules\Finance\Models\Hold;
use App\Modules\Finance\Models\Payment;
use App\Modules\Finance\Models\PlatformFee;
use App\Modules\Finance\Models\PlatformRevenue;
use App\Modules\Finance\Models\Transaction;
use App\Modules\Finance\Services\EscrowService;
use App\Modules\Finance\Services\WalletService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Concerns\BuildsWorld;
use Tests\TestCase;

/** Recharge par l'administrateur, supervision des fonds et frais de recharge et de retrait. */
class AdminFinanceTest extends TestCase
{
    use RefreshDatabase, BuildsWorld;

    private $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();
        $this->admin = $this->makeUser('admin');
    }

    private function credit($user, array $extra = [])
    {
        return $this->actingAs($this->admin, 'sanctum')->postJson("/api/v1/admin/finance/accounts/{$user->id}/credit", [
            'amount' => 5000, 'reason' => 'Dépôt en espèces', 'operation_id' => (string) Str::uuid(), ...$extra,
        ]);
    }

    private function frais(string $appliesTo, string $type, float $value): void
    {
        PlatformFee::create(['name' => 'Frais', 'fee_type' => $type, 'value' => $value, 'applies_to' => $appliesTo, 'active' => true]);
    }

    public function test_la_recharge_credite_trace_et_previent_le_titulaire(): void
    {
        $client = $this->makeUser('client');

        $this->credit($client)->assertCreated()->assertJsonPath('data.balance', 5000);

        $this->assertEqualsWithDelta(5000, $this->balanceOf($client), 0.01);
        $this->assertDatabaseHas('audit_logs', ['action' => 'wallet.admin_credit', 'actor_id' => $this->admin->id]);
        $this->assertDatabaseHas('notifications', ['user_id' => $client->id, 'title' => 'Portefeuille rechargé']);
    }

    public function test_une_operation_envoyee_deux_fois_ne_credite_qu_une_fois(): void
    {
        $client = $this->makeUser('client');
        $operation = ['operation_id' => (string) Str::uuid()];

        $this->credit($client, $operation)->assertCreated();
        $this->credit($client, $operation)->assertOk();

        $this->assertEqualsWithDelta(5000, $this->balanceOf($client), 0.01);
        $this->assertSame(1, Transaction::count());
    }

    public function test_les_recharges_irregulieres_sont_refusees(): void
    {
        $client = $this->makeUser('client');
        foreach ([['amount' => 0], ['amount' => -500], ['amount' => 100.5], ['amount' => 1000001], ['reason' => ''], ['operation_id' => 'x']] as $invalide) {
            $this->credit($client, $invalide)->assertStatus(422);
        }
        $this->credit($this->makeUser('admin'))->assertStatus(422);
        $this->credit($this->makeUser('client', ['is_active' => false]))->assertStatus(422);
        $this->assertSame(0, Transaction::count());
    }

    public function test_la_supervision_est_reservee_aux_administrateurs(): void
    {
        foreach (['client', 'technicien', 'agence'] as $role) {
            $user = $this->makeUser($role);
            foreach (['summary', 'accounts', 'movements', 'holds'] as $vue) {
                $this->actingAs($user, 'sanctum')->getJson("/api/v1/admin/finance/{$vue}")->assertForbidden();
            }
            $this->actingAs($user, 'sanctum')->postJson("/api/v1/admin/finance/accounts/{$user->id}/credit", [
                'amount' => 5000, 'reason' => 'Fraude', 'operation_id' => (string) Str::uuid(),
            ])->assertForbidden();
        }
    }

    public function test_les_comptes_et_mouvements_refletent_une_mission_payee(): void
    {
        $this->frais('job', 'percentage', 0.10);
        $client = $this->makeUser('client');
        $tech = $this->makeUser('technicien');
        $sansPortefeuille = $this->makeUser('client');
        $this->credit($client, ['amount' => 20000]);
        $escrow = app(EscrowService::class);
        $escrow->captureHold($escrow->placeHold($client->id, 10000, 'invoice:x')->id, $tech->id, 'wallet');
        $escrow->placeHold($client->id, 3000, 'travel:y');

        $get = fn (string $vue) => $this->actingAs($this->admin, 'sanctum')->getJson("/api/v1/admin/finance/{$vue}")->assertOk();

        $comptes = collect($get('accounts')->json('data'))->keyBy('id');
        $this->assertEquals([10000, 3000, 7000, 20000, 10000], array_values(array_intersect_key($comptes[$client->id], array_flip(['balance', 'held', 'available', 'total_in', 'total_out']))));
        $this->assertEquals(9000, $comptes[$tech->id]['balance']);
        $this->assertEquals(0, $comptes[$sansPortefeuille->id]['balance']);
        $this->assertArrayNotHasKey($this->admin->id, $comptes);
        $this->assertCount(1, $get('accounts?role=technicien')->json('data'));
        $this->assertSame($tech->id, $get('accounts?search=' . urlencode($tech->email))->json('data.0.id'));

        $mouvements = collect($get('movements')->json('data'));
        $this->assertCount(3, $mouvements);
        $recu = $mouvements->firstWhere('account.id', $tech->id);
        $this->assertEquals([9000, 1000], [$recu['amount'], $recu['fees']]);
        $this->assertSame($client->id, $recu['counterpart']['id']);
        $manuel = $get('movements?source=admin_credit')->json('data');
        $this->assertCount(1, $manuel);
        $this->assertSame([$this->admin->name, 'Dépôt en espèces'], [$manuel[0]['admin'], $manuel[0]['reason']]);
        $this->assertCount(1, $get("movements?user_id={$client->id}&type=debit")->json('data'));

        $get('holds')->assertJsonPath('data.0.kind', 'travel')->assertJsonPath('total', 1);
        $total = $get('summary')->json('data');
        $this->assertEquals([19000, 3000, 20000, 1000], [$total['balances'], $total['held'], $total['admin_credits'], $total['commissions']]);
    }

    public function test_les_frais_de_recharge_sont_preleves(): void
    {
        $this->frais('recharge', 'percentage', 0.03);
        $client = $this->makeUser('client');
        $this->fund($client, 0);

        $id = $this->actingAs($client, 'sanctum')->postJson('/api/v1/wallet/recharge', ['amount' => 10000, 'method' => 'bank_transfer'])
            ->assertSuccessful()->json('payment_id');
        // Une révision ultérieure du barème ne modifie pas l'opération en cours.
        PlatformFee::query()->update(['value' => 0.5]);
        app(WalletService::class)->settleRecharge($id);

        $this->assertEqualsWithDelta(9700, $this->balanceOf($client), 0.01);
        $this->assertDatabaseHas('platform_revenues', ['source' => 'recharge_commission', 'amount' => 300, 'payment_id' => $id]);
        $this->actingAs($client, 'sanctum')->getJson('/api/v1/wallet')->assertJsonPath('data.fee_rules.recharge.rate', 0.5);
    }

    public function test_les_frais_de_retrait_sont_preleves(): void
    {
        $this->frais('withdrawal', 'fixed', 250);
        $tech = $this->makeUser('technicien');
        $this->fund($tech, 10000);

        $id = $this->actingAs($tech, 'sanctum')->postJson('/api/v1/wallet/withdraw', ['amount' => 5000, 'method' => 'bank_transfer'])
            ->assertSuccessful()->json('payment_id');
        $this->assertSame(0, PlatformRevenue::count());
        $this->actingAs($this->admin, 'sanctum')->getJson('/api/v1/admin/payouts/pending')->assertJsonPath('data.0.payee.name', $tech->name);
        $this->actingAs($this->admin, 'sanctum')->postJson("/api/v1/admin/payouts/{$id}/approve")->assertOk();

        $this->assertEqualsWithDelta(5000, $this->balanceOf($tech), 0.01);
        $this->assertEquals(4750, Payment::find($id)->metadata['net_amount']);
        $this->assertDatabaseHas('platform_revenues', ['source' => 'withdrawal_commission', 'amount' => 250]);
    }

    public function test_un_montant_inferieur_aux_frais_est_refuse(): void
    {
        $this->frais('withdrawal', 'fixed', 1000);
        $tech = $this->makeUser('technicien');
        $this->fund($tech, 10000);

        $this->actingAs($tech, 'sanctum')->postJson('/api/v1/wallet/withdraw', ['amount' => 600, 'method' => 'bank_transfer'])->assertStatus(422);
        $this->assertSame(0, Payment::count() + Hold::count());
    }
}
