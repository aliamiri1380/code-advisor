<?php

namespace App\Workspace;

use App\GitLab\GitLabClient;
use App\GitLab\GitLabMirror;
use App\Models\GitLabNote;
use App\Models\Issue;
use App\Models\Organization;
use App\Models\Repository;
use App\Models\ReviewRun;
use App\Models\User;
use App\Reviews\ProviderRegistry;
use App\Reviews\ReviewPolicy;
use App\Reviews\RunReview;
use CodeAdvisor\Review\ContextBuilder;
use CodeAdvisor\Review\GitRepository;
use CodeAdvisor\Review\ReviewIndex;
use CodeAdvisor\Review\ReviewText;
use CodeAdvisor\Review\SecretScanner;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use RuntimeException;

final class RepositoryGateway
{
    private const REF_RULES = ['string', 'max:200', 'not_regex:/[\x00-\x20\x7f]/'];

    private const SEVERITIES = ['critical', 'high', 'medium', 'low'];

    private const ACTIONS = ['acknowledge', 'open', 'resolved', 'dismissed', 'accepted_risk', 'under_investigation'];

    public function repositories(User $user): array
    {
        $rows = [];
        foreach (Access::organizations($user)->orderBy('name')->get() as $organization) {
            foreach (Access::repositories($user, $organization)->with(['team', 'gitlab'])->orderBy('name')->get() as $repository) {
                $rows[] = $this->repositorySummary($user, $repository);
            }
        }

        return $rows;
    }

    public function repository(User $user, int $repositoryId, string $required = 'viewer'): Repository
    {
        $repository = Repository::query()->find($repositoryId);
        abort_unless($repository, 404, 'Repository not found.');

        return Access::repository($user, $repository->organization_id, $repository->id, $required);
    }

    public function getRepository(User $user, int $repositoryId): array
    {
        $repository = $this->repository($user, $repositoryId);
        $visible = $repository->issues()->whereHas('latestVisibleObservation');
        $totals = (clone $visible)->selectRaw('dashboard_status, count(*) as total')->groupBy('dashboard_status')->pluck('total', 'dashboard_status');
        $binding = $repository->gitlab;
        $policy = ReviewPolicy::effective($repository);

        return [
            'repository' => $this->repositorySummary($user, $repository),
            'role' => Access::role($user->id, $repository->organization, $repository->team_id, $repository->id),
            'policy' => $policy,
            'gitlab' => $binding ? [
                'active' => (bool) $binding->active,
                'origin' => $binding->origin,
                'project_path' => $binding->project_path,
                'project_id' => $binding->project_id,
                'default_branch' => $binding->default_branch,
                'synced_at' => $binding->synced_at?->toIso8601String(),
            ] : null,
            'ai_available' => app(ProviderRegistry::class)->isAvailable($repository->organization, $policy['values']),
            'metrics' => [
                'issues_total' => $totals->sum(),
                'issues_unresolved' => $totals->only(Issue::UNRESOLVED)->sum(),
                'issues_resolved' => (int) ($totals['resolved'] ?? 0),
                'issues_dismissed' => (int) ($totals['dismissed'] ?? 0),
                'runs' => $repository->runs()->where('dashboard_visible', true)->count(),
                'merge_requests' => $binding?->mergeRequests()->count() ?? 0,
            ],
        ];
    }

    private function repositorySummary(User $user, Repository $repository): array
    {
        $policy = ReviewPolicy::effective($repository)['values'];

        return [
            'id' => $repository->id,
            'name' => $repository->name,
            'organization_id' => $repository->organization_id,
            'organization' => $repository->organization?->name,
            'team_id' => $repository->team_id,
            'team' => $repository->team?->name,
            'target' => $repository->target,
            'role' => Access::role($user->id, $repository->organization, $repository->team_id, $repository->id),
            'source_ready' => $repository->source_ready,
            'gitlab_connected' => (bool) ($repository->gitlab?->active ?? false),
            'delivery' => [
                'dashboard' => (bool) $policy['dashboard'],
                'cli' => (bool) $policy['cli'],
                'gitlab' => (bool) $policy['gitlab'],
            ],
            'ai_available' => app(ProviderRegistry::class)->isAvailable($repository->organization, $policy),
        ];
    }

