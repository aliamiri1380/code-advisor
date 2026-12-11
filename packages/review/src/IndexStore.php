<?php

namespace CodeAdvisor\Review;

use Closure;
use PDO;

final class IndexStore
{
    private const TABLES = ['review_index_trees', 'review_index_blobs'];

    public function __construct(private readonly PDO $db, private readonly string $namespace, private readonly ?Closure $guardWrite = null) {}

    public function initialize(): void
    {
        foreach (self::TABLES as $table) {
            $this->db->exec("CREATE TABLE IF NOT EXISTS $table (
                namespace varchar(128) NOT NULL, version varchar(24) NOT NULL, oid varchar(64) NOT NULL,
                data text NOT NULL, PRIMARY KEY (namespace, version, oid))");
        }
    }

    public function clear(): void
    {
        foreach (self::TABLES as $table) {
            $this->db->prepare("DELETE FROM $table WHERE namespace = ?")->execute([$this->namespace]);
        }
    }

    public function tree(GitRepository $git, string $commit): array
    {
        $oid = $git->treeId($commit);
        $saved = $this->read('review_index_trees', [$oid]);
        if (isset($saved[$oid])) {
            return $saved[$oid];
        }
        $files = $git->inventory($commit);
        $this->write('review_index_trees', [$oid => $files]);

        return $files;
    }

    public function blobs(array $ids): array
    {
        return $this->read('review_index_blobs', $ids);
    }

    public function saveBlobs(array $artifacts): void
    {
        $this->write('review_index_blobs', $artifacts);
    }

    private function read(string $table, array $ids): array
    {
        $data = [];
        foreach (array_chunk($ids, 200) as $batch) {
            $placeholders = implode(',', array_fill(0, count($batch), '?'));
            $select = $this->db->prepare("SELECT oid, data FROM $table WHERE namespace = ? AND version = ? AND oid IN ($placeholders)");
            $select->execute([$this->namespace, ReviewIndex::VERSION, ...$batch]);
            foreach ($select->fetchAll(PDO::FETCH_KEY_PAIR) as $oid => $value) {
                $data[$oid] = json_decode($value, true, flags: JSON_THROW_ON_ERROR);
            }
        }

        return $data;
    }

    private function write(string $table, array $records): void
    {
        foreach (array_chunk($records, 100, preserve_keys: true) as $batch) {
            $slots = implode(',', array_fill(0, count($batch), '(?, ?, ?, ?)'));
            $parameters = [];
            foreach ($batch as $oid => $value) {
                array_push($parameters, $this->namespace, ReviewIndex::VERSION, $oid, json_encode($value, JSON_THROW_ON_ERROR));
            }
            $insert = $this->db->prepare("INSERT INTO $table (namespace, version, oid, data) VALUES $slots ON CONFLICT DO NOTHING");
            if ($this->guardWrite === null) {
                $insert->execute($parameters);
            } else {
                ($this->guardWrite)(fn () => $insert->execute($parameters));
            }
        }
    }
}
