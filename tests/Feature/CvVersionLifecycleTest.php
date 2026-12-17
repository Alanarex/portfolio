<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Modules\ActivityLog\Models\AuditEvent;
use Modules\Profile\Models\CvVersion;
use Modules\Profile\Models\Profile;
use Modules\Settings\Models\SiteSetting;
use Tests\TestCase;

/** Modification et suppression des versions de CV, et leur effet sur le téléchargement public. */
final class CvVersionLifecycleTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('cv');
        Profile::factory()->create([
            'key' => 'main',
            'is_published' => true,
            'published_at' => now(),
        ]);
        $settings = SiteSetting::factory()->create(['key' => 'main', 'default_locale' => 'fr']);
        $settings->featureFlags()->updateOrCreate(['key' => 'cv'], ['enabled' => true]);
    }

    public function test_archiving_a_published_version_withdraws_the_public_download(): void
    {
        $admin = $this->signedInAdmin();
        $version = $this->publishFrenchCv('2026.1');
        $this->get('/fr/cv')->assertOk()->assertDownload('cv-fr-2026.1.pdf');

        $this->put("/dashboard/cv-versions/{$version->id}", $this->payload('2026.1', published: false, archived: true))
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $version->refresh();
        self::assertNull($version->published_at);
        self::assertNotNull($version->archived_at);
        Storage::disk('cv')->assertExists((string) $version->path);
        $this->get('/fr/cv')->assertNotFound();
        self::assertTrue(AuditEvent::query()
            ->where('action', 'cv-version.updated')
            ->where('subject_id', (string) $version->id)
            ->where('actor_user_id', $admin->id)
            ->exists());
    }

    public function test_replacing_the_document_deletes_the_previous_file_and_serves_the_new_one(): void
    {
        $this->signedInAdmin();
        $version = $this->publishFrenchCv('2026.1');
        $oldPath = (string) $version->path;

        $this->put("/dashboard/cv-versions/{$version->id}", [
            ...$this->payload('2026.2'),
            'document' => $this->pdf('second'),
        ])->assertRedirect()->assertSessionHasNoErrors();

        $version->refresh();
        self::assertNotSame($oldPath, $version->path);
        Storage::disk('cv')->assertMissing($oldPath);
        Storage::disk('cv')->assertExists((string) $version->path);
        $this->get('/fr/cv')->assertOk()->assertDownload('cv-fr-2026.2.pdf');
    }

    public function test_an_update_cannot_publish_an_unverified_or_archived_version(): void
    {
        $this->signedInAdmin();
        $version = $this->publishFrenchCv('2026.1');

        $this->put("/dashboard/cv-versions/{$version->id}", $this->payload('2026.1', verified: false))
            ->assertSessionHasErrors('published');
        $this->put("/dashboard/cv-versions/{$version->id}", $this->payload('2026.1', archived: true))
            ->assertSessionHasErrors('archived');

        $this->get('/fr/cv')->assertOk();
    }

    public function test_deleting_the_published_version_removes_its_file_and_the_public_download(): void
    {
        $this->signedInAdmin();
        $version = $this->publishFrenchCv('2026.1');
        $path = (string) $version->path;

        $this->delete("/dashboard/cv-versions/{$version->id}")
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        self::assertFalse(CvVersion::query()->whereKey($version->id)->exists());
        Storage::disk('cv')->assertMissing($path);
        $this->get('/fr/cv')->assertNotFound();
        self::assertTrue(AuditEvent::query()
            ->where('action', 'cv-version.deleted')
            ->where('subject_id', (string) $version->id)
            ->exists());
    }

    public function test_deleting_an_unknown_version_returns_not_found(): void
    {
        $this->signedInAdmin();

        $this->delete('/dashboard/cv-versions/999999')->assertNotFound();
    }

    public function test_only_the_administrator_can_update_or_delete_a_version(): void
    {
        $this->signedInAdmin();
        $version = $this->publishFrenchCv('2026.1');
        $this->app['auth']->forgetGuards();
        $this->flushSession();

        $this->put("/dashboard/cv-versions/{$version->id}", $this->payload('2026.1'))->assertRedirect('/login');
        $this->delete("/dashboard/cv-versions/{$version->id}")->assertRedirect('/login');

        $visitor = User::factory()->create();
        $this->actingAs($visitor)->withSession(['auth_version' => $visitor->auth_version]);
        $this->put("/dashboard/cv-versions/{$version->id}", $this->payload('2026.1', published: false))->assertForbidden();
        $this->delete("/dashboard/cv-versions/{$version->id}")->assertForbidden();

        self::assertNotNull($version->refresh()->published_at);
        Storage::disk('cv')->assertExists((string) $version->path);
    }

    private function signedInAdmin(): User
    {
        $admin = User::factory()->administrator()->create();
        $this->actingAs($admin)->withSession(['auth_version' => $admin->auth_version]);

        return $admin;
    }

    private function publishFrenchCv(string $versionLabel): CvVersion
    {
        $this->post('/dashboard/cv-versions', [...$this->payload($versionLabel), 'document' => $this->pdf()])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        return CvVersion::query()->where('version_label', $versionLabel)->sole();
    }

    /** @return array<string, mixed> */
    private function payload(
        string $versionLabel,
        bool $verified = true,
        bool $published = true,
        bool $archived = false,
    ): array {
        return [
            'locale' => 'fr',
            'label' => 'CV français',
            'version_label' => $versionLabel,
            'is_verified' => $verified,
            'published' => $published,
            'archived' => $archived,
        ];
    }

    private function pdf(string $marker = 'first'): UploadedFile
    {
        return UploadedFile::fake()->createWithContent(
            'cv.pdf',
            "%PDF-1.4\n% {$marker}\n1 0 obj\n<< /Type /Catalog >>\nendobj\n%%EOF",
        );
    }
}