    public function listFiles(User $user, int $repositoryId, array $input): array
    {
        $repository = $this->repository($user, $repositoryId);
        $data = Validator::make($input, [
            'ref' => ['sometimes', 'nullable', ...self::REF_RULES],
            'prefix' => ['sometimes', 'nullable', 'string', 'max:500', 'not_regex:/[\x00-\x1f\x7f]/'],
            'limit' => ['sometimes', 'integer', 'between:1,500'],
            'offset' => ['sometimes', 'integer', 'between:0,100000'],
        ])->validate();
        $prefix = $data['prefix'] ?? null;
        if (is_string($prefix) && (str_starts_with($prefix, '/') || in_array('..', explode('/', $prefix), true))) {
            throw ValidationException::withMessages(['prefix' => 'Use a repository-relative path prefix.']);
        }
        $git = $this->openGit($repository);
        $commit = $this->resolveCommit($git, $data['ref'] ?? $repository->target, 'ref');
        $inventory = $git->inventory($commit);
        $paths = array_keys($inventory['files']);
        if ($prefix !== null && $prefix !== '') {
            $paths = array_values(array_filter($paths, fn ($path) => str_starts_with((string) $path, $prefix)));
        }
        sort($paths, SORT_STRING);
        $total = count($paths);
        $limit = (int) ($data['limit'] ?? 200);
        $offset = (int) ($data['offset'] ?? 0);
        $selected = array_slice($paths, $offset, $limit);
        $files = array_map(fn ($path) => ['path' => (string) $path, 'bytes' => $inventory['files'][$path]['bytes']], $selected);

        return [
            'repository_id' => $repository->id,
            'commit' => $commit,
            'prefix' => $prefix,
            'files' => $files,
            'total' => $total,
            'offset' => $offset,
            'limit' => $limit,
            'truncated' => $offset + count($files) < $total,
        ];
    }

    public function readFile(User $user, int $repositoryId, array $input): array
    {
        $repository = $this->repository($user, $repositoryId);
        $data = Validator::make($input, [
            'path' => ['required', 'string', 'max:500'],
            'ref' => ['sometimes', 'nullable', ...self::REF_RULES],
            'start_line' => ['sometimes', 'integer', 'between:1,2147483647'],
            'end_line' => ['sometimes', 'integer', 'between:1,2147483647'],
        ])->validate();
        $path = $data['path'];
        if (! ContextBuilder::usablePath($path)) {
            throw ValidationException::withMessages(['path' => 'Use a safe repository-relative path.']);
        }
        $git = $this->openGit($repository);
        $commit = $this->resolveCommit($git, $data['ref'] ?? $repository->target, 'ref');
        $inventory = $git->inventory($commit);
        $file = $inventory['files'][$path] ?? null;
        abort_unless($file, 404, 'File not found in the selected revision.');
        abort_if($file['bytes'] > ContextBuilder::MAX_FILE_BYTES, 413, 'File exceeds the 128 KB read limit; use the diff or search tools instead.');
        try {
            $source = $git->blob($commit, $path);
        } catch (RuntimeException) {
            abort(422, 'File is not readable as text.');
        }
        if (! mb_check_encoding($source, 'UTF-8') || str_contains($source, "\0") || str_contains($source, 'PRIVATE KEY-----')) {
            abort(422, 'File is not available as text.');
        }
        $text = SecretScanner::redact($source);
        $lines = explode("\n", $text);
        if (end($lines) === '') {
            array_pop($lines);
        }
        $totalLines = count($lines);
        $start = (int) ($data['start_line'] ?? 1);
        $requestedEnd = (int) ($data['end_line'] ?? min($totalLines, $start + 199));
        if ($requestedEnd < $start) {
            throw ValidationException::withMessages(['end_line' => 'The end line must be greater than or equal to the start line.']);
        }
        if ($requestedEnd - $start + 1 > 400) {
            throw ValidationException::withMessages(['end_line' => 'Request at most 400 lines per read.']);
        }
        if ($totalLines > 0 && $start > $totalLines) {
            throw ValidationException::withMessages(['start_line' => 'The start line is beyond the end of the file.']);
        }
        $end = min($requestedEnd, $totalLines);
        $rows = [];
        $bytes = 0;
        $truncated = $end < $requestedEnd;
        for ($line = $start; $line <= $end; $line++) {
            $value = mb_strcut(preg_replace('/[\x00-\x08\x0b-\x1f\x7f]/', '', mb_scrub($lines[$line - 1], 'UTF-8')), 0, 4000, 'UTF-8');
            $entry = ['line' => $line, 'text' => $value];
            $cost = strlen($value) + 24;
            if ($bytes + $cost > 65536) {
                $truncated = true;
                break;
            }
            $rows[] = $entry;
            $bytes += $cost;
        }

        return [
            'repository_id' => $repository->id,
            'path' => $path,
            'commit' => $commit,
            'total_lines' => $totalLines,
            'start_line' => $start,
            'end_line' => $rows === [] ? $start - 1 : $rows[count($rows) - 1]['line'],
            'lines' => $rows,
            'truncated' => $truncated,
        ];
    }

