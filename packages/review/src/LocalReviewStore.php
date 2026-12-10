<?php

namespace CodeAdvisor\Review;

use PDO;
use RuntimeException;
use Symfony\Component\Uid\Uuid;
use Throwable;

final class LocalReviewStore
{
    public readonly IndexStore $index;

    private readonly PDO $db;

    public function __construct(GitRepository $git)
    {
        $directory = getenv('CODEADVISOR_STATE_DIR') ?: ((getenv('XDG_STATE_HOME') ?: getenv('HOME').'/.local/state').'/codeadvisor');
        if (! is_dir($directory) && ! mkdir($directory, 0700, true) && ! is_dir($directory)) {
            throw new RuntimeException('Could not create the local review state directory.');
        }
        $database = $directory.'/'.hash('sha256', $git->commonDirectory()).'.sqlite';
        $permissions = umask(0077);
        try {
            $this->db = new PDO('sqlite:'.$database);
            $this->db->exec('PRAGMA busy_timeout = 5000');
        } finally {
            umask($permissions);
        }
        $this->db->exec('CREATE TABLE IF NOT EXISTS local_runs (
            id text PRIMARY KEY, created_at text NOT NULL, binding text NOT NULL, visible integer NOT NULL,
            snapshot text NOT NULL, result text NOT NULL, hosted_id text)');
        $this->db->exec('CREATE TABLE IF NOT EXISTS local_issues (
            id integer PRIMARY KEY, binding text NOT NULL, fingerprint text NOT NULL, path text NOT NULL,
            finding text NOT NULL, UNIQUE (binding, fingerprint))');
        $this->index = new IndexStore($this->db, 'local');
        $this->index->initialize();
    }

    public function history(string $binding): array
    {
        $select = $this->db->prepare('SELECT finding FROM local_issues WHERE binding = ? ORDER BY id DESC LIMIT 200');
        $select->execute([$binding]);

        return array_map(fn ($row) => json_decode($row, true, flags: JSON_THROW_ON_ERROR) + ['status' => 'known locally'], $select->fetchAll(PDO::FETCH_COLUMN));
    }

    public function save(string $binding, string $snapshot, bool $visible, array $result): array
    {
        $id = Uuid::v7()->toRfc4122();
        $this->db->exec('BEGIN IMMEDIATE');
        try {
            $findings = [];
            foreach ($result['findings'] as $finding) {
                $issue = $this->issue($binding, $finding);
                $findings[$issue['issue_id'].':'.$finding['source']] ??= $finding + $issue;
            }
            $result['findings'] = array_values($findings);
            $insert = $this->db->prepare('INSERT INTO local_runs (id, created_at, binding, visible, snapshot, result) VALUES (?, ?, ?, ?, ?, ?)');
            $insert->execute([$id, gmdate(DATE_ATOM), $binding, (int) $visible, $snapshot, $this->encode($result)]);
            $this->db->exec('COMMIT');
        } catch (Throwable $error) {
            $this->db->exec('ROLLBACK');
            throw $error;
        }

        return $result + ['run_id' => $id, 'snapshot' => $snapshot];
    }

    public function run(string $id, string $binding): ?array
    {
        $select = $this->db->prepare('SELECT * FROM local_runs WHERE id = ? AND binding = ?');
        $select->execute([$id, $binding]);
        $row = $select->fetch(PDO::FETCH_ASSOC);
        if (! $row) {
            return null;
        }
        $row['result'] = json_decode($row['result'], true, flags: JSON_THROW_ON_ERROR);

        return $row;
    }

    public function markUploaded(string $id, string $hostedId): void
    {
        $update = $this->db->prepare('UPDATE local_runs SET hosted_id = ? WHERE id = ?');
        $update->execute([$hostedId, $id]);
    }

    private function issue(string $binding, array $finding): array
    {
        $fingerprint = Evidence::fingerprint($finding);
        $select = $this->db->prepare('SELECT id, finding, fingerprint FROM local_issues WHERE binding = ? AND path = ?');
        $select->execute([$binding, $finding['path']]);
        $similar = [];
        foreach ($select->fetchAll(PDO::FETCH_ASSOC) as $item) {
            if ($item['fingerprint'] === $fingerprint) {
                $similar = [$item['id']];
                break;
            }
            if (Evidence::matches(json_decode($item['finding'], true, flags: JSON_THROW_ON_ERROR), $finding)) {
                $similar[] = $item['id'];
            }
        }
        if (count($similar) === 1) {
            $sql = $this->db->prepare('UPDATE local_issues SET finding = ? WHERE id = ?');
            $sql->execute([$this->encode($finding), $similar[0]]);

            return ['issue_id' => (int) $similar[0], 'classification' => 'known'];
        }
        $insert = $this->db->prepare('INSERT INTO local_issues (binding, fingerprint, path, finding) VALUES (?, ?, ?, ?)');
        $insert->execute([$binding, $fingerprint, $finding['path'], $this->encode($finding)]);

        return ['issue_id' => (int) $this->db->lastInsertId(), 'classification' => 'new'];
    }

    private function encode(array $result): string
    {
        return json_encode($result, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
    }
}
