<?php

namespace Tests\Feature;

use App\Events\MessageSent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\Event;
use Tests\Concerns\BuildsWorld;
use Tests\TestCase;

class MessagingTest extends TestCase
{
    use RefreshDatabase, BuildsWorld;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();
    }

    public function test_un_message_parvient_au_destinataire_avec_une_seule_notification_par_serie(): void
    {
        $client = $this->makeUser('client');
        $tech = $this->makeTechnician();
        $conv = $this->actingAs($client, 'sanctum')
            ->postJson('/api/v1/conversations', ['members' => [$tech->id], 'subject' => 'Fuite'])->assertCreated()->json('data.id');
        foreach (['Bonjour', 'Êtes-vous en route ?'] as $body) {
            $this->postJson("/api/v1/conversations/{$conv}/messages", ['body' => $body])->assertCreated();
        }

        $this->actingAs($tech, 'sanctum');
        $this->assertCount(2, $this->getJson("/api/v1/conversations/{$conv}/messages")->assertOk()->json('data'));
        $this->getJson('/api/v1/conversations')->assertJsonPath('data.0.unread_count', 2);
        $notices = collect($this->getJson('/api/v1/notifications')->json('data'))
            ->filter(fn ($n) => str_starts_with($n['title'] ?? '', 'Message de'));
        $this->assertCount(1, $notices);
    }

    public function test_une_panne_du_temps_reel_ne_perd_pas_le_message(): void
    {
        $client = $this->makeUser('client');
        $tech = $this->makeTechnician();
        $conv = $this->actingAs($client, 'sanctum')->postJson('/api/v1/conversations', ['members' => [$tech->id]])->json('data.id');
        Event::listen(MessageSent::class, fn () => throw new \RuntimeException('WebSocket injoignable'));

        $this->postJson("/api/v1/conversations/{$conv}/messages", ['body' => 'Bonjour'])->assertCreated();
        $this->assertCount(1, $this->getJson("/api/v1/conversations/{$conv}/messages")->json('data'));
    }

    public function test_les_canaux_personnels_sont_fermes_aux_autres_comptes(): void
    {
        // Identifiants commençant par une lettre : convertis en entiers, ils valaient tous deux zéro.
        $owner = $this->makeUser('client');
        $owner->id = 'a1111111-1111-4111-8111-111111111111';
        $intruder = $this->makeUser('client');
        $intruder->id = 'b2222222-2222-4222-8222-222222222222';
        $channels = Broadcast::driver()->getChannels();

        foreach (['proposals.{userId}', 'wallet.{userId}', 'notifications.{userId}', 'quotes.{userId}', 'user.{userId}'] as $name) {
            $this->assertTrue($channels[$name]($owner, $owner->id), $name);
            $this->assertFalse($channels[$name]($intruder, $owner->id), $name);
        }
    }
}