    public function getDiff(User $user, int $repositoryId, array $input): array
    {
        $repository = $this->repository($user, $repositoryId);
        $data = Validator::make($input, [
            'base' => ['sometimes', 'nullable', ...self::REF_RULES],
            'head' => ['sometimes', 'nullable', ...self::REF_RULES],
            'merge_request_iid' => ['sometimes', 'nullable', 'integer', 'between:1,2147483647'],
            'max_files' => ['sometimes', 'integer', 'between:1,100'],
        ])->validate();
        $maxFiles = (int) ($data['max_files'] ?? 50);
        $iid = isset($data['merge_request_iid']) ? (int) $data['merge_request_iid'] : null;
        if ($iid !== null && (isset($data['base']) || isset($data['head']))) {
            throw ValidationException::withMessages(['merge_request_iid' => 'Choose either a merge request or base/head refs, not both.']);
        }
        if ($iid !== null) {
            $binding = $repository->gitlab;
            abort_unless($binding?->active, 409, 'This repository has no active GitLab connection.');
            $mr = $binding->mergeRequests()->where('iid', $iid)->firstOrFail();
            $refs = $mr->refs;
            abort_unless(is_array($refs) && isset($refs['base_sha'], $refs['head_sha']), 409, 'GitLab has not prepared this merge request diff yet.');
            try {
                $git = (new GitLabMirror())->open($binding, $iid);
                $base = $git->commit($refs['base_sha']);
                $head = $git->commit($refs['head_sha']);
            } catch (RuntimeException $exception) {
                abort(409, $exception->getMessage());
            }
        } else {
            $git = $this->openGit($repository);
            $baseCommit = $this->resolveCommit($git, $data['base'] ?? $repository->target, 'base');
            $headCommit = $this->resolveCommit($git, $data['head'] ?? 'HEAD', 'head');
            try {
                $base = $git->mergeBase($baseCommit, $headCommit);
            } catch (RuntimeException $exception) {
                throw ValidationException::withMessages(['head' => $exception->getMessage()]);
            }
            $head = $headCommit;
        }
        $changed = array_values(array_filter($git->changedPaths($base, $head), ContextBuilder::usablePath(...)));
        sort($changed, SORT_STRING);
        $total = count($changed);
        $files = [];
        foreach (array_slice($changed, 0, $maxFiles) as $path) {
            try {
                $patch = $git->patch($base, $head, $path);
            } catch (RuntimeException) {
                $files[] = ['path' => $path, 'patch' => null, 'binary' => true, 'truncated' => false];

                continue;
            }
            if (str_contains($patch, "\0")) {
                $files[] = ['path' => $path, 'patch' => null, 'binary' => true, 'truncated' => false];

                continue;
            }
            $patch = SecretScanner::redact(mb_scrub($patch, 'UTF-8'));
            $truncated = strlen($patch) > 16384;
            if ($truncated) {
                $patch = mb_strcut($patch, 0, 16384, 'UTF-8');
            }
            $files[] = ['path' => $path, 'patch' => $patch, 'binary' => false, 'truncated' => $truncated];
        }

        return [
            'repository_id' => $repository->id,
            'merge_request_iid' => $iid,
            'base_sha' => $base,
            'head_sha' => $head,
            'files' => $files,
            'total_files' => $total,
            'omitted_files' => max(0, $total - count($files)),
        ];
    }

    public function indexStats(User $user, int $repositoryId, array $input): array
    {
        $repository = $this->repository($user, $repositoryId);
        $data = Validator::make($input, ['ref' => ['sometimes', 'nullable', ...self::REF_RULES]])->validate();
        $git = $this->openGit($repository);
        $commit = $this->resolveCommit($git, $data['ref'] ?? $repository->target, 'ref');
        $index = new ReviewIndex($git, $commit, $commit, $repository->reviewIndex());
        try {
            $index->prepare($git);
        } catch (RuntimeException $exception) {
            throw ValidationException::withMessages(['ref' => $exception->getMessage()]);
        }

        return [
            'repository_id' => $repository->id,
            'commit' => $commit,
            'index_version' => ReviewIndex::VERSION,
            'files' => $index->head['count'],
            ...$index->stats(),
        ];
    }

