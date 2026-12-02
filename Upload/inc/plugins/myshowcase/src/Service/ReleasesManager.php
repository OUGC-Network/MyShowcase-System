<?php

declare(strict_types=1);

namespace MyShowcase\Service;

use InvalidArgumentException;
use MyShowcase\Entity\EntryEntity;
use MyShowcase\Enum\ContentStatuses;
use MyShowcase\Repository\FieldValuesRepository;
use MyShowcase\Repository\ReleasesRepository;
use MyShowcase\Showcase;
use MyShowcase\Util\FeatureFlags;
use RuntimeException;

use function MyShowcase\Plugin\Functions\collectionGet;
use function MyShowcase\Plugin\Functions\fieldDataGet;

class ReleasesManager
{
    private readonly ReleasesRepository $releases;

    public function __construct(private readonly Showcase $showcase)
    {
        $this->releases = new ReleasesRepository($this->showcase->database, $this->showcase->showcase);
    }

    /**
     * @param array<string, mixed> $releaseData version, changelog, is_draft, status (optional)
     * @param list<array<string, mixed>> $files Each: upload (FILES slice), field_id, target_field_id, target_value_id,
     *     output_sha1, output_size, output_file_name
     */
    public function createForEntry(int $entryId, array $releaseData, array $files): int
    {
        $this->assertReleasesEnabled();

        $flags = $this->featureFlags();

        $isDraft = !empty($releaseData['is_draft']);

        if ($isDraft && !$flags->releasesAllowDrafts()) {
            throw new InvalidArgumentException('Draft releases are disabled for this collection.');
        }

        $entryRow = $this->showcase->entries_repository->queryEntry(
            ["entry_id='{$entryId}'"],
            ['entry_id', 'user_id', 'public_id', 'post_hash', 'status']
        );

        if (empty($entryRow['entry_id'])) {
            throw new InvalidArgumentException('Unknown entry.');
        }

        $entry = $this->showcase->entries_manager->generateEntry($entryRow);

        if (!$this->canManageRelease($entry)) {
            throw new RuntimeException('No permission to create a release for this entry.');
        }

        foreach ($files as $file) {
            $this->validateReleaseFileMeta($file, $flags);
            $this->assertTargetValueId((int)$file['target_field_id'], (string)$file['target_value_id']);
        }

        $version = $this->normalizeVersion((string)($releaseData['version'] ?? ''));

        if ($version === '') {
            throw new InvalidArgumentException('Release version is required.');
        }

        $releaseId = $this->releases->insert([
            'showcase_id' => $this->showcase->showcase->showcase_id,
            'entry_id' => $entryId,
            'version' => $version,
            'changelog' => (string)($releaseData['changelog'] ?? ''),
            'status' => $isDraft ? ContentStatuses::VisibleApproved : ContentStatuses::VisibleApproved,
            'is_draft' => $isDraft ? 1 : 0,
            'is_archived' => 0,
            'published_at' => $isDraft ? null : new \DateTime('@' . TIME_NOW),
            'dateline' => new \DateTime('@' . TIME_NOW),
            'user_id' => (int)$this->showcase->current_user->uid,
            'ipaddress' => $this->showcase->mybb->session->packedip,
        ]);

        foreach ($files as $file) {
            $fieldId = (int)$file['field_id'];
            $fieldDefinition = $this->fieldDefinitionById($fieldId);

            if ($fieldDefinition === null) {
                throw new InvalidArgumentException(
                    'Unknown attachment field for release file (field_id=' . $fieldId . ').'
                );
            }

            $upload = $file['upload'];

            if (!is_array($upload) || empty($upload['tmp_name'])) {
                throw new InvalidArgumentException('Release file upload is missing.');
            }

            $fileHash = hash_file('sha256', (string)$upload['tmp_name']);

            if ($fileHash === false || $fileHash === '') {
                throw new RuntimeException('Could not hash release file.');
            }

            $result = $this->showcase->attachments_manager->uploadAttachment(
                $upload,
                $entry,
                $fieldId,
                $fieldDefinition
            );

            if (!empty($result['error'])) {
                throw new RuntimeException((string)$result['error']);
            }

            $attachmentId = (int)($result['attachment_id'] ?? 0);

            if ($attachmentId <= 0) {
                throw new RuntimeException('Release file upload did not return an attachment id.');
            }

            $this->showcase->attachments_repository->updateAttachment([
                'release_id' => $releaseId,
                'target_field_id' => (int)$file['target_field_id'],
                'target_value_id' => $this->showcase->database->escape_string((string)$file['target_value_id']),
                'file_hash' => $fileHash,
                'output_sha1' => $this->normalizeSha1((string)$file['output_sha1']),
                'output_size' => (int)$file['output_size'],
                'output_file_name' => $this->normalizeOutputFileName((string)$file['output_file_name']),
            ], $attachmentId);
        }

        $this->syncEntryCaches((int)$this->showcase->showcase->showcase_id, $entryId);

        return $releaseId;
    }

