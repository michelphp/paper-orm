<?php

namespace Michel\PaperORM\Tools;

use Michel\FileSystem\Tools\FileExplorer;
use Michel\PaperORM\Entity\EntityInterface;
use Michel\PaperORM\Entity\SystemEntityInterface;

final class EntityExplorer
{

    /**
     * @param string[] $dirs
     * @return array{normal: string[], system: string[]}
     */
    public static function getEntities(array $dirs): array
    {
        $normal = [];
        $system = [];

        foreach ($dirs as $dir) {
            $explorer = new FileExplorer($dir);
            $files = $explorer->searchByExtension('php', true);

            foreach ($files as $file) {
                $entityClass = self::extractNamespaceAndClass($file['path']);
                if ($entityClass === null || !class_exists($entityClass)) {
                    continue;
                }
                if (!is_subclass_of($entityClass, EntityInterface::class)) {
                    continue;
                }

                if (is_subclass_of($entityClass, SystemEntityInterface::class)) {
                    $system[$file['path']] = $entityClass;
                } else {
                    $normal[$file['path']] = $entityClass;
                }
            }
        }

        return [
            'normal' => $normal,
            'system' => $system,
        ];
    }

    private static function extractNamespaceAndClass(string $filePath): ?string
    {
        if (!file_exists($filePath)) {
            throw new \InvalidArgumentException('File not found: ' . $filePath);
        }

        $contents = file_get_contents($filePath);
        $namespace = '';
        $class = '';
        $isExtractingNamespace = false;
        $isExtractingClass = false;

        $previousToken = null;

        foreach (token_get_all($contents) as $token) {
            if (is_array($token) && $token[0] == T_NAMESPACE) {
                $isExtractingNamespace = true;
            }

            // "Repository::class" in an attribute is also a T_CLASS token, but declares nothing
            if (is_array($token) && $token[0] == T_CLASS && $previousToken !== T_DOUBLE_COLON) {
                $isExtractingClass = true;
            }

            if ($isExtractingNamespace) {
                if (is_array($token) && in_array($token[0], [T_STRING, T_NAME_QUALIFIED])) {
                    $namespace .= $token[1];
                } else if ($token === ';') {
                    $isExtractingNamespace = false;
                }
            }

            if ($isExtractingClass) {
                if (is_array($token) && $token[0] == T_STRING) {
                    $class = $token[1];
                    break;
                }
            }

            $previousToken = is_array($token) ? $token[0] : $token;
        }

        if (empty($class)) {
            return null;
        }

        $fullClass = $namespace ? $namespace . '\\' . $class : $class;
        if (class_exists($fullClass) && is_subclass_of($fullClass, EntityInterface::class)) {
            return $fullClass;
        }

        return null;
    }

}
