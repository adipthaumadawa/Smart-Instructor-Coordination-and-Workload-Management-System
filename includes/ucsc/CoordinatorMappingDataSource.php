<?php
declare(strict_types=1);

/** Read-only data contract used by the coordinator mapping preview. */
interface UcscCoordinatorMappingDataSource
{
    public function schemaReadiness(): array;
    public function listDraftTerms(): array;
    public function listCourseOfferings(string $termId, int $revision): array;
    public function listTermRoster(string $termId): array;
    public function listRequirements(string $academicYear, int $semester): array;
    public function listRequirementInstructors(string $termId, string $requirementId, string $academicYear, int $semester): array;
    public function findRequirementMapping(string $requirementId): ?array;
    public function findAllocationIdentities(string $offeringId, string $category, string $occurrenceKey, array $instructorIds): array;
    public function listDraftMappings(string $termId, int $revision): array;
    public function listMappingHistory(string $termId, int $revision): array;
}
