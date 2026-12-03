<?php

declare(strict_types=1);

namespace Atoolo\Resource\Test\Change;

use Atoolo\Resource\Change\ResourceChange;
use Atoolo\Resource\Change\ResourceChanges;
use Atoolo\Resource\Change\ResourceRemoval;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(ResourceChanges::class)]
#[CoversClass(ResourceChange::class)]
#[CoversClass(ResourceRemoval::class)]
class ResourceChangesTest extends TestCase
{
    public function testFromArray(): void
    {
        $changes = ResourceChanges::fromArray([
            'changed' => [
                ['id' => '1', 'path' => '/a.php'],
                ['id' => 2, 'path' => '/b.php.translations/en_US.php'],
                [
                    'id' => '4',
                    'path' => '/genai/glossary/c.php',
                    'publicationType' => 'CONFIG',
                ],
            ],
            'removed' => [['id' => '3']],
        ]);

        $this->assertEquals(
            new ResourceChanges(
                [
                    new ResourceChange('1', '/a.php'),
                    new ResourceChange('2', '/b.php.translations/en_US.php'),
                    new ResourceChange('4', '/genai/glossary/c.php', 'CONFIG'),
                ],
                ['3'],
            ),
            $changes,
        );
    }

    public function testFromArrayWithoutLists(): void
    {
        $this->assertTrue(ResourceChanges::fromArray([])->isEmpty());
    }

    /**
     * @return array<string, array{mixed}>
     */
    public static function invalidData(): array
    {
        return [
            'no object' => ['x'],
            'changed no list' => [['changed' => ['a' => 1]]],
            'missing id' => [['changed' => [['path' => '/a.php']]]],
            'empty id' => [['removed' => [['id' => '']]]],
            'relative path' => [['changed' => [['id' => '1', 'path' => 'a.php']]]],
            'path traversal' => [
                ['changed' => [['id' => '1', 'path' => '/../a.php']]],
            ],
            'removed no object' => [['removed' => ['1']]],
            'removed file with relative path' => [
                ['removed' => [['id' => '1', 'path' => 'a.php']]],
            ],
            'removed file with invalid type' => [
                ['removed' => [['id' => '1', 'path' => '/a.php', 'publicationType' => 'x']]],
            ],
            'invalid publication type' => [
                ['changed' => [
                    ['id' => '1', 'path' => '/a.php', 'publicationType' => 'config'],
                ]],
            ],
        ];
    }

    #[DataProvider('invalidData')]
    public function testFromArrayWithInvalidData(mixed $data): void
    {
        $this->expectException(InvalidArgumentException::class);
        ResourceChanges::fromArray($data);
    }

    public function testToArrayRoundTrip(): void
    {
        $changes = new ResourceChanges(
            [
                new ResourceChange('1', '/a.php'),
                new ResourceChange('3', '/genai/glossary/c.php', 'CONFIG'),
            ],
            ['2', new ResourceRemoval('4', '/redirects/d.php', 'CONFIG')],
        );
        $this->assertEquals(
            $changes,
            ResourceChanges::fromArray($changes->toArray()),
        );
    }

    public function testCount(): void
    {
        $changes = new ResourceChanges(
            [new ResourceChange('1', '/a.php')],
            ['2', '3', new ResourceRemoval('4', '/redirects/d.php', 'CONFIG')],
        );
        $this->assertSame(4, $changes->count());
        $this->assertFalse($changes->isEmpty());
    }

    public function testFromArrayWithRemovedFile(): void
    {
        $changes = ResourceChanges::fromArray([
            'removed' => [
                ['id' => '3'],
                ['id' => '3', 'path' => '/redirects/a.php', 'publicationType' => 'CONFIG'],
            ],
        ]);

        $this->assertEquals(
            new ResourceChanges([], [
                new ResourceRemoval('3'),
                new ResourceRemoval('3', '/redirects/a.php', 'CONFIG'),
            ]),
            $changes,
        );
        $this->assertSame(['3'], $changes->removedIds);
        $this->assertEquals(
            [new ResourceRemoval('3', '/redirects/a.php', 'CONFIG')],
            $changes->removedFiles(),
        );
    }

    public function testRemovedIdsAreRemovalsOfResources(): void
    {
        $changes = new ResourceChanges([], ['1', new ResourceRemoval('2')]);

        $this->assertSame(['1', '2'], $changes->removedIds);
        $this->assertEquals(
            [new ResourceRemoval('1'), new ResourceRemoval('2')],
            $changes->removed,
        );
        $this->assertFalse($changes->removed[0]->isFile());
    }

    public function testOnlyARemovedFileIsNotEmpty(): void
    {
        $changes = new ResourceChanges([], [new ResourceRemoval('1', '/a.php', 'CONFIG')]);
        $this->assertFalse($changes->isEmpty());
        $this->assertSame([], $changes->removedIds);
    }

    public function testSpoolMessageOfAnOlderVersionIsRead(): void
    {
        // serialized by resource-bundle 1.10: only changed and removedIds
        $serialized = 'O:38:"Atoolo\\Resource\\Change\\ResourceChanges":2:{'
            . 's:7:"changed";a:0:{}'
            . 's:10:"removedIds";a:1:{i:0;s:1:"2";}}';

        $changes = unserialize($serialized);

        $this->assertEquals(new ResourceChanges([], ['2']), $changes);
    }

