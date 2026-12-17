<?php

declare(strict_types=1);

namespace App\Core\Security;

use App\Models\AdminLoginEvent;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;

/**
 * Journal des connexions de l'administrateur. Deux lots sont conservés séparément : les événements prouvés
 * (connexion réussie, réinitialisation menée au bout) et tout ce qu'un anonyme peut déclencher (échecs,
 * demandes de réinitialisation). Inonder le second ne peut donc jamais effacer le premier.
 */
final class LoginJournal
{
    public static function record(Request $request, bool $succeeded, ?int $userId, ?string $reason = null): void
    {
        AdminLoginEvent::query()->create([
            'user_id' => $userId,
            'succeeded' => $succeeded,
            'reason' => $reason,
            'ip_masked' => IpMask::mask($request->ip()),
            'user_agent' => mb_substr((string) $request->userAgent(), 0, 255),
        ]);

        self::prune(self::trusted(AdminLoginEvent::query()));
        self::prune(self::untrusted(AdminLoginEvent::query()));
    }

    /**
     * @param  Builder<AdminLoginEvent>  $query
     * @return Builder<AdminLoginEvent>
     */
    public static function trusted(Builder $query): Builder
    {
        return $query->where('succeeded', true)
            ->where(fn (Builder $q) => $q->whereNull('reason')->orWhere('reason', '!=', 'reset_requested'));
    }

    /**
     * @param  Builder<AdminLoginEvent>  $query
     * @return Builder<AdminLoginEvent>
     */
    public static function untrusted(Builder $query): Builder
    {
        return $query->where(fn (Builder $q) => $q->where('succeeded', false)->orWhere('reason', 'reset_requested'));
    }

    /** @param  Builder<AdminLoginEvent>  $bucket */
    private static function prune(Builder $bucket): void
    {
        $threshold = (clone $bucket)->orderByDesc('id')->skip(AdminLoginEvent::KEEP)->value('id');
        if ($threshold !== null) {
            $bucket->where('id', '<=', $threshold)->delete();
        }
    }
}
