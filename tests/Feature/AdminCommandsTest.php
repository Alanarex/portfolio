<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

final class AdminCommandsTest extends TestCase
{
    use RefreshDatabase;

    // Mots de passe factices générés à l'exécution (aucun secret en clair dans le dépôt).
    private static string $strong;

    private static string $other;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        self::$strong = Str::random(10).'#Zz9?';
        self::$other = Str::random(10).'!Aa1-';
    }

    public function test_provision_creates_the_single_administrator_with_a_hashed_password(): void
    {
        $this->artisan('admin:provision', ['email' => '  Admin@Example.TEST '])
            ->expectsQuestion('Administrator password', self::$strong)
            ->expectsQuestion('Confirm administrator password', self::$strong)
            ->expectsOutput('Administrator provisioned.')
            ->assertSuccessful();

        $admin = User::query()->sole();
        self::assertSame('admin@example.test', $admin->email);
        self::assertTrue($admin->isAdministrator());
        self::assertNotSame(self::$strong, $admin->password);
        self::assertTrue(Hash::check(self::$strong, $admin->password));
        self::assertSame(1, $admin->auth_version);
    }

    public function test_provision_rejects_weak_or_mismatched_passwords_and_invalid_emails(): void
    {
        $this->artisan('admin:provision', ['email' => 'admin@example.test'])
            ->expectsQuestion('Administrator password', 'short')
            ->expectsQuestion('Confirm administrator password', 'short')
            ->assertFailed();

        $this->artisan('admin:provision', ['email' => 'admin@example.test'])
            ->expectsQuestion('Administrator password', self::$strong)
            ->expectsQuestion('Confirm administrator password', self::$other)
            ->assertFailed();

        $this->artisan('admin:provision', ['email' => 'not-an-email'])
            ->expectsQuestion('Administrator password', self::$strong)
            ->expectsQuestion('Confirm administrator password', self::$strong)
            ->assertFailed();

        self::assertSame(0, User::query()->count());
    }

    public function test_provision_refuses_a_second_administrator(): void
    {
        User::factory()->administrator()->create(['email' => 'first@example.test']);

        $this->artisan('admin:provision', ['email' => 'second@example.test'])
            ->expectsQuestion('Administrator password', self::$strong)
            ->expectsQuestion('Confirm administrator password', self::$strong)
            ->expectsOutput('An administrator already exists.')
            ->assertFailed();

        self::assertSame(1, User::query()->where('is_administrator', true)->count());
        self::assertFalse(User::query()->where('email', 'second@example.test')->exists());
    }

    public function test_reprovisioning_the_same_administrator_rotates_the_password_and_revokes_sessions(): void
    {
        $admin = User::factory()->administrator()->create([
            'email' => 'admin@example.test',
            'password' => self::$other,
            'remember_token' => 'remembered',
        ]);
        $version = $admin->auth_version;

        $this->artisan('admin:provision', ['email' => 'admin@example.test'])
            ->expectsQuestion('Administrator password', self::$strong)
            ->expectsQuestion('Confirm administrator password', self::$strong)
            ->assertSuccessful();

        $admin->refresh();
        self::assertSame(1, User::query()->count());
        self::assertTrue(Hash::check(self::$strong, $admin->password));
        self::assertNull($admin->remember_token);
        self::assertSame($version + 1, $admin->auth_version);
    }

    public function test_reset_password_fails_without_an_administrator(): void
    {
        $this->artisan('admin:reset-password')
            ->expectsOutput('No administrator exists.')
            ->assertFailed();
    }

    public function test_reset_password_rotates_the_hash_and_invalidates_existing_sessions(): void
    {
        $admin = User::factory()->administrator()->create([
            'password' => self::$other,
            'remember_token' => 'remembered',
        ]);
        $version = $admin->auth_version;

        $this->artisan('admin:reset-password')
            ->expectsQuestion('New administrator password', self::$strong)
            ->expectsQuestion('Confirm administrator password', self::$strong)
            ->assertSuccessful();

        $admin->refresh();
        self::assertTrue(Hash::check(self::$strong, $admin->password));
        self::assertNull($admin->remember_token);
        self::assertSame($version + 1, $admin->auth_version);

        // Une session ouverte avant la réinitialisation est renvoyée vers la connexion.
        $this->actingAs($admin)
            ->withSession(['auth_version' => $version])
            ->get('/dashboard')
            ->assertRedirect('/login');
    }

    public function test_reset_password_rejects_a_weak_password_without_changing_anything(): void
    {
        $admin = User::factory()->administrator()->create(['password' => self::$other]);
        $version = $admin->auth_version;

        $this->artisan('admin:reset-password')
            ->expectsQuestion('New administrator password', 'weakpassword')
            ->expectsQuestion('Confirm administrator password', 'weakpassword')
            ->assertFailed();

        $admin->refresh();
        self::assertTrue(Hash::check(self::$other, $admin->password));
        self::assertSame($version, $admin->auth_version);
    }
}