    public function findSymbol(User $user, int $repositoryId, array $input): array
    {
        $repository = $this->repository($user, $repositoryId);
        $data = Validator::make($input, [
            'symbol' => ['required', 'string', 'max:128', 'regex:/\A[A-Za-z_$][A-Za-z0-9_$.:\\\\-]{0,127}\z/'],
            'ref' => ['sometimes', 'nullable', ...self::REF_RULES],
            'limit' => ['sometimes', 'integer', 'between:1,100'],
        ])->validate();
        $limit = (int) ($data['limit'] ?? 50);
        $symbol = $data['symbol'];
        $git = $this->openGit($repository);
        $commit = $this->resolveCommit($git, $data['ref'] ?? $repository->target, 'ref');
        $index = new ReviewIndex($git, $commit, $commit, $repository->reviewIndex());
        try {
            $index->prepare($git);
            $definitions = array_values(array_filter($index->definitionPaths($symbol), ContextBuilder::usablePath(...)));
            $references = array_values(array_filter($git->referencePaths($commit, [$symbol]), ContextBuilder::usablePath(...)));
        } catch (RuntimeException $exception) {
            throw ValidationException::withMessages(['symbol' => $exception->getMessage()]);
        }
        sort($definitions, SORT_STRING);
        sort($references, SORT_STRING);

        return [
            'repository_id' => $repository->id,
            'commit' => $commit,
            'symbol' => $symbol,
            'definitions' => array_slice($definitions, 0, $limit),
            'definition_count' => count($definitions),
            'references' => array_slice($references, 0, $limit),
            'reference_count' => count($references),
            'truncated' => count($definitions) > $limit || count($references) > $limit,
        ];
    }

    public function listRuns(User $user, int $repositoryId, array $input): array
    {
        $repository = $this->repository($user, $repositoryId);
        $data = Validator::make($input, [
            'limit' => ['sometimes', 'integer', 'between:1,100'],
            'offset' => ['sometimes', 'integer', 'between:0,10000'],
        ])->validate();
        $limit = (int) ($data['limit'] ?? 20);
        $offset = (int) ($data['offset'] ?? 0);
        $query = $repository->runs()->where('dashboard_visible', true);
        $total = (clone $query)->count();
        $runs = $query->with('mergeRequest')->latest('id')->offset($offset)->limit($limit)->get()->map(fn (ReviewRun $run) => $this->runSummary($run))->all();

        return ['repository_id' => $repository->id, 'runs' => $runs, 'total' => $total, 'offset' => $offset, 'limit' => $limit];
    }

    public function getRun(User $user, int $repositoryId, string $runId): array
    {
        $repository = $this->repository($user, $repositoryId);
        $run = $repository->runs()->where('dashboard_visible', true)->with('mergeRequest')->find($runId);
        abort_unless($run, 404, 'Review run not found.');
        $result = is_array($run->result) ? $run->result : [];
        $findings = array_map(fn ($finding) => $this->safeFinding(is_array($finding) ? $finding : []), array_slice($result['findings'] ?? [], 0, 250));
        $context = is_array($result['context'] ?? null) ? $result['context'] : [];
        $safeContext = array_intersect_key($context, array_flip([
            'files', 'changed', 'omitted', 'truncated', 'changed_reviewed', 'change_batches', 'reviewed_batches',
            'concluded_batches', 'ai_requests', 'verification_requests', 'verification_pending', 'context_followups', 'context_pending',
        ]));
        if (isset($context['references']) && is_array($context['references'])) {
            $safeContext['references'] = array_slice(array_values(array_filter($context['references'], 'is_string')), 0, 100);
        }
        $errors = [];
        foreach (($result['errors'] ?? []) as $stage => $error) {
            if (is_string($stage) && is_string($error)) {
                $errors[$stage] = ReviewText::clean($error, 1000);
            }
        }

        return [
            ...$this->runSummary($run),
            'summary' => ReviewText::clean($result['summary'] ?? '', 1800),
            'stages' => is_array($result['stages'] ?? null) ? array_intersect_key($result['stages'], array_flip(['ai', 'security'])) : [],
            'context' => $safeContext,
            'errors' => $errors,
            'findings' => $findings,
        ];
    }