    public function publish(int $releaseId, ?string $changelog = null): void
    {
        $this->assertReleasesEnabled();

        $release = $this->releases->getById($releaseId);

        if ($release === null) {
            throw new InvalidArgumentException('Unknown release.');
        }

        $this->assertReleasePermission((int)$release['entry_id']);

        $update = [];

        if ($changelog !== null) {
            $update['changelog'] = $changelog;
        }

        if ($update !== []) {
            $this->releases->updateRelease($releaseId, $update);
        }

        $this->releases->updateRelease($releaseId, ['is_draft' => 0]);
        $this->releases->updateStatus($releaseId, ContentStatuses::VisibleApproved, TIME_NOW);

        $this->syncEntryCaches((int)$release['showcase_id'], (int)$release['entry_id']);
    }

    public function archive(int $releaseId): void
    {
        $this->assertReleasesEnabled();

        $release = $this->requireRelease($releaseId);

        $this->assertReleasePermission((int)$release['entry_id']);

        $this->releases->setArchived($releaseId, true);

        $this->syncEntryCaches((int)$release['showcase_id'], (int)$release['entry_id']);
    }

    public function unarchive(int $releaseId): void
    {
        $this->assertReleasesEnabled();

        $flags = $this->featureFlags();

        if (!$flags->releasesAllowArchived()) {
            throw new InvalidArgumentException('Archived releases are disabled for this collection.');
        }

        $release = $this->requireRelease($releaseId);

        $this->assertReleasePermission((int)$release['entry_id']);

        $this->releases->setArchived($releaseId, false);

        $this->syncEntryCaches((int)$release['showcase_id'], (int)$release['entry_id']);
    }

  /** @return array<string, mixed>|null */
    public function defaultReleaseForEntry(int $showcaseId, int $entryId): ?array
    {
        return $this->releases->defaultRelease($showcaseId, $entryId, false);
    }

    public function incrementReleaseDownloads(int $releaseId, int $showcaseId, int $entryId): void
    {
        $flags = $this->featureFlags();

        if (!$flags->releasesTrackDownloads()) {
            return;
        }

        $release = $this->releases->getById($releaseId);

        if ($release === null || (int)$release['showcase_id'] !== $showcaseId || (int)$release['entry_id'] !== $entryId) {
            return;
        }

        $this->releases->incrementDownloads($releaseId);

        $entryRow = $this->showcase->entries_repository->queryEntry(
            ["entry_id='{$entryId}'"],
            ['entry_id', 'user_id', 'public_id', 'post_hash']
        );

        if (empty($entryRow['entry_id'])) {
            return;
        }

        $entry = $this->showcase->entries_manager->generateEntry($entryRow);

        $total = $this->sumReleaseDownloads($showcaseId, $entryId);

        $this->setReadOnlyField($entry, 'downloads_total', $total);

        $this->showcase->entries_repository->updateEntry($entry, $this->showcase->collection_fields);
    }

    public function syncEntryCaches(int $showcaseId, int $entryId): void
    {
        $flags = $this->featureFlags();

        if (!$flags->releasesEnabled()) {
            return;
        }

        $entryRow = $this->showcase->entries_repository->queryEntry(
            ["entry_id='{$entryId}'"],
            ['entry_id', 'user_id', 'public_id', 'post_hash']
        );

        if (empty($entryRow['entry_id'])) {
            return;
        }

        $entry = $this->showcase->entries_manager->generateEntry($entryRow);

        $default = $this->releases->defaultRelease($showcaseId, $entryId, false);

        if ($default !== null) {
            $this->setReadOnlyField($entry, 'current_version', (string)$default['version']);
            $this->setReadOnlyField($entry, 'latest_release_at', (string)($default['published_at'] ?? ''));

            // Multi-file cache uses attachment_id list joined by FieldValuesRepository::CACHE_DELIMITER
            // (EntriesManager::writeFileList(), same pattern as FieldValuesRepository::cacheOf()).
            $attachmentIds = [];

            foreach ($this->releases->getFilesForRelease((int)$default['release_id']) as $fileRow) {
                if (!empty($fileRow['attachment_id'])) {
                    $attachmentIds[] = (string)(int)$fileRow['attachment_id'];
                }
            }

            $this->setReadOnlyField($entry, 'patch_files', FieldValuesRepository::cacheOf($attachmentIds));
        }

        if ($flags->releasesTrackDownloads()) {
            $this->setReadOnlyField($entry, 'downloads_total', $this->sumReleaseDownloads($showcaseId, $entryId));
        }

        $this->showcase->entries_repository->updateEntry($entry, $this->showcase->collection_fields);
    }

    private function sumReleaseDownloads(int $showcaseId, int $entryId): int
    {
        $total = 0;

        foreach ($this->releases->listForEntry($showcaseId, $entryId, true, true) as $row) {
            $total += (int)($row['downloads'] ?? 0);
        }

        return $total;
    }

