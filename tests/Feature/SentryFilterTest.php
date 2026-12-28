<?php

namespace Tests\Feature;

use App\Support\SentryFilter;
use Illuminate\Support\Facades\Route;
use Sentry\ClientBuilder;
use Sentry\Event;
use Sentry\SentrySdk;
use Sentry\State\Hub;
use Sentry\Transport\Result;
use Sentry\Transport\ResultStatus;
use Sentry\Transport\TransportInterface;
use Tests\TestCase;

class SentryFilterTest extends TestCase
{
    /** @var Event[] */
    public array $sent = [];

    protected function setUp(): void
    {
        parent::setUp();
        $test = $this;
        $transport = new class($test) implements TransportInterface
        {
            public function __construct(private SentryFilterTest $test) {}

            public function send(Event $event): Result
            {
                $this->test->sent[] = $event;

                return new Result(ResultStatus::success(), $event);
            }

            public function close(?int $timeout = null): Result
            {
                return new Result(ResultStatus::success());
            }
        };
        $builder = ClientBuilder::create([
            'dsn' => 'https://cle@o1.ingest.de.sentry.io/1',
            'before_send' => config('sentry.before_send'),
            'send_default_pii' => false,
            'max_request_body_size' => 'none',
        ])->setTransport($transport);
        SentrySdk::setCurrentHub(new Hub($builder->getClient()));
    }

    public function test_une_panne_est_signalee_sans_donnee_personnelle(): void
    {
        Route::post('/essai-panne', function () {
            throw new \RuntimeException('Échec pour marie@exemple.cm au +237 699 00 11 22 vers 4.05123,9.70456');
        });

        $this->postJson('/essai-panne?jeton=secret', ['password' => 'motdepasse'])->assertStatus(500);

        $this->assertCount(1, $this->sent);
        $event = $this->sent[0];
        $this->assertSame('Échec pour [adresse] au [numéro] vers [position],[position]', $event->getExceptions()[0]->getValue());
        $this->assertStringNotContainsString('secret', json_encode($event->getRequest()));
        $this->assertArrayNotHasKey('data', $event->getRequest());
        foreach ($event->getExceptions()[0]->getStacktrace()->getFrames() as $frame) {
            $this->assertEmpty($frame->getVars());
        }
    }

    public function test_un_refus_normal_n_est_pas_signale(): void
    {
        $this->postJson('/api/v1/auth/login', [])->assertStatus(422);
        $this->getJson('/api/v1/inexistant')->assertStatus(404);

        $this->assertCount(0, $this->sent);
    }

    public function test_une_panne_repetee_est_plafonnee(): void
    {
        Route::get('/essai-boucle', fn () => throw new \RuntimeException('boucle'));

        for ($i = 0; $i < 25; $i++) {
            $this->getJson('/essai-boucle');
        }

        $this->assertCount(20, $this->sent);
    }

    public function test_les_valeurs_sql_sont_masquees(): void
    {
        $this->assertSame(
            'SQLSTATE[23505] DETAIL: [masqué]',
            SentryFilter::scrub("SQLSTATE[23505] DETAIL: Key (phone)=(699001122) (Connection: pgsql, SQL: insert into users values ('x'))")
        );
    }

    public function test_un_journal_perd_ses_donnees_personnelles(): void
    {
        $log = new \Sentry\Logs\Log(1.0, str_repeat('a', 32), \Sentry\Logs\LogLevel::warn(), 'Courriel refusé : marie@exemple.cm');
        $log->setAttribute('numero', '+237 699 00 11 22');

        $sent = SentryFilter::beforeSendLog($log);

        $this->assertSame('Courriel refusé : [adresse]', $sent->getBody());
        $this->assertSame('[numéro]', $sent->attributes()->get('numero')->getValue());
    }
}
