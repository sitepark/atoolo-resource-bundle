<?php

declare(strict_types=1);

namespace Atoolo\Resource\Change;

/**
 * A resource or a single file the CMS has removed.
 *
 * Without a path the resource is removed as a whole, in every language. With
 * a path only that file is gone: the file of a configuration, which is no
 * resource and has no document to remove by its id, e.g. when its object is
 * depublished, moved or renamed. Path and publication type follow
 * {@see ResourceChange}.
 */
final class ResourceRemoval
{
    public function __construct(
        public readonly string $id,
        public readonly ?string $path = null,
        public readonly ?string $publicationType = null,
    ) {}

    /**
     * Whether only a file is removed, not the resource.
     */
    public function isFile(): bool
    {
        return $this->path !== null;
    }
}
