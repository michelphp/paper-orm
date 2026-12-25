<?php

namespace Test\Michel\PaperORM;

use Michel\PaperORM\Tools\EntityExplorer;
use Michel\UniTester\TestCase;
use Test\Michel\PaperORM\Fixtures\Explorer\IndexBelowEntity;

class EntityExplorerTest extends TestCase
{
    protected function setUp(): void
    {
    }

    protected function tearDown(): void
    {
    }

    protected function execute(): void
    {
        // "Repository::class" in an attribute is not the declaration of the class
        $entities = EntityExplorer::getEntities([__DIR__ . '/Fixtures/Explorer']);
        $this->assertStrictEquals([IndexBelowEntity::class], array_values($entities['normal']));
    }
}
