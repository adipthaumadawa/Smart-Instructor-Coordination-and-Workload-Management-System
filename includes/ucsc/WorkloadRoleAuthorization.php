<?php
declare(strict_types=1);

/** Narrow UCSC application capabilities mapped only to existing role IDs. */
final class UcscWorkloadRoleAuthorization
{
    private const CAPABILITIES = [
        'ucsc_view_own_workload' => ['instructor'],
        'ucsc_view_workload_distribution' => ['chief_coordinator', 'director'],
        'ucsc_mapping_write' => ['coordinator'],
        'ucsc_sync_execute' => ['coordinator'],
        'ucsc_mapping_review' => ['chief_coordinator'],
        'ucsc_roster_confirm' => ['chief_coordinator'],
    ];

    /** @param array<string,int> $roleIds Existing role constants keyed by stable application role keys. */
    public function __construct(private array $roleIds)
    {
        foreach (['instructor','coordinator','chief_coordinator','director'] as $key) {
            if (!isset($roleIds[$key]) || !is_int($roleIds[$key]) || $roleIds[$key] < 1) {
                throw new InvalidArgumentException('Existing UCSC role identifiers are incomplete.');
            }
        }
    }

    public static function supports(string $capability): bool
    {
        return isset(self::CAPABILITIES[$capability]);
    }

    public function allows(string $capability, int $roleId): bool
    {
        if (!isset(self::CAPABILITIES[$capability])) return false;
        foreach (self::CAPABILITIES[$capability] as $roleKey) {
            if ($this->roleIds[$roleKey] === $roleId) return true;
        }
        return false;
    }
}