    public function priorFindings(User $user, int $repositoryId, string $runId): array
    {
        $repository = $this->repository($user, $repositoryId);
        $current = $repository->runs()->where('dashboard_visible', true)->find($runId);
        abort_unless($current, 404, 'Review run not found.');
        if (! $current->verified || ($current->result['stages']['ai'] ?? 'skipped') === 'skipped') {
            return [];
        }
        $earlier = $repository->runs()->where('dashboard_visible', true)->where('verified', true)
            ->where('base_sha', $current->base_sha)->where('head_sha', $current->head_sha)->where('id', '<', $current->id)
            ->select(['id', 'result'])->latest('id')->cursor();
        $severity = array_flip(self::SEVERITIES);
        $ranks = $findings = [];
        foreach ($current->result['findings'] ?? [] as $finding) {
            if (($finding['source'] ?? null) === 'ai' && isset($finding['issue_id'], $finding['severity'])) {
                $ranks[$finding['issue_id']] = $severity[$finding['severity']];
            }
        }
        foreach ($earlier as $prior) {
            foreach ($prior->result['findings'] ?? [] as $finding) {
                if (($finding['source'] ?? null) !== 'ai' || ! isset($finding['issue_id'], $finding['severity'])) {
                    continue;
                }
                $issue = $finding['issue_id'];
                $rank = $severity[$finding['severity']];
                if ($rank < ($ranks[$issue] ?? PHP_INT_MAX)) {
                    $ranks[$issue] = $rank;
                    $findings[$issue] = $finding + ['review_run_id' => $prior->id];
                }
            }
        }
        $active = $repository->issues()->whereKey(array_keys($findings))
            ->whereIn('dashboard_status', ['open', 'under_investigation', 'reintroduced'])->pluck('id')->flip()->all();
        $findings = array_intersect_key($findings, $active);
        uasort($findings, fn (array $left, array $right): int => $severity[$left['severity']] <=> $severity[$right['severity']]);

        return array_map(fn ($finding) => $this->safeFinding($finding), array_values($findings));
    }

    private function runSummary(ReviewRun $run): array
    {
        $result = is_array($run->result) ? $run->result : [];

        return [
            'id' => $run->id,
            'repository_id' => $run->repository_id,
            'status' => $run->status,
            'trigger' => $run->trigger,
            'base_sha' => $run->base_sha,
            'head_sha' => $run->head_sha,
            'verified' => (bool) $run->verified,
            'gitlab_status' => $run->gitlab_status,
            'merge_request_iid' => $run->mergeRequest?->iid,
            'summary' => ReviewText::clean($result['summary'] ?? '', 600),
            'stages' => is_array($result['stages'] ?? null) ? array_intersect_key($result['stages'], array_flip(['ai', 'security'])) : [],
            'findings_count' => is_array($result['findings'] ?? null) ? count($result['findings']) : 0,
            'error' => $run->error ? ReviewText::clean($run->error, 350) : null,
            'created_at' => $run->created_at?->toIso8601String(),
            'updated_at' => $run->updated_at?->toIso8601String(),
        ];
    }

    private function safeFinding(array $finding): array
    {
        $clean = [];
        foreach (['source', 'rule', 'severity', 'path', 'title', 'description', 'evidence', 'issue_id', 'classification', 'review_run_id'] as $key) {
            if (! array_key_exists($key, $finding)) {
                continue;
            }
            $value = $finding[$key];
            $clean[$key] = match ($key) {
                'source', 'rule' => ReviewText::clean($value, 100),
                'severity' => in_array($value, self::SEVERITIES, true) ? $value : 'low',
                'path' => ReviewText::clean($value, 500),
                'title' => ReviewText::clean($value, 160),
                'description' => ReviewText::clean($value, 1400),
                'evidence' => ReviewText::clean($value, 200),
                'issue_id', 'review_run_id' => is_numeric($value) ? (int) $value : null,
                'classification' => ReviewText::clean($value, 24),
                default => null,
            };
        }
        if (isset($finding['line']) && is_numeric($finding['line'])) {
            $clean['line'] = (int) $finding['line'];
        }
        if (isset($finding['sources']) && is_array($finding['sources'])) {
            $clean['sources'] = array_values(array_intersect(array_map('strval', $finding['sources']), ['ai', 'security', 'human']));
        }

        return $clean;
    }

    public function listIssues(User $user, int $repositoryId, array $input): array
    {
        $repository = $this->repository($user, $repositoryId);
        $data = Validator::make($input, [
            'status' => ['sometimes', 'nullable', Rule::in([...self::ACTIONS, 'reintroduced'])],
            'limit' => ['sometimes', 'integer', 'between:1,100'],
            'offset' => ['sometimes', 'integer', 'between:0,10000'],
        ])->validate();
        $limit = (int) ($data['limit'] ?? 50);
        $offset = (int) ($data['offset'] ?? 0);
        $query = $repository->issues()->whereHas('latestVisibleObservation')
            ->when(isset($data['status']), fn ($builder) => $builder->where('dashboard_status', $data['status']));
        $total = (clone $query)->count();
        $issues = $query->with('latestVisibleObservation.run')->latest('updated_at')->offset($offset)->limit($limit)->get()
            ->map(fn (Issue $issue) => $this->issuePayload($issue))->all();

        return ['repository_id' => $repository->id, 'issues' => $issues, 'total' => $total, 'offset' => $offset, 'limit' => $limit];
    }

