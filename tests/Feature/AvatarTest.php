<?php

namespace Tests\Feature;

use App\Modules\Auth\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\BuildsWorld;
use Tests\TestCase;

/** La photo de profil est lue de la même façon partout, quelle que soit la forme enregistrée. */
class AvatarTest extends TestCase
{
    use RefreshDatabase, BuildsWorld;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();
    }

    private function store(User $user, ?string $value): User
    {
        DB::table('users')->where('id', $user->id)->update(['avatar_url' => $value]);

        return $user->fresh();
    }

    public function test_les_deux_formes_enregistrees_donnent_la_meme_adresse(): void
    {
        $user = $this->makeUser('client');
        $expected = Storage::disk('public')->url('avatars/a.jpg');

        $this->assertSame($expected, $this->store($user, 'avatars/a.jpg')->avatar_url);
        // Adresse enregistrée sous un ancien nom d'hôte.
        $this->assertSame($expected, $this->store($user, 'http://ancien.test/storage/avatars/a.jpg')->avatar_url);
        $this->assertSame('https://lh3.example/p.jpg', $this->store($user, 'https://lh3.example/p.jpg')->avatar_url);
        $this->assertNull($this->store($user, null)->avatar_url);
    }

    public function test_l_annuaire_montre_la_photo_envoyee_et_l_ancienne_est_supprimee(): void
    {
        Storage::fake('public');
        $tech = $this->makeTechnician();
        Sanctum::actingAs($tech);

        $this->postJson('/api/v1/auth/profile/avatar', ['avatar' => UploadedFile::fake()->image('a.jpg')])->assertOk();
        $first = $tech->fresh()->getRawOriginal('avatar_url');
        $url = $this->postJson('/api/v1/auth/profile/avatar', ['avatar' => UploadedFile::fake()->image('b.jpg')])
            ->assertOk()->json('avatar_url');

        Storage::disk('public')->assertMissing($first);
        Storage::disk('public')->assertExists($tech->fresh()->getRawOriginal('avatar_url'));

        $this->assertSame($url, $this->getJson('/api/v1/auth/me')->json('user.avatar_url'));
        $this->assertStringContainsString(
            json_encode($url),
            $this->getJson("/api/v1/technicians/{$tech->id}/profile")->assertOk()->getContent(),
        );
    }
}
