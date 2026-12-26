<?php

namespace Tests\Feature;

use App\Modules\Auth\Models\User;
use App\Modules\Matching\Services\MatchingService;
use App\Modules\Schedule\Models\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/** Une absence saisie en heure locale écarte le technicien pendant ces heures-là, et elles seules. */
class SchedulePauseTest extends TestCase
{
    use RefreshDatabase;

    private function available(User $user): bool
    {
        $method = new \ReflectionMethod(MatchingService::class, 'checkAvailability');

        return $method->invoke(new MatchingService(), $user->fresh());
    }

    public function test_une_pause_de_deux_heures_suspend_la_disponibilite(): void
    {
        $user = User::create([
            'name' => 'Technicien', 'email' => 'pause@example.test', 'password' => bcrypt('motdepasse'),
        ]);
        $schedule = Schedule::create(['user_id' => $user->id]);
        $this->assertSame('Africa/Douala', $schedule->fresh()->tz);

        // Lundi 4 janvier 2027, 08 h 30 au Cameroun (07 h 30 UTC).
        Carbon::setTestNow(Carbon::parse('2027-01-04 08:30', 'Africa/Douala')->utc());
        $schedule->timeSlots()->create([
            'day_of_week' => 1, 'start_time' => '08:00', 'end_time' => '18:00', 'repeat_weekly' => true,
        ]);
        $this->assertTrue($this->available($user));

        $schedule->exceptions()->create([
            'start_ts' => '2027-01-04T08:30:00', 'end_ts' => '2027-01-04T10:30:00', 'reason' => 'Pause',
        ]);
        $this->assertFalse($this->available($user));

        Carbon::setTestNow(Carbon::parse('2027-01-04 10:31', 'Africa/Douala')->utc());
        $this->assertTrue($this->available($user));
        Carbon::setTestNow();
    }
}