    public function getIssue(User $user, int $repositoryId, int $issueId): array
    {
        $repository = $this->repository($user, $repositoryId);
        $record = $repository->issues()->whereHas('latestVisibleObservation')->find($issueId);
        abort_unless($record, 404, 'Issue not found.');
        $observations = $record->observations()->whereHas('run', fn ($run) => $run->where('dashboard_visible', true))
            ->with('run.mergeRequest')->latest('id')->limit(100)->get()->map(fn ($observation) => [
                'run_id' => $observation->review_run_id,
                'commit' => $observation->run->head_sha,
                'merge_request' => $observation->run->mergeRequest?->iid,
                'verified' => $observation->run->verified,
                'finding' => $this->safeFinding(is_array($observation->finding) ? $observation->finding : []),
                'classification' => ReviewText::clean($observation->classification, 40),
                'at' => $observation->created_at,
            ]);
        $events = DB::table('issue_events')->where('issue_id', $issueId)->where(function ($query): void {
            $query->whereNull('review_run_id')->orWhereIn('review_run_id', DB::table('review_runs')->where('dashboard_visible', true)->select('id'));
        })->orderByDesc('id')->limit(100)->get(['action', 'reason', 'review_run_id', 'commit_sha', 'created_at']);
        $notes = $repository->gitlab ? GitLabNote::query()->whereIn('gitlab_merge_request_id', $repository->gitlab->mergeRequests()->select('id'))
            ->join('gitlab_merge_requests', 'gitlab_merge_requests.id', '=', 'gitlab_notes.gitlab_merge_request_id')
            ->where('issue_id', $issueId)->where('codeadvisor', false)->latest('gitlab_notes.id')->limit(100)
            ->get(['gitlab_notes.*', 'gitlab_merge_requests.iid as merge_request'])->map(fn (GitLabNote $note) => [
                'id' => $note->id,
                'remote_id' => $note->remote_id,
                'merge_request' => $note->merge_request,
                'author' => $note->author,
                'body' => ReviewText::clean($note->body, 4000),
                'resolved' => (bool) $note->resolved,
                'decision' => $note->decision,
                'position' => $note->position,
                'posted_at' => $note->posted_at?->toIso8601String(),
            ])->all() : [];

        return $this->issuePayload($record) + [
            'observations' => $observations->all(),
            'events' => $events->all(),
            'notes' => $notes,
        ];
    }

    private function issuePayload(Issue $issue): array
    {
        $observation = $issue->latestVisibleObservation;

        return [
            'id' => $issue->id,
            'status' => $issue->dashboard_status,
            'acknowledged' => $issue->acknowledged,
            'finding' => $this->safeFinding(is_array($observation?->finding) ? $observation->finding : []),
            'last_seen_commit' => $observation?->run?->head_sha,
            'last_seen_at' => $observation?->created_at,
        ];
    }

    public function listMergeRequests(User $user, int $repositoryId, array $input): array
    {
        $repository = $this->repository($user, $repositoryId);
        $data = Validator::make($input, [
            'state' => ['sometimes', 'nullable', Rule::in(['opened', 'closed', 'merged'])],
            'limit' => ['sometimes', 'integer', 'between:1,100'],
            'offset' => ['sometimes', 'integer', 'between:0,10000'],
        ])->validate();
        $binding = $repository->gitlab()->first();
        abort_unless($binding, 404, 'This repository has no GitLab connection.');
        $limit = (int) ($data['limit'] ?? 30);
        $offset = (int) ($data['offset'] ?? 0);
        $query = $binding->mergeRequests()->when(isset($data['state']), fn ($builder) => $builder->where('state', $data['state']));
        $total = (clone $query)->count();
        $rows = $query->orderByDesc('iid')->offset($offset)->limit($limit)->get()->map(fn ($mr) => $this->mergeRequestPayload($mr))->all();

        return [
            'repository_id' => $repository->id,
            'merge_requests' => $rows,
            'total' => $total,
            'offset' => $offset,
            'limit' => $limit,
        ];
    }

