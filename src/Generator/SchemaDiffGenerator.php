<?php

namespace Michel\PaperORM\Generator;

use LogicException;
use Michel\PaperORM\Mapping\Column\Column;
use Michel\PaperORM\Mapping\Column\JoinColumn;
use Michel\PaperORM\Mapping\Index;
use Michel\PaperORM\Metadata\ColumnMetadata;
use Michel\PaperORM\Platform\PlatformInterface;
use Michel\PaperORM\Schema\SchemaInterface;

final class SchemaDiffGenerator
{
    private PlatformInterface $platform;

    public function __construct(PlatformInterface $platform)
    {
        $this->platform = $platform;
    }

    public function generateDiffStatements(array $tables): array
    {
        $tablesExist = $this->platform->listTables();
        $schema = $this->platform->getSchema();
        foreach ($tables as $tableName => $tableData) {
            if (!isset($tableData['columns'])) {
                throw new LogicException(sprintf(
                    "Missing column definitions for table '%s'. Each table must have a 'columns' key with its column structure.",
                    $tableName
                ));
            }
            if (!isset($tableData['indexes'])) {
                throw new LogicException(sprintf(
                    "Missing index definitions for table '%s'. Ensure the 'indexes' key is set, even if empty, to maintain consistency.",
                    $tableName
                ));
            }
        }

        list( $sqlUp, $sqlDown) = $this->diff($tables, $schema, $tablesExist);
        return [
            'up' => $sqlUp,
            'down' => $sqlDown
        ];
    }

