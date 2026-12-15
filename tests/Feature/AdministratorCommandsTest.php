<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * admin:provision and admin:reset-password are the only ways to create or recover the
 * single administrator, so they must enforce the same password policy as the web flows.
 */
final class AdministratorCommandsTest extends TestCase
{
    use RefreshDatabase;

    private const STRONG = 'Correct-Horse-9-Battery';

    protected function setUp(): void
    {
        parent::setUp();
        Log::spy();
    }

    public function test_provision_creates_the_single_administrator_with_a_normalized_email(): void
    {
        $this->artisan('admin:provision', ['email' => '  Admin@Example.TEST '])
            ->expectsQuestion('Administrator password', self::STRONG)
            ->expectsQuestion('Confirm administrator password', self::STRONG)
            ->expectsOutput('Administrator provisioned.')
            ->assertSuccessful();

        $administrator = User::query()->sole();
        self::assertSame('admin@example.test', $administrator->email);
        self::assertTrue($administrator->is_administrator);
        self::assertSame(1, $administrator->auth_version);
        self::assertTrue(Hash::check(self::STRONG, $administrator->password));
        $this->assertAudited('admin.provision.succeeded');
    }

    public function test_provision_asks_for_the_email_when_it_is_not_given(): void
    {
        $this->artisan('admin:provision')
            ->expectsQuestion('Administrator email', 'asked@example.test')
            ->expectsQuestion('Administrator password', self::STRONG)
            ->expectsQuestion('Confirm administrator password', self::STRONG)
            ->assertSuccessful();

        self::assertSame('asked@example.test', User::query()->sole()->email);
    }

    public function test_provision_refuses_a_second_administrator(): void
    {
        $first = User::factory()->administrator()->create(['email' => 'first@example.test']);
        $hash = $first->password;

        $this->artisan('admin:provision', ['email' => 'second@example.test'])
            ->expectsQuestion('Administrator password', self::STRONG)
            ->expectsQuestion('Confirm administrator password', self::STRONG)
            ->expectsOutput('An administrator already exists.')
            ->assertFailed();

        self::assertSame(1, User::query()->count());
        self::assertSame($hash, $first->fresh()?->password);
        $this->assertAudited('admin.provision.failed', 'administrator_exists');
    }

    public function test_reprovisioning_the_same_email_rotates_the_password_and_revokes_sessions(): void
    {
        $administrator = User::factory()->administrator()->create([
            'email' => 'admin@example.test',
            'auth_version' => 3,
        ]);

        $this->artisan('admin:provision', ['email' => 'admin@example.test'])
            ->expectsQuestion('Administrator password', self::STRONG)
            ->expectsQuestion('Confirm administrator password', self::STRONG)
            ->assertSuccessful();

        $fresh = $administrator->fresh();
        self::assertNotNull($fresh);
        self::assertSame(4, $fresh->auth_version);
        self::assertNull($fresh->remember_token);
        self::assertTrue(Hash::check(self::STRONG, $fresh->password));
        self::assertSame(1, User::query()->count());
    }

    #[DataProvider('rejectedPasswords')]
    public function test_provision_rejects_passwords_outside_the_shared_policy(string $password, string $confirmation): void
    {
        $this->artisan('admin:provision', ['email' => 'admin@example.test'])
            ->expectsQuestion('Administrator password', $password)
            ->expectsQuestion('Confirm administrator password', $confirmation)
            ->assertFailed();

        self::assertSame(0, User::query()->count());
        $this->assertAudited('admin.provision.failed', 'validation');
    }

    public function test_provision_rejects_an_invalid_email(): void
    {
        $this->artisan('admin:provision', ['email' => 'not-an-email'])
            ->expectsQuestion('Administrator password', self::STRONG)
            ->expectsQuestion('Confirm administrator password', self::STRONG)
            ->assertFailed();

        self::assertSame(0, User::query()->count());
    }

