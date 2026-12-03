<?php

declare(strict_types=1);

namespace Atoolo\Resource\Change;

use InvalidArgumentException;

/**
 * The resources the CMS has created, changed or removed.
 *
 * A removal applies to every language of the resource, because the CMS
 * removes a resource as a whole.
 *
 * Removed files name the files the CMS deleted that a removal by id does not
 * describe: the file of a configuration, which is no resource and has no
 * document to remove by its id, e.g. when its object is depublished or moved.
 * A CMS that does not report them reports removals by id only.
 */
final class ResourceChanges
{
    /**
     * @param list<ResourceChange> $changed
     * @param list<string> $removedIds
     * @param list<ResourceChange> $removedFiles
     */
    public function __construct(
        public readonly array $changed = [],
        public readonly array $removedIds = [],
        public readonly array $removedFiles = [],
    ) {}

    public function isEmpty(): bool
    {
        return empty($this->changed)
            && empty($this->removedIds)
            && empty($this->removedFiles);
    }

    public function count(): int
    {
        return count($this->changed)
            + count($this->removedIds)
            + count($this->removedFiles);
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
     * action on a resource wins: a later removal drops earlier changes of
     * the resource, a later change revokes an earlier removal. Likewise the
     * last action on a file wins: a later removal of the file drops an
     * earlier change of it, a later change revokes an earlier removal.
     */
    public function merge(self $later): self
    {
        $laterRemoved = array_flip($later->removedIds);
        $laterChangedIds = [];
        $laterChangedFiles = [];
        foreach ($later->changed as $change) {
            $laterChangedIds[$change->id] = true;
            $laterChangedFiles[self::fileKey($change)] = true;
        }
        $laterRemovedFiles = [];
        foreach ($later->removedFiles as $file) {
            $laterRemovedFiles[self::fileKey($file)] = true;
        }

        $changed = [];
        foreach ($this->changed as $change) {
            if (isset($laterRemovedFiles[self::fileKey($change)])) {
                continue;
            }
            $changed[self::fileKey($change)] = $change;
        }
        foreach ($later->changed as $change) {
            $changed[self::fileKey($change)] = $change;
        }
        foreach ($changed as $key => $change) {
            if (isset($laterRemoved[$change->id])) {
                unset($changed[$key]);
            }
        }

        $removedFiles = [];
        foreach ($this->removedFiles as $file) {
            if (!isset($laterChangedFiles[self::fileKey($file)])) {
                $removedFiles[self::fileKey($file)] = $file;
            }
        }
        foreach ($later->removedFiles as $file) {
            $removedFiles[self::fileKey($file)] = $file;
        }

        $removedIds = [];
        foreach ([...$this->removedIds, ...$later->removedIds] as $id) {
            if (isset($laterChangedIds[$id]) && !isset($laterRemoved[$id])) {
                continue;
            }
            $removedIds[$id] = $id;
        }

        return new self(
            array_values($changed),
            array_values($removedIds),
            array_values($removedFiles),
        );
    }

    /**
     * A configuration may lie at the path of a resource, so the key of a
     * file includes the publication type of a file that is no resource.
     */
    private static function fileKey(ResourceChange $change): string
    {
        return $change->isResource()
            ? $change->path
            : $change->publicationType . ':' . $change->path;
    }

    /**
     * @return array{
     *     changed: list<array{
     *         id: string,
     *         path: string,
     *         publicationType?: string
     *     }>,
     *     removed: list<array{id: string}>,
     *     removedFiles: list<array{
     *         id: string,
     *         path: string,
     *         publicationType?: string
     *     }>
     * }
     */
    public function toArray(): array
    {
        return [
            'changed' => array_map(self::fileToArray(...), $this->changed),
            'removed' => array_map(
                static fn(string $id) => ['id' => $id],
                $this->removedIds,
            ),
            'removedFiles' => array_map(
                self::fileToArray(...),
                $this->removedFiles,
            ),
        ];
    }

    /**
     * @return array{id: string, path: string, publicationType?: string}
     */
    private static function fileToArray(ResourceChange $change): array
    {
        return [
            'id' => $change->id,
            'path' => $change->path,
        ] + ($change->publicationType === null
            ? []
            : ['publicationType' => $change->publicationType]);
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
            $changed[] = self::file($entry, "changed[$i]");
        }

        $removedIds = [];
        foreach (self::list($data, 'removed') as $i => $entry) {
            $removedIds[] = self::id($entry, "removed[$i]");
        }

        $removedFiles = [];
        foreach (self::list($data, 'removedFiles') as $i => $entry) {
            $removedFiles[] = self::file($entry, "removedFiles[$i]");
        }

        return new self($changed, $removedIds, $removedFiles);
    }

    private static function file(mixed $entry, string $name): ResourceChange
    {
        return new ResourceChange(
            self::id($entry, $name),
            self::path($entry, $name),
            self::publicationType($entry, $name),
        );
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
