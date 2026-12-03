<?php

declare(strict_types=1);

namespace Atoolo\Resource\Change;

use InvalidArgumentException;

/**
 * The resources and files the CMS has created, changed or removed.
 *
 * A removal without path applies to every language of the resource, because
 * the CMS removes a resource as a whole. A removal with path names a single
 * file that is gone, see {@see ResourceRemoval}.
 */
final class ResourceChanges
{
    /**
     * @var list<ResourceRemoval>
     */
    public readonly array $removed;

    /**
     * The ids of the removed resources; removed files are left out.
     *
     * @var list<string>
     */
    public readonly array $removedIds;

    /**
     * @param list<ResourceChange> $changed
     * @param list<ResourceRemoval|string> $removed a string is the id of a
     *   removed resource
     */
    public function __construct(
        public readonly array $changed = [],
        array $removed = [],
    ) {
        $this->removed = array_map(
            static fn(ResourceRemoval|string $removal) => is_string($removal)
                ? new ResourceRemoval($removal)
                : $removal,
            $removed,
        );
        $this->removedIds = self::idsOf($this->removed);
    }

    /**
     * The removed files, the removals that do not remove a resource.
     *
     * @return list<ResourceRemoval>
     */
    public function removedFiles(): array
    {
        return array_values(array_filter(
            $this->removed,
            static fn(ResourceRemoval $removal) => $removal->isFile(),
        ));
    }

    public function isEmpty(): bool
    {
        return empty($this->changed) && empty($this->removed);
    }

    public function count(): int
    {
        return count($this->changed) + count($this->removed);
    }

    /**
     * The paths of all changed resources, without duplicates.
     *
     * @return list<string>
     */
    public function changedPaths(): array
    {
        return array_values(array_unique(array_map(
            static fn(ResourceChange $change) => $change->path,
            $this->changed,
        )));
    }

    /**
     * The paths of the changed resources, without duplicates, leaving out
     * the files of other publication types such as configurations, which do
     * not lie in the resource directory.
     *
     * @return list<string>
     */
    public function changedResourcePaths(): array
    {
        return array_values(array_unique(array_map(
            static fn(ResourceChange $change) => $change->path,
            array_filter(
                $this->changed,
                static fn(ResourceChange $change) => $change->isResource(),
            ),
        )));
    }

    /**
     * Merges the changes of a later notification into these. The last
     * action wins, on a resource and on a file: a later removal of the
     * resource drops earlier changes of it, a later removal of a file drops
     * an earlier change of that file, and a later change revokes an earlier
     * removal of the resource or of the file.
     */
    public function merge(self $later): self
    {
        $laterRemovedIds = array_flip($later->removedIds);
        $laterChangedIds = [];
        $laterChangedFiles = [];
        foreach ($later->changed as $change) {
            $laterChangedIds[$change->id] = true;
            $laterChangedFiles[self::fileKey($change->path, $change->publicationType)] = true;
        }
        $laterRemovedFiles = [];
        foreach ($later->removedFiles() as $removal) {
            $laterRemovedFiles[self::fileKey((string) $removal->path, $removal->publicationType)] = true;
        }

        $changed = [];
        foreach ($this->changed as $change) {
            $key = self::fileKey($change->path, $change->publicationType);
            if (!isset($laterRemovedFiles[$key])) {
                $changed[$key] = $change;
            }
        }
        foreach ($later->changed as $change) {
            $changed[self::fileKey($change->path, $change->publicationType)] = $change;
        }
        $changed = array_filter(
            $changed,
            static fn(ResourceChange $change) => !isset($laterRemovedIds[$change->id]),
        );

        $removed = [];
        foreach ($this->removed as $removal) {
            $revoked = $removal->isFile()
                ? isset($laterChangedFiles[self::fileKey((string) $removal->path, $removal->publicationType)])
                : isset($laterChangedIds[$removal->id])
                    && !isset($laterRemovedIds[$removal->id]);
            if (!$revoked) {
                $removed[self::removalKey($removal)] = $removal;
            }
        }
        foreach ($later->removed as $removal) {
            $removed[self::removalKey($removal)] = $removal;
        }

        return new self(array_values($changed), array_values($removed));
    }

    /**
     * @return array{
     *     changed: list<array{
     *         id: string,
     *         path: string,
     *         publicationType?: string
     *     }>,
     *     removed: list<array{
     *         id: string,
     *         path?: string,
     *         publicationType?: string
     *     }>
     * }
     */
    public function toArray(): array
    {
        return [
            'changed' => array_map(
                static fn(ResourceChange $change) => [
                    'id' => $change->id,
                    'path' => $change->path,
                ] + self::entry($change->id, null, $change->publicationType),
                $this->changed,
            ),
            'removed' => array_map(
                static fn(ResourceRemoval $removal) => self::entry(
                    $removal->id,
                    $removal->path,
                    $removal->publicationType,
                ),
                $this->removed,
            ),
        ];
    }