    public function getMergeRequest(User $user, int $repositoryId, int $iid): array
    {
        $repository = $this->repository($user, $repositoryId);
        $binding = $repository->gitlab()->first();
        abort_unless($binding, 404, 'This repository has no GitLab connection.');
        $mr = $binding->mergeRequests()->where('iid', $iid)->first();
        abort_unless($mr, 404, 'Merge request not found.');
        $runs = $mr->runs()->where('dashboard_visible', true)->latest('id')->limit(30)->get()->map(fn (ReviewRun $run) => $this->runSummary($run))->all();
        $notes = $mr->notes()->where('codeadvisor', false)->orderBy('remote_id')->limit(150)->get()->map(fn (GitLabNote $note) => [
            'id' => $note->id,
            'remote_id' => $note->remote_id,
            'author' => $note->author,
            'body' => ReviewText::clean($note->body, 4000),
            'resolved' => (bool) $note->resolved,
            'decision' => $note->decision,
            'position' => $note->position,
            'posted_at' => $note->posted_at?->toIso8601String(),
        ])->all();
        $findings = $mr->runs()->where('dashboard_visible', true)->get()->flatMap(fn (ReviewRun $run) => $run->result['findings'] ?? []);

        return [
            'merge_request' => $this->mergeRequestPayload($mr),
            'url' => $binding->origin.'/'.$binding->project_path.'/-/merge_requests/'.$iid,
            'runs' => $runs,
            'notes' => $notes,
            'metrics' => [
                'total' => $findings->unique('issue_id')->count(),
                ...collect(['new', 'known', 'resolved', 'reintroduced'])
                    ->mapWithKeys(fn ($classification) => [$classification => $findings->where('classification', $classification)->unique('issue_id')->count()])->all(),
            ],
        ];
    }

    private function mergeRequestPayload($mr): array
    {
        return [
            'id' => $mr->id,
            'iid' => $mr->iid,
            'title' => $mr->title,
            'state' => $mr->state,
            'target_branch' => $mr->target_branch,
            'labels' => $mr->labels ?? [],
            'refs' => $mr->refs,
            'merge_sha' => $mr->merge_sha,
            'remote_updated_at' => $mr->remote_updated_at?->toIso8601String(),
            'notes_synced_at' => $mr->notes_synced_at?->toIso8601String(),
            'updated_at' => $mr->updated_at?->toIso8601String(),
        ];
    }

    public function startRun(User $user, int $repositoryId, array $input): array
    {
        $repository = $this->repository($user, $repositoryId, 'reviewer');
        $data = Validator::make($input, [
            'head' => ['sometimes', 'nullable', ...self::REF_RULES],
            'ai' => ['required', 'boolean'],
            'security' => ['required', 'boolean'],
        ])->validate();
        if (! $data['ai'] && ! $data['security']) {
            throw ValidationException::withMessages(['ai' => 'Select at least one review stage.']);
        }
        abort_unless($repository->source_ready, 409, 'Connect GitLab or attach a Git source before requesting a review.');
        $git = $this->reviewSource($repository, 'head');
        $target = $this->reviewCommit($git, $repository->target, 'target');
        $head = $this->reviewCommit($git, $data['head'] ?? 'HEAD', 'head');
        try {
            $base = $git->mergeBase($target, $head);
        } catch (RuntimeException $exception) {
            throw ValidationException::withMessages(['head' => $exception->getMessage()]);
        }
        $policy = ReviewPolicy::effective($repository)['values'];
        $run = DB::transaction(function () use ($repository, $user, $data, $base, $head, $policy): ReviewRun {
            $run = $repository->runs()->create([
                'requested_by' => $user->id,
                'status' => 'queued',
                'base_sha' => $base,
                'head_sha' => $head,
                'source_path' => $repository->source_path ?? '',
                'policy' => $policy,
                'input' => [
                    'ai' => (bool) $data['ai'],
                    'security' => (bool) $data['security'],
                    'context_budget' => ReviewPolicy::contextBudget($policy['review_depth']),
                ],
                'dashboard_visible' => $policy['dashboard'],
                'cli_visible' => $policy['cli'],
            ]);
            Bus::dispatch(new RunReview($run->id));

            return $run;
        });

        return ['repository_id' => $repository->id, 'id' => $policy['dashboard'] ? $run->id : null, 'status' => $run->status, 'base_sha' => $base, 'head_sha' => $head];
    }