    public function test_reset_password_rotates_the_password_and_revokes_sessions(): void
    {
        $administrator = User::factory()->administrator()->create(['auth_version' => 2]);
        $visitor = User::factory()->create();
        $visitorHash = $visitor->password;

        $this->artisan('admin:reset-password')
            ->expectsQuestion('New administrator password', self::STRONG)
            ->expectsQuestion('Confirm administrator password', self::STRONG)
            ->expectsOutput('Administrator password reset and active sessions revoked.')
            ->assertSuccessful();

        $fresh = $administrator->fresh();
        self::assertNotNull($fresh);
        self::assertTrue(Hash::check(self::STRONG, $fresh->password));
        self::assertSame(3, $fresh->auth_version);
        self::assertNull($fresh->remember_token);
        self::assertSame($visitorHash, $visitor->fresh()?->password);
        $this->assertAudited('admin.password_reset.succeeded');
    }

    #[DataProvider('rejectedPasswords')]
    public function test_reset_password_rejects_passwords_outside_the_shared_policy(string $password, string $confirmation): void
    {
        $administrator = User::factory()->administrator()->create();
        $hash = $administrator->password;

        $this->artisan('admin:reset-password')
            ->expectsQuestion('New administrator password', $password)
            ->expectsQuestion('Confirm administrator password', $confirmation)
            ->assertFailed();

        self::assertSame($hash, $administrator->fresh()?->password);
        self::assertSame(1, $administrator->fresh()?->auth_version);
        $this->assertAudited('admin.password_reset.failed', 'validation');
    }

    public function test_reset_password_fails_cleanly_without_an_administrator(): void
    {
        User::factory()->create();

        $this->artisan('admin:reset-password')
            ->expectsOutput('No administrator exists.')
            ->assertFailed();

        $this->assertAudited('admin.password_reset.failed', 'administrator_missing');
    }

    public function test_commands_never_log_the_typed_password(): void
    {
        $this->artisan('admin:provision', ['email' => 'admin@example.test'])
            ->expectsQuestion('Administrator password', self::STRONG)
            ->expectsQuestion('Confirm administrator password', self::STRONG)
            ->assertSuccessful();
        $this->artisan('admin:reset-password')
            ->expectsQuestion('New administrator password', 'Weak')
            ->expectsQuestion('Confirm administrator password', 'Weak')
            ->assertFailed();

        Log::shouldNotHaveReceived('info', [
            \Mockery::on(fn (mixed $message): bool => is_string($message) && str_contains($message, self::STRONG)),
            \Mockery::any(),
        ]);
        Log::shouldNotHaveReceived('info', [
            \Mockery::any(),
            \Mockery::on(fn (mixed $context): bool => str_contains((string) json_encode($context), self::STRONG)
                || str_contains((string) json_encode($context), 'Weak')),
        ]);
    }

    /** @return iterable<string, array{string, string}> */
    public static function rejectedPasswords(): iterable
    {
        yield 'too short' => ['Ab1!short', 'Ab1!short'];
        yield 'no symbol' => ['Abcdefghijk12', 'Abcdefghijk12'];
        yield 'no uppercase' => ['abcdefghij1!x', 'abcdefghij1!x'];
        yield 'no lowercase' => ['ABCDEFGHIJ1!X', 'ABCDEFGHIJ1!X'];
        yield 'no number' => ['Abcdefghijk!x', 'Abcdefghijk!x'];
        yield 'confirmation differs' => [self::STRONG, self::STRONG.'x'];
        yield 'empty' => ['', ''];
    }

    private function assertAudited(string $event, ?string $reason = null): void
    {
        Log::shouldHaveReceived('info')
            ->withArgs(fn (string $message, array $context = []): bool => $message === 'security.audit'
                && ($context['event'] ?? null) === $event
                && ($reason === null || ($context['reason'] ?? null) === $reason))
            ->atLeast()->once();
    }
}
