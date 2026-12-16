<?php

declare(strict_types=1);

namespace Orchestra\Seating\Seating;

use Closure;

/**
 * Who is seated: the accepted participants of the project who are active and have an orchestra
 * role. Whether someone plays is decided by their participation in orchestra-projects (since 0.57
 * also for conductors and the staff of a project), not here.
 */
final class Eligibility
{
    /**
     * @param list<int> $acceptedUserIds
     * @param Closure(int $userId): ?list<string> $roles The orchestra roles of an active member,
     *        null for users who are inactive or have no orchestra role
     * @return list<int>
     */
    public static function people(array $acceptedUserIds, Closure $roles): array
    {
        return \array_values(\array_filter(
            $acceptedUserIds,
            static fn (int $userId): bool => ($roles($userId) ?? []) !== []
        ));
    }
}
