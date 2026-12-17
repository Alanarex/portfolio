<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Core\Observability\ScrubSentryEvent;
use App\Core\Security\LoginJournal;
use App\Models\AdminLoginEvent;
use App\Models\User;
use Illuminate\Contracts\Hashing\Hasher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Modules\Portfolio3D\Contracts\PublicSceneReader;
use Sentry\Event;
use Sentry\ExceptionDataBag;
use Sentry\Frame;
use Sentry\Stacktrace;
use Tests\TestCase;

/** Correctifs du scan de sécurité (F1 à F6). */
final class SecurityHardeningTest extends TestCase
{
    use RefreshDatabase;

    /** F1 : un seul hachage, qu'il s'agisse d'une adresse inconnue ou d'un compte existant. */
    public function test_login_does_exactly_one_hash_check_for_unknown_and_known_accounts(): void
    {
        User::factory()->administrator()->create(['email' => 'admin@example.test', 'password' => 'Right-pass-123!']);
        $hasher = new class(app('hash')) implements Hasher
        {
            public int $makes = 0;

            public int $checks = 0;

            public function __construct(private readonly Hasher $inner) {}

            public function info($hashedValue): array
            {
                return $this->inner->info($hashedValue);
            }

            public function make($value, array $options = []): string
            {
                $this->makes++;

                return $this->inner->make($value, $options);
            }

            public function check($value, $hashedValue, array $options = []): bool
            {
                $this->checks++;

                return $this->inner->check($value, $hashedValue, $options);
            }

            public function needsRehash($hashedValue, array $options = []): bool
            {
                return $this->inner->needsRehash($hashedValue, $options);
            }
        };
        $this->app->instance('hash', $hasher);
        Hash::clearResolvedInstance('hash');
        Auth::forgetGuards();
        config(['auth.timebox_duration' => 1_000]);

        // Première adresse inconnue : l'empreinte factice est calculée une fois, puis gardée.
        $this->post('/login', ['email' => 'warmup@example.test', 'password' => 'x'])->assertSessionHasErrors('email');

        foreach (['nobody@example.test', 'admin@example.test'] as $i => $email) {
            $hasher->makes = 0;
            $hasher->checks = 0;
            $this->post('/login', ['email' => $email, 'password' => 'wrong-'.$i], ['REMOTE_ADDR' => '198.51.100.'.($i + 10)])
                ->assertSessionHasErrors('email');
            $this->assertSame(0, $hasher->makes, $email);
            $this->assertSame(1, $hasher->checks, $email);
        }
    }

    /** F1 : la vérification factice passe par le même timebox que le garde de session. */
    public function test_unknown_account_waits_for_the_guard_timebox(): void
    {
        config(['auth.timebox_duration' => 150_000]);
        Auth::forgetGuards();

        $start = hrtime(true);
        $this->post('/login', ['email' => 'nobody@example.test', 'password' => 'x'])->assertSessionHasErrors('email');

        $this->assertGreaterThanOrEqual(150, (hrtime(true) - $start) / 1_000_000);
    }

    /** F2 : derrière Caddy, seuls For, Proto et Host sont crus ; Prefix et Port venus du client sont ignorés. */
    public function test_only_the_proxy_headers_caddy_rewrites_are_trusted(): void
    {
        Route::get('/__proxy-probe', fn (Request $request) => [
            'root' => $request->root(),
            'url' => url('/fr'),
            'route' => route('portfolio.home', ['locale' => 'fr']),
            'ip' => $request->ip(),
            'secure' => $request->isSecure(),
        ]);

        $this->get('/__proxy-probe', [
            'X-Forwarded-For' => '203.0.113.9',
            'X-Forwarded-Proto' => 'https',
            'X-Forwarded-Host' => 'example.fr',
            'X-Forwarded-Prefix' => '@evil.example',
            'X-Forwarded-Port' => '8443',
            'REMOTE_ADDR' => '172.18.0.5',
        ])->assertExactJson([
            'root' => 'https://example.fr',
            'url' => 'https://example.fr/fr',
            'route' => 'https://example.fr/fr',
            'ip' => '203.0.113.9',
            'secure' => true,
        ]);

        // Un client direct (adresse publique) n'est pas un proxy : ses en-têtes X-Forwarded-* sont ignorés.
        $this->get('/__proxy-probe', [
            'X-Forwarded-For' => '203.0.113.9',
            'X-Forwarded-Host' => 'evil.example',
            'REMOTE_ADDR' => '198.51.100.20',
        ])
            ->assertJsonPath('ip', '198.51.100.20')
            ->assertJsonMissing(['root' => 'http://evil.example']);
    }

    /** F2 : les liens mis en cache pour tous les visiteurs ne dépendent pas des en-têtes de la requête. */
    public function test_cached_scene_hotspot_links_are_relative(): void
    {
        $this->get('/fr', ['X-Forwarded-Prefix' => '@evil.example', 'X-Forwarded-Host' => 'evil.example', 'REMOTE_ADDR' => '172.18.0.5']);

        foreach (app(PublicSceneReader::class)->forLocale('fr')->hotspots as $hotspot) {
            $this->assertStringStartsWith('/fr#', $hotspot['href']);
        }
    }