    /**
     * @throws InvalidArgumentException if the data does not follow the
     *   structure of {@see toArray()}
     */
    public static function fromArray(mixed $data): self
    {
        if (!is_array($data)) {
            throw new InvalidArgumentException('object expected');
        }

        $changed = [];
        foreach (self::list($data, 'changed') as $i => $entry) {
            $changed[] = new ResourceChange(
                self::id($entry, "changed[$i]"),
                self::path($entry, "changed[$i]"),
                self::publicationType($entry, "changed[$i]"),
            );
        }

        $removed = [];
        foreach (self::list($data, 'removed') as $i => $entry) {
            $hasPath = is_array($entry) && isset($entry['path']);
            $removed[] = new ResourceRemoval(
                self::id($entry, "removed[$i]"),
                $hasPath ? self::path($entry, "removed[$i]") : null,
                $hasPath ? self::publicationType($entry, "removed[$i]") : null,
            );
        }

        return new self($changed, $removed);
    }

    /**
     * Messages of the spool are serialized as PHP objects. A message written
     * before removals had their own class lacks `removed`; it is read from
     * the ids of the removed resources then.
     *
     * @param array<string, mixed> $data
     */
    public function __unserialize(array $data): void
    {
        /** @var list<ResourceChange> $changed */
        $changed = is_array($data['changed'] ?? null) ? $data['changed'] : [];
        /** @var list<ResourceRemoval|string> $removed */
        $removed = is_array($data['removed'] ?? null)
            ? $data['removed']
            : (is_array($data['removedIds'] ?? null) ? $data['removedIds'] : []);
        $this->__construct($changed, $removed);
    }

    /**
     * @param list<ResourceRemoval> $removed
     * @return list<string>
     */
    private static function idsOf(array $removed): array
    {
        $ids = [];
        foreach ($removed as $removal) {
            if (!$removal->isFile()) {
                $ids[] = $removal->id;
            }
        }
        return $ids;
    }

    /**
     * @return array{id: string, path?: string, publicationType?: string}
     */
    private static function entry(
        string $id,
        ?string $path,
        ?string $publicationType,
    ): array {
        $entry = ['id' => $id];
        if ($path !== null) {
            $entry['path'] = $path;
        }
        if ($publicationType !== null) {
            $entry['publicationType'] = $publicationType;
        }
        return $entry;
    }

    /**
     * A configuration may lie at the path of a resource, so the key of a
     * file includes the publication type of a file that is no resource.
     */
    private static function fileKey(string $path, ?string $publicationType): string
    {
        return ResourceChange::isResourceType($publicationType)
            ? $path
            : $publicationType . ':' . $path;
    }

    private static function removalKey(ResourceRemoval $removal): string
    {
        return $removal->path === null
            ? 'id:' . $removal->id
            : 'file:' . self::fileKey($removal->path, $removal->publicationType);
    }

    /**
     * @param array<mixed> $data
     * @return list<mixed>
     */
    private static function list(array $data, string $key): array
    {
        $list = $data[$key] ?? [];
        if (!is_array($list) || !array_is_list($list)) {
            throw new InvalidArgumentException($key . ': list expected');
        }
        return $list;
    }

    private static function id(mixed $entry, string $name): string
    {
        $id = is_array($entry) ? ($entry['id'] ?? null) : null;
        if (is_int($id)) {
            $id = (string) $id;
        }
        if (!is_string($id) || $id === '') {
            throw new InvalidArgumentException($name . '.id: string expected');
        }
        return $id;
    }

    private static function publicationType(
        mixed $entry,
        string $name,
    ): ?string {
        $type = is_array($entry) ? ($entry['publicationType'] ?? null) : null;
        if ($type === null) {
            return null;
        }
        if (!is_string($type) || preg_match('/^[A-Z_]+$/', $type) !== 1) {
            throw new InvalidArgumentException(
                $name . '.publicationType: name of a publication type expected',
            );
        }
        return $type;
    }

    private static function path(mixed $entry, string $name): string
    {
        $path = is_array($entry) ? ($entry['path'] ?? null) : null;
        if (!is_string($path) || !str_starts_with($path, '/')) {
            throw new InvalidArgumentException(
                $name . '.path: absolute path expected',
            );
        }
        if (str_contains($path, '..') || str_contains($path, "\0")) {
            throw new InvalidArgumentException(
                $name . '.path: invalid path',
            );
        }
        return $path;
    }
}
