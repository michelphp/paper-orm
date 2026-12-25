<?php

namespace Test\Michel\PaperORM\Fixtures\Explorer;

use Michel\PaperORM\Entity\EntityInterface;
use Michel\PaperORM\Mapping\Column\PrimaryKeyColumn;
use Michel\PaperORM\Mapping\Entity;
use Michel\PaperORM\Mapping\Index;
use Test\Michel\PaperORM\Repository\PostTestRepository;

#[Entity(table: 'index_below_entity', repository: PostTestRepository::class)]
#[Index(columns: ['id'], name: 'IX_BELOW')]
class IndexBelowEntity implements EntityInterface
{
    #[PrimaryKeyColumn]
    private ?int $id = null;

    public function getPrimaryKeyValue(): ?int
    {
        return $this->id;
    }
}
