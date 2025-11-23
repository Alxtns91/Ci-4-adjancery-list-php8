<?php
declare(strict_types=1);

namespace App\Libraries;

use CodeIgniter\Database\ConnectionInterface;

class AdjacencyList
{
    public function __construct(
        protected readonly ConnectionInterface $db,
        protected readonly string $table,
        protected readonly string $primaryKey = 'id',
        protected readonly string $parentKey = 'parent_id'
    ) {}

    //=======================
    // Descendants / Ancestors
    //=======================

    public function descendants(int $id): array
    {
        $sql = "
            WITH RECURSIVE cte AS (
                SELECT * FROM {$this->table} WHERE {$this->primaryKey} = ?
                UNION ALL
                SELECT t.* FROM {$this->table} t
                INNER JOIN cte c ON t.{$this->parentKey} = c.{$this->primaryKey}
            )
            SELECT * FROM cte WHERE {$this->primaryKey} != ?
        ";
        return $this->db->query($sql, [$id, $id])->getResultArray();
    }

    public function ancestors(int $id): array
    {
        $sql = "
            WITH RECURSIVE cte AS (
                SELECT * FROM {$this->table} WHERE {$this->primaryKey} = ?
                UNION ALL
                SELECT t.* FROM {$this->table} t
                INNER JOIN cte c ON t.{$this->primaryKey} = c.{$this->parentKey}
            )
            SELECT * FROM cte WHERE {$this->primaryKey} != ?
        ";
        return $this->db->query($sql, [$id, $id])->getResultArray();
    }

    //=======================
    // Lazy Tree
    //=======================

    public function lazyTree(?int $parentId = null, int $level = 0): \Generator
    {
        $rows = $this->db->table($this->table)->where($this->parentKey, $parentId)->get()->getResultArray();

        foreach ($rows as $row) {
            $row['_level'] = $level;
            $row['_parent'] = $parentId ?? 0;
            yield $row;
            yield from $this->lazyTree($row[$this->primaryKey], $level + 1);
        }
    }

    public function lazyTreeWithPath(?int $parentId = null, string $path = '', string $separator = ' > ', array $columns = ['name']): \Generator
    {
        $rows = $this->db->table($this->table)->where($this->parentKey, $parentId)->get()->getResultArray();

        foreach ($rows as $row) {
            $parts = array_map(fn($col) => $row[$col], $columns);
            $currentPath = $path === '' ? implode($separator, $parts) : $path . $separator . implode($separator, $parts);
            $row['_path'] = $currentPath;
            $row['_level'] = $parentId === null ? 0 : ($row['_level'] ?? 0);
            $row['_parent'] = $parentId ?? 0;

            yield $row;
            yield from $this->lazyTreeWithPath($row[$this->primaryKey], $currentPath, $separator, $columns);
        }
    }

    //=======================
    // Reordering
    //=======================

    public function moveNode(int $nodeId, ?int $newParentId, int $newPosition): void
    {
        $this->db->table($this->table)
                 ->where($this->primaryKey, $nodeId)
                 ->update(['parent_id' => $newParentId, 'position' => $newPosition]);

        // reorder siblings
        $siblings = $this->db->table($this->table)
                             ->where('parent_id', $newParentId)
                             ->orderBy('position')
                             ->get()
                             ->getResultArray();

        $pos = 1;
        foreach ($siblings as $s) {
            $this->db->table($this->table)
                     ->where($this->primaryKey, $s['id'])
                     ->update(['position' => $pos]);
            $pos++;
        }
    }

    public function children(?int $parentId = null): array
    {
        return $this->db->table($this->table)
                        ->where('parent_id', $parentId)
                        ->orderBy('position')
                        ->get()
                        ->getResultArray();
    }

    //=======================
    // Full Tree Builder
    //=======================

    public function tree(): array
    {
        $all = $this->db->table($this->table)->orderBy('position')->get()->getResultArray();
        return $this->buildTree($all);
    }

    protected function buildTree(array $elements, ?int $parentId = null): array
    {
        $branch = [];
        foreach ($elements as $element) {
            if ($element['parent_id'] === $parentId) {
                $children = $this->buildTree($elements, $element['id']);
                if ($children) $element['children'] = $children;
                $branch[] = $element;
            }
        }
        return $branch;
    }
}