    /**
     * The down migration undoes the up migration in the reverse order: each
     * step of the up migration gives its own down statements (a step), and
     * the steps are played from the last one to the first one. An index is
     * then dropped before its column, a table after the tables created after it.
     *
     * Foreign keys go around the other statements: the up migration drops the
     * foreign keys first (a column used by a foreign key cannot be dropped) and
     * adds them last (their columns and tables exist); the down migration drops
     * the added foreign keys first and creates the dropped ones again last, once
     * their columns and tables are back.
     */
    private function diff(array $tables, SchemaInterface $schema, array $tablesExist): array
    {
        $sqlUp = [];
        $downSteps = [];
        $sqlForeignKeyDropUp = [];
        $sqlForeignKeyUp = [];
        $foreignKeyDownSteps = [];
        $foreignKeyRecreateDownSteps = [];
        foreach ($tables as $tableName => $tableData) {
            /**
             * @var array<Column> $columns
             * @var array<Index> $indexes
             */
            $columns = $tableData['columns'];
            $indexes = $tableData['indexes'];
            $diff = $this->platform->diff($tableName, $columns, $indexes);
            $columnsToAdd = $diff->getColumnsToAdd();
            $columnsToUpdate = $diff->getColumnsToUpdate();
            $columnsToDelete = $diff->getColumnsToDelete();

            $foreignKeyToAdd = $diff->getForeignKeyToAdd();
            $foreignKeyToDrop = $diff->getForeignKeyToDrop();

            $indexesToAdd = $diff->getIndexesToAdd();
            $indexesToUpdate = $diff->getIndexesToUpdate();
            $indexesToDelete = $diff->getIndexesToDelete();

            if (!in_array($tableName, $tablesExist)) {
                $sqlUp[] = $schema->createTable($tableName, $columnsToAdd);
                $downSteps[] = [$schema->dropTable($tableName)];
                foreach ($indexesToAdd as $index) {
                    $sqlUp[] = $schema->createIndex($index);
                    $downSteps[] = [$schema->dropIndex($index)];
                }

                foreach ($foreignKeyToAdd as $foreignKey) {
                    if ($schema->supportsAddForeignKey()) {
                        $sqlForeignKeyUp[] = $schema->createForeignKeyConstraint($tableName, $foreignKey);
                    }
                    if ($schema->supportsDropForeignKey()) {
                        $foreignKeyDownSteps[] = [$schema->dropForeignKeyConstraints($tableName, $foreignKey->getName())];
                    }
                }
                continue;
            }

            foreach ($columnsToAdd as $column) {
                $sqlUp[] = $schema->addColumn($tableName, $column);
                if ($schema->supportsDropColumn()) {
                    $downSteps[] = [$schema->dropColumn($tableName, $column)];
                } else {
                    $downSteps[] = [sprintf(
                        '-- Drop column %s is not supported with %s. You might need to manually drop the column.',
                        $column->getName(),
                        get_class($schema)
                    )];
                }
            }


            foreach ($indexesToDelete as $index) {
                $sqlUp[] = $schema->dropIndex($index);
                $downSteps[] = [$schema->createIndex($diff->getOriginalIndex($index->getName()))];
            }
            foreach ($indexesToAdd as $index) {
                $sqlUp[] = $schema->createIndex($index);
                $downSteps[] = [$schema->dropIndex($index)];
            }

            foreach ($foreignKeyToAdd as $foreignKey) {
                if ($schema->supportsAddForeignKey()) {
                    $sqlUp[] = $schema->createForeignKeyConstraint($tableName, $foreignKey);
                }
                if ($schema->supportsDropForeignKey()) {
                    $downSteps[] = [$schema->dropForeignKeyConstraints($tableName, $foreignKey->getName())];
                }
            }

            foreach ($columnsToUpdate as $column) {
                if ($schema->supportsModifyColumn()) {
                    $sqlUp[] = $schema->modifyColumn($tableName, $column);
                    $downSteps[] = [$schema->modifyColumn($tableName, $diff->getOriginalColumn($column->getName()))];
                } else {
                    $sqlUp[] = sprintf(
                        '-- Modify column %s is not supported with %s. Consider creating a new column and migrating the data.',
                        $column->getName(),
                        get_class($schema)
                    );
                }
            }

            foreach ($columnsToDelete as $column) {
                if ($schema->supportsDropColumn()) {
                    $sqlUp[] = $schema->dropColumn($tableName, $column);
                    $downSteps[] = [$schema->addColumn($tableName, $diff->getOriginalColumn($column->getName()))];
                } else {
                    $sqlUp[] = sprintf(
                        '-- Drop column %s is not supported with %s. Consider manually handling this operation.',
                        $column->getName(),
                        get_class($schema)
                    );
                }
            }

            foreach ($indexesToUpdate as $index) {
                $sqlUp[] = $schema->dropIndex($diff->getOriginalIndex($index->getName()));
                $sqlUp[] = $schema->createIndex($index);

                $downSteps[] = [
                    $schema->dropIndex($index),
                    $schema->createIndex($diff->getOriginalIndex($index->getName())),
                ];
            }

            foreach ($foreignKeyToDrop as $foreignKey) {
                if ($schema->supportsDropForeignKey()) {
                    $sqlForeignKeyDropUp[] = $schema->dropForeignKeyConstraints($tableName, $foreignKey->getName());
                }

                if ($schema->supportsAddForeignKey()) {
                    $foreignKeyRecreateDownSteps[] = [$schema->createForeignKeyConstraint($tableName, $diff->getOriginalForeignKey($foreignKey->getName()))];
                }
            }
        }

        $sqlUp = array_merge($sqlForeignKeyDropUp, $sqlUp, $sqlForeignKeyUp);
        $sqlDown = array_merge(
            $this->reverseSteps($foreignKeyDownSteps),
            $this->reverseSteps($downSteps),
            $this->reverseSteps($foreignKeyRecreateDownSteps)
        );
        return [$sqlUp, $sqlDown];
    }

    /**
     * The statements of the steps, from the last step to the first one; the
     * statements of one step keep their order.
     *
     * @param array<array<string>> $steps
     * @return array<string>
     */
    private function reverseSteps(array $steps): array
    {
        $statements = [];
        foreach (array_reverse($steps) as $step) {
            foreach ($step as $statement) {
                $statements[] = $statement;
            }
        }
        return $statements;
    }
}