    /** F3 : un anonyme ne peut ni remplir le journal pendant un verrouillage, ni effacer les connexions réussies. */
    public function test_anonymous_flooding_cannot_evict_successful_sign_ins(): void
    {
        $admin = User::factory()->administrator()->create(['email' => 'admin@example.test', 'password' => 'Right-pass-123!']);
        LoginJournal::record(request(), true, $admin->id);

        for ($i = 0; $i < 3; $i++) {
            $this->post('/login', ['email' => 'flood@example.test', 'password' => 'x'.$i], ['REMOTE_ADDR' => '198.51.100.30']);
        }
        $afterLock = AdminLoginEvent::query()->count();
        for ($i = 0; $i < 10; $i++) {
            $this->post('/login', ['email' => 'flood@example.test', 'password' => 'y'.$i], ['REMOTE_ADDR' => '198.51.100.30']);
        }
        $this->assertSame($afterLock, AdminLoginEvent::query()->count(), 'Locked-out attempts are not journaled.');

        for ($i = 0; $i < AdminLoginEvent::KEEP + 10; $i++) {
            LoginJournal::record(request(), false, null, 'failed');
        }

        $this->assertSame(1, AdminLoginEvent::query()->where('succeeded', true)->whereNull('reason')->count());
        $this->assertSame(AdminLoginEvent::KEEP, AdminLoginEvent::query()->where('succeeded', false)->count());
    }

    /** F4 : une demande de lien est journalisée comme telle, jamais comme une connexion réussie. */
    public function test_reset_requests_are_not_shown_as_successful_sign_ins(): void
    {
        $admin = User::factory()->administrator()->create(['email' => 'admin@example.test', 'password' => 'Right-pass-123!']);

        $this->post('/forgot-password', ['email' => 'someone@example.test'])->assertSessionHasNoErrors();

        $event = AdminLoginEvent::query()->sole();
        $this->assertFalse($event->succeeded);
        $this->assertSame('reset_requested', $event->reason);

        $this->actingAs($admin)->withSession(['auth_version' => $admin->auth_version])
            ->get('/dashboard/account')
            ->assertInertia(fn (Assert $page) => $page
                ->where('logins.0.succeeded', false)
                ->where('logins.0.reason', 'reset_requested'));
    }

    /** F5 : le jeton de réinitialisation ne quitte pas le serveur dans l'URL envoyée à Sentry. */
    public function test_sentry_scrubber_masks_the_reset_token_in_the_url_path(): void
    {
        $token = Str::random(64);
        $event = Event::createEvent();
        $event->setRequest(['method' => 'GET', 'url' => "https://example.fr/reset-password/{$token}?email=a%40b.test&signature=x"]);
        $transaction = Event::createTransaction();
        $transaction->setRequest(['method' => 'GET', 'url' => "https://example.fr/reset-password/{$token}"]);
        $transaction->setTransaction("/reset-password/{$token}");

        $scrubbed = ScrubSentryEvent::beforeSend($event);
        $scrubbedTransaction = ScrubSentryEvent::beforeSendTransaction($transaction);

        $this->assertSame(['method' => 'GET', 'url' => 'https://example.fr/reset-password/[Filtered]'], $scrubbed->getRequest());
        $this->assertSame('https://example.fr/reset-password/[Filtered]', $scrubbedTransaction->getRequest()['url']);
        $this->assertSame('/reset-password/[Filtered]', $scrubbedTransaction->getTransaction());
        $this->assertSame([ScrubSentryEvent::class, 'beforeSendTransaction'], config('sentry.before_send_transaction'));
    }

    /** F6 : les arguments des fonctions (mot de passe, jeton) sont retirés des traces envoyées à Sentry. */
    public function test_sentry_scrubber_drops_stack_frame_arguments(): void
    {
        $frame = new Frame('attempt', 'SessionGuard.php', 10);
        $frame->setVars(['credentials' => ['email' => 'admin@example.test', 'password' => 'Right-pass-123!']]);
        $event = Event::createEvent();
        $event->setExceptions([new ExceptionDataBag(new \RuntimeException('boom'), new Stacktrace([$frame]))]);
        $event->setStacktrace(new Stacktrace([(new Frame('confirm', 'AccountController.php', 5))->setVars(['password' => 'secret'])]));

        $scrubbed = ScrubSentryEvent::beforeSend($event);

        $this->assertSame([], $scrubbed->getExceptions()[0]->getStacktrace()?->getFrames()[0]->getVars());
        $this->assertSame([], $scrubbed->getStacktrace()?->getFrames()[0]->getVars());
        $this->assertStringNotContainsString('Right-pass', (string) json_encode($scrubbed->getExceptions()[0]->getStacktrace()?->getFrames()[0]->getVars()));
    }
}
