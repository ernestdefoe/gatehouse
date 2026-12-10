<?php

namespace ErnestDefoe\Gatehouse;

use Flarum\User\User;
use Illuminate\Contracts\Cache\Repository;

/**
 * A member's standing in the queue: null for everybody Gatehouse never held,
 * otherwise pending, approved or declined.
 *
 * The permission lock asks on every request a signed-in member makes, so the
 * answer is cached per member. It changes only through Gatehouse itself (a
 * hold, a decision, a deleted member), and each of those calls changed().
 */
class Standing
{
    private const TTL = 86400;

    public function __construct(private Repository $cache, private PendingCount $pending)
    {
    }

    public function of(User $user): ?string
    {
        // A guest, and an account still being created (it has no id yet: fof/anti-spam asks
        // can() about a member while they sign up), were never held.
        if ($user->isGuest() || $user->id === null) {
            return null;
        }

        // An empty string for "never held": the cache treats a stored null as a miss.
        $userId = (int) $user->id;
        $status = $this->cache->remember(
            $this->key($userId),
            self::TTL,
            fn () => (string) Applicant::query()->whereKey($userId)->value('status')
        );

        return $status === '' ? null : $status;
    }

    public function locksOut(User $user): bool
    {
        return Applicant::locksOutStatus($this->of($user));
    }

    /** A member's place in the queue changed: forget their standing and the waiting count. */
    public function changed(int $userId): void
    {
        $this->cache->forget($this->key($userId));
        $this->pending->forget();
    }

    private function key(int $userId): string
    {
        return 'ernestdefoe-gatehouse.standing.'.$userId;
    }
}
