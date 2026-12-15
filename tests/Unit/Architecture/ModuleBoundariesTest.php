<?php

declare(strict_types=1);

namespace Tests\Unit\Architecture;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * Enforces the module boundaries described in docs/adr/0001-modular-monolith.md:
 * code outside a module may only use that module's Contracts, Data and Enums namespaces.
 */
final class ModuleBoundariesTest extends TestCase
{
    private const PUBLIC_LAYERS = ['Contracts', 'Data', 'Enums'];

    /** database/ is left out on purpose: seeders and factories may build any module's models. */
    private const SCANNED_DIRECTORIES = ['app', 'Modules', 'routes', 'resources/views'];

    /**
     * Known violations, by file. This list must only shrink: fix the code instead of adding to it.
     *
     * @var array<string, list<string>>
     */
    private const ALLOWED = [
        // Dashboard counters: replace with per-module stats contracts (ADR-0001, action item 2).
        'app/Http/Controllers/DashboardHomeController.php' => [
            'Modules\ActivityLog\Models\AuditEvent',
            'Modules\Career\Models\Experience',
            'Modules\Posts\Models\Post',
            'Modules\Projects\Models\Project',
            'Modules\Skills\Models\Skill',
        ],
        // Hero portrait URL: expose it through PublicProfileReader or a Profile contract.
        'resources/views/portfolio/home.blade.php' => [
            'Modules\Profile\Infrastructure\PublishedPortrait',
        ],
    ];

    public function test_modules_are_only_reached_through_their_public_namespaces(): void
    {
        $violations = array_values(array_diff($this->findViolations(), $this->allowedViolations()));

        $this->assertSame(
            [],
            $violations,
            "Code outside a module may only use its \\Contracts, \\Data and \\Enums namespaces.\n"
            .'Add a contract in the owning module instead (see docs/adr/0001-modular-monolith.md).',
        );
    }

    public function test_allow_list_has_no_stale_entries(): void
    {
        $stale = array_values(array_diff($this->allowedViolations(), $this->findViolations()));

        $this->assertSame([], $stale, 'These violations are fixed: remove them from ModuleBoundariesTest::ALLOWED.');
    }

    public function test_scanner_sees_cross_module_references(): void
    {
        $this->assertContains(
            'Modules/Portfolio/Http/Controllers/PublicPortfolioController.php: Modules\Projects\Contracts\PublicProjectReader',
            $this->findReferences(),
            'The scanner no longer finds known cross-module references; the test would pass vacuously.',
        );
    }

    /** @return list<string> "path: Fully\Qualified\Name" entries that break the rule. */
    private function findViolations(): array
    {
        return array_values(array_filter(
            $this->findReferences(),
            static function (string $reference): bool {
                $class = explode(': ', $reference, 2)[1];
                $layer = explode('\\', $class)[2];

                return ! in_array($layer, self::PUBLIC_LAYERS, true);
            },
        ));
    }

    /** @return list<string> Every reference to another module's namespace, as "path: Fully\Qualified\Name". */
    private function findReferences(): array
    {
        $root = dirname(__DIR__, 3);
        $references = [];

        foreach (self::SCANNED_DIRECTORIES as $directory) {
            $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root.'/'.$directory));

            /** @var SplFileInfo $file */
            foreach ($files as $file) {
                if (! $file->isFile() || $file->getExtension() !== 'php') {
                    continue;
                }

                $path = substr($file->getPathname(), strlen($root) + 1);
                $owner = preg_match('#^Modules/([^/]+)/#', $path, $match) === 1 ? $match[1] : null;

                preg_match_all(
                    '/(?<![\w\\\\])\\\\?(Modules\\\\(\w+)\\\\\w+(?:\\\\\w+)*)/',
                    (string) file_get_contents($file->getPathname()),
                    $matches,
                    PREG_SET_ORDER,
                );

                foreach ($matches as [, $class, $module]) {
                    if ($module !== $owner) {
                        $references[] = $path.': '.$class;
                    }
                }
            }
        }

        $references = array_values(array_unique($references));
        sort($references);

        return $references;
    }

    /** @return list<string> */
    private function allowedViolations(): array
    {
        $allowed = [];

        foreach (self::ALLOWED as $path => $classes) {
            foreach ($classes as $class) {
                $allowed[] = $path.': '.$class;
            }
        }

        return $allowed;
    }
}