    private function featureFlags(): FeatureFlags
    {
        $collectionId = (int)$this->showcase->showcase->collection_id;

        if ($collectionId <= 0) {
            return FeatureFlags::forCollection([]);
        }

        $row = collectionGet(["collection_id='{$collectionId}'"], ['feature_flags'])[$collectionId] ?? [];

        return FeatureFlags::forCollection($row);
    }

    private function assertReleasesEnabled(): void
    {
        if (!$this->featureFlags()->releasesEnabled()) {
            throw new InvalidArgumentException('Releases are disabled for this collection.');
        }
    }

    private function canManageRelease(EntryEntity $entry): bool
    {
        $uid = (int)$this->showcase->current_user->uid;

        return $uid > 0 && (
            (int)$entry->user_id === $uid ||
            $this->showcase->entries_manager->isModerator(EntriesManager::MODERATOR_AREA_ENTRIES)
        );
    }

    private function assertReleasePermission(int $entryId): void
    {
        $entryRow = $this->showcase->entries_repository->queryEntry(
            ["entry_id='{$entryId}'"],
            ['entry_id', 'user_id']
        );

        if (empty($entryRow['entry_id'])) {
            throw new InvalidArgumentException('Unknown entry.');
        }

        $entry = $this->showcase->entries_manager->generateEntry($entryRow);

        if (!$this->canManageRelease($entry)) {
            throw new RuntimeException('No permission to manage releases for this entry.');
        }
    }

    /** @return array<string, mixed> */
    private function requireRelease(int $releaseId): array
    {
        $release = $this->releases->getById($releaseId);

        if ($release === null) {
            throw new InvalidArgumentException('Unknown release.');
        }

        return $release;
    }

    /**
     * @param array<string, mixed> $file
     */
    private function validateReleaseFileMeta(array $file, FeatureFlags $flags): void
    {
        $outputSha1 = trim((string)($file['output_sha1'] ?? ''));

        if ($flags->releasesRequireOutputSha1() && $outputSha1 === '') {
            throw new InvalidArgumentException('output_sha1 is required for release files.');
        }

        if ($outputSha1 !== '' && !preg_match('/^[a-f0-9]{40}$/i', $outputSha1)) {
            throw new InvalidArgumentException('output_sha1 must be a 40-character hexadecimal SHA-1.');
        }

        $outputSize = (int)($file['output_size'] ?? 0);

        if ($outputSize < 0) {
            throw new InvalidArgumentException('output_size must be non-negative.');
        }

        $this->normalizeOutputFileName((string)($file['output_file_name'] ?? ''));
    }

    private function assertTargetValueId(int $targetFieldId, string $targetValueId): void
    {
        if ($targetFieldId <= 0 || $targetValueId === '') {
            throw new InvalidArgumentException('target_field_id and target_value_id are required.');
        }

        $rows = fieldDataGet(
            [
                "field_id='{$targetFieldId}'",
                "value_id='" . $this->showcase->database->escape_string($targetValueId) . "'",
            ],
            ['field_data_id'],
            ['limit' => 1]
        );

        if ($rows === []) {
            throw new InvalidArgumentException('Unknown target_value_id for target_field_id.');
        }
    }

    private function normalizeVersion(string $version): string
    {
        $version = trim($version);

        if (strlen($version) > 40) {
            throw new InvalidArgumentException('Release version is too long.');
        }

        return $version;
    }

    private function normalizeSha1(string $sha1): string
    {
        $sha1 = strtolower(trim($sha1));

        if ($sha1 === '') {
            return '';
        }

        if (!preg_match('/^[a-f0-9]{40}$/', $sha1)) {
            throw new InvalidArgumentException('output_sha1 must be a 40-character hexadecimal SHA-1.');
        }

        return $sha1;
    }

    private function normalizeOutputFileName(string $name): string
    {
        $name = trim($name);

        if ($name === '') {
            return '';
        }

        $name = basename(str_replace('\\', '/', $name));

        if (strlen($name) > 120) {
            throw new InvalidArgumentException('output_file_name is too long.');
        }

        return $name;
    }

  /** @return array<string, mixed>|null */
    private function fieldDefinitionById(int $fieldId): ?array
    {
        if ($fieldId < 1) {
            return null;
        }

        if (isset($this->showcase->collection_fields[$fieldId])) {
            return $this->showcase->collection_fields[$fieldId];
        }

        foreach ($this->showcase->collection_fields as $id => $definition) {
            if ((int)$id === $fieldId) {
                return $definition;
            }
        }

        return null;
    }

    private function setReadOnlyField(EntryEntity $entry, string $fieldKey, mixed $value): void
    {
        foreach ($this->showcase->collection_fields as $fieldDefinition) {
            if ((string)$fieldDefinition['field_key'] === $fieldKey && !empty($fieldDefinition['read_only'])) {
                $entry->extra_data[$fieldKey] = $value;

                return;
            }
        }
    }
}