    public function updateIssue(User $user, int $repositoryId, int $issueId, array $input): array
    {
        $repository = $this->repository($user, $repositoryId, 'reviewer');
        $data = Validator::make($input, [
            'action' => ['required', Rule::in(self::ACTIONS)],
            'reason' => 'required_if:action,resolved,dismissed,accepted_risk|nullable|string|max:500',
        ])->validate();
        $updated = DB::transaction(function () use ($repository, $issueId, $data, $user): Issue {
            Repository::query()->lockForUpdate()->findOrFail($repository->id);
            $record = $repository->issues()->whereHas('latestVisibleObservation')->lockForUpdate()->findOrFail($issueId);
            $isAcknowledgement = $data['action'] === 'acknowledge';
            if (($isAcknowledgement && $record->acknowledged) || (! $isAcknowledgement && $record->status === $data['action'] && $record->dashboard_status === $data['action'])) {
                return $record;
            }
            $record->update($isAcknowledgement ? ['acknowledged' => true] : [
                'status' => $data['action'],
                'dashboard_status' => $data['action'],
                'resolved_sha' => null,
            ]);
            DB::table('issue_events')->insert([
                'issue_id' => $record->id,
                'user_id' => $user->id,
                'action' => $data['action'],
                'reason' => ReviewText::clean($data['reason'] ?? '', 500) ?: null,
                'created_at' => now(),
            ]);

            return $record;
        }, 3);
        $updated->load('latestVisibleObservation.run');

        return $this->issuePayload($updated);
    }

    public function postMergeRequestComment(User $user, int $repositoryId, int $iid, array $input): array
    {
        $repository = $this->repository($user, $repositoryId, 'reviewer');
        $data = Validator::make($input, ['body' => ['required', 'string', 'max:4000']])->validate();
        $body = trim(SecretScanner::redact(ReviewText::clean($data['body'], 4000)));
        if ($body === '') {
            throw ValidationException::withMessages(['body' => 'Write a comment before posting.']);
        }
        abort_unless(ReviewPolicy::effective($repository)['values']['gitlab'], 409, 'GitLab delivery is disabled by review policy.');
        $binding = $repository->gitlab;
        abort_unless($binding?->active && $binding->write_token, 409, 'A GitLab comment credential is not configured for this repository.');
        $client = new GitLabClient($binding);
        $resource = $client->project('/merge_requests/'.$iid);
        try {
            $remote = $client->get($resource);
            abort_unless((int) ($remote['iid'] ?? 0) === $iid && ($remote['state'] ?? null) === 'opened', 409, 'Only open merge requests can receive comments.');
            $note = $client->post($resource.'/notes', ['body' => $body."\n\n<!-- codeadvisor:mcp -->"]);
        } catch (RuntimeException $exception) {
            abort(502, $exception->getMessage());
        }

        return [
            'repository_id' => $repository->id,
            'merge_request_iid' => $iid,
            'note_id' => $note['id'] ?? null,
            'body' => $body,
        ];
    }

    private function openGit(Repository $repository, ?int $iid = null): GitRepository
    {
        try {
            if ($iid !== null || ! $repository->source_path) {
                $binding = $repository->gitlab;
                abort_unless($binding?->active, 409, 'This repository has no active GitLab connection.');
                return (new GitLabMirror())->open($binding, $iid);
            }

            return new GitRepository($repository->source_path);
        } catch (RuntimeException $exception) {
            abort(409, $exception->getMessage());
        }
    }

    private function resolveCommit(GitRepository $git, string $ref, string $field): string
    {
        if (! is_string($ref) || $ref === '' || strlen($ref) > 200 || preg_match('/[\x00-\x20\x7f]/', $ref)) {
            throw ValidationException::withMessages([$field => 'Use a valid Git ref.']);
        }
        try {
            return $git->commit($ref);
        } catch (RuntimeException) {
            throw ValidationException::withMessages([$field => "The Git ref \"$ref\" was not found in the repository."]);
        }
    }

    private function reviewSource(Repository $repository, string $field): GitRepository
    {
        try {
            return $repository->source_path ? new GitRepository($repository->source_path) : (new GitLabMirror())->open($repository->gitlab);
        } catch (RuntimeException $exception) {
            throw ValidationException::withMessages([$field => $exception->getMessage()]);
        }
    }

    private function reviewCommit(GitRepository $git, string $ref, string $field): string
    {
        try {
            return $git->commit($ref);
        } catch (RuntimeException) {
            $message = $field === 'target'
                ? "Target branch \"$ref\" was not found in the Git source. Set an existing target branch in repository Settings."
                : "Branch or commit \"$ref\" was not found in the Git source.";
            throw ValidationException::withMessages([$field => $message]);
        }
    }
}
