<?php
declare(strict_types=1);

/** Request-independent identity and published-term selection for the instructor workload view. */
final class UcscInstructorWorkloadAccess
{
    public static function resolveInstructorId(?int $roleId, ?int $sessionInstructorId, int $instructorRoleId): int
    {
        if ($roleId === null || $roleId !== $instructorRoleId) {
            throw new DomainException('Instructor workload access is not authorized.');
        }
        if ($sessionInstructorId === null || $sessionInstructorId < 1) {
            throw new DomainException('The authenticated account has no valid instructor profile.');
        }
        return $sessionInstructorId;
    }

    public static function termKey(string $termId, int $revision): string
    {
        if (!preg_match('/^[1-9][0-9]*$/D', $termId) || $revision < 1) {
            throw new InvalidArgumentException('Invalid published term identity.');
        }
        return $termId . '@' . $revision;
    }

    /** Select only a term already returned by the instructor-scoped published-term query. */
    public static function selectPublishedTerm(array $terms, ?string $requestedKey): ?array
    {
        if ($requestedKey === null || $requestedKey === '') return null;
        if (!preg_match('/^([1-9][0-9]*)@([1-9][0-9]*)$/D', $requestedKey, $match)) {
            throw new InvalidArgumentException('Select a valid published academic term.');
        }
        foreach ($terms as $term) {
            if ((string)($term['id'] ?? '') === $match[1] && (int)($term['revision'] ?? 0) === (int)$match[2]) {
                return $term;
            }
        }
        throw new OutOfBoundsException('The selected term is not available in your published workload.');
    }
}