    public function testSerializationRoundTrip(): void
    {
        $changes = new ResourceChanges(
            [new ResourceChange('1', '/a.php')],
            ['2', new ResourceRemoval('3', '/redirects/a.php', 'CONFIG')],
        );

        $this->assertEquals($changes, unserialize(serialize($changes)));
    }

    public function testChangedPaths(): void
    {
        $changes = new ResourceChanges([
            new ResourceChange('1', '/a.php'),
            new ResourceChange('1', '/a.php'),
            new ResourceChange('2', '/b.php'),
        ]);
        $this->assertSame(['/a.php', '/b.php'], $changes->changedPaths());
    }

    public function testChangedResourcePaths(): void
    {
        $changes = new ResourceChanges([
            new ResourceChange('1', '/a.php'),
            new ResourceChange('2', '/b.php', 'OBJECT'),
            new ResourceChange('3', '/c.pdf.php', 'MEDIA'),
            new ResourceChange('4', '/genai/glossary/d.php', 'CONFIG'),
        ]);
        $this->assertEquals(
            ['/a.php', '/b.php', '/c.pdf.php'],
            $changes->changedResourcePaths(),
        );
    }

    public function testIsResource(): void
    {
        $this->assertTrue((new ResourceChange('1', '/a.php'))->isResource());
        $this->assertTrue(
            (new ResourceChange('1', '/a.php', 'EMBEDDED_MEDIA'))->isResource(),
        );
        $this->assertFalse(
            (new ResourceChange('1', '/a.php', 'CONFIG'))->isResource(),
        );
    }

    public function testMergeKeepsAConfigurationAtThePathOfAResource(): void
    {
        $merged = (new ResourceChanges([new ResourceChange('1', '/a.php')]))
            ->merge(new ResourceChanges([
                new ResourceChange('2', '/a.php', 'CONFIG'),
            ]));
        $this->assertCount(2, $merged->changed);
    }

    public function testMergeKeepsBoth(): void
    {
        $merged = (new ResourceChanges([new ResourceChange('1', '/a.php')]))
            ->merge(new ResourceChanges([new ResourceChange('2', '/b.php')], ['3']));

        $this->assertEquals(
            new ResourceChanges(
                [
                    new ResourceChange('1', '/a.php'),
                    new ResourceChange('2', '/b.php'),
                ],
                ['3'],
            ),
            $merged,
        );
    }

    public function testMergeLaterRemovalWins(): void
    {
        $merged = (new ResourceChanges([
            new ResourceChange('1', '/a.php'),
            new ResourceChange('1', '/a.php.translations/en_US.php'),
        ]))->merge(new ResourceChanges([], ['1']));

        $this->assertEquals(new ResourceChanges([], ['1']), $merged);
    }

    public function testMergeLaterChangeWins(): void
    {
        $merged = (new ResourceChanges([], ['1']))
            ->merge(new ResourceChanges([new ResourceChange('1', '/a.php')]));

        $this->assertEquals(
            new ResourceChanges([new ResourceChange('1', '/a.php')]),
            $merged,
        );
    }

    public function testMergeRemovesDuplicates(): void
    {
        $merged = (new ResourceChanges([new ResourceChange('1', '/a.php')], ['2']))
            ->merge(new ResourceChanges([new ResourceChange('1', '/a.php')], ['2']));

        $this->assertEquals(
            new ResourceChanges([new ResourceChange('1', '/a.php')], ['2']),
            $merged,
        );
    }

    public function testMergeLaterFileRemovalWins(): void
    {
        $merged = (new ResourceChanges([
            new ResourceChange('1', '/redirects/a.php', 'CONFIG'),
            new ResourceChange('2', '/b.php'),
        ]))->merge(new ResourceChanges([], [
            new ResourceRemoval('1', '/redirects/a.php', 'CONFIG'),
        ]));

        $this->assertEquals(
            new ResourceChanges(
                [new ResourceChange('2', '/b.php')],
                [new ResourceRemoval('1', '/redirects/a.php', 'CONFIG')],
            ),
            $merged,
        );
    }

    public function testMergeLaterFileChangeWins(): void
    {
        $merged = (new ResourceChanges([], [
            new ResourceRemoval('1', '/redirects/a.php', 'CONFIG'),
        ]))->merge(new ResourceChanges([
            new ResourceChange('1', '/redirects/a.php', 'CONFIG'),
        ]));

        $this->assertEquals(
            new ResourceChanges([new ResourceChange('1', '/redirects/a.php', 'CONFIG')]),
            $merged,
        );
    }

    public function testMergeFileRemovalKeepsAResourceAtThatPath(): void
    {
        $merged = (new ResourceChanges([new ResourceChange('1', '/a.php')]))
            ->merge(new ResourceChanges([], [
                new ResourceRemoval('2', '/a.php', 'CONFIG'),
            ]));

        $this->assertCount(1, $merged->changed);
        $this->assertCount(1, $merged->removedFiles());
    }

    public function testMergeKeepsRemovedFilesOfARemovedResource(): void
    {
        $merged = (new ResourceChanges([], [
            new ResourceRemoval('1', '/redirects/a.php', 'CONFIG'),
        ]))->merge(new ResourceChanges([], ['1']));

        $this->assertEquals(
            new ResourceChanges([], [
                new ResourceRemoval('1', '/redirects/a.php', 'CONFIG'),
                new ResourceRemoval('1'),
            ]),
            $merged,
        );
    }
}
