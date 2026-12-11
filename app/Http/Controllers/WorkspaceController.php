<?php

namespace App\Http\Controllers;

use App\GitLab\GitLabMirror;
use App\GitLab\RemoveGitLabMirror;
use App\Models\GitLabNote;
use App\Models\Issue;
use App\Models\Organization;
use App\Models\Repository;
use App\Models\Team;
use App\Reviews\ProviderRegistry;
use App\Reviews\ReviewPolicy;
use App\Reviews\RunReview;
use App\Workspace\Access;
use CodeAdvisor\Review\GitRepository;
use CodeAdvisor\Review\ReviewText;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use RuntimeException;

final class WorkspaceController
{
    private const GIT_REF_RULES = ['string', 'max:200', 'not_regex:/[\x00-\x20\x7f]/'];

    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $providers = app(ProviderRegistry::class);

        return response()->json(Access::organizations($user)->orderBy('name')->get()->map(function (Organization $org) use ($user, $providers): Organization {
            $org->setAttribute('role', Access::role($user->id, $org));
            $org->setAttribute('policy', ReviewPolicy::forScopes($org));
            $org->setAttribute('ai_profiles', $providers->available($org));
            $org->setRelation('teams', Access::teams($user, $org)->orderBy('name')->get()->each(function (Team $team) use ($user, $org): void {
                $team->setAttribute('role', Access::role($user->id, $org, $team->id));
                $team->setAttribute('policy', ReviewPolicy::forScopes($org, $team));
            }));
            $org->setRelation('repositories', Access::repositories($user, $org)->with('gitlab')->orderBy('name')->get()
                ->each(fn (Repository $repo) => $repo->setAttribute('role', Access::role($user->id, $org, $repo->team_id, $repo->id))));

            return $org;
        }));
    }

    public function createOrganization(Request $request): JsonResponse
    {
        $data = $request->validate(['name' => 'required|string|max:100']);

        return response()->json($request->user()->organizations()->create($data), 201);
    }

    public function createTeam(Request $request, int $organization): JsonResponse
    {
        $scope = Access::organization($request->user(), $organization, 'admin');
        $data = $request->validate(['name' => 'required|string|max:100']);

        return response()->json($scope->teams()->create($data), 201);
    }

    public function createRepository(Request $request, int $organization): JsonResponse
    {
        $scope = Access::organization($request->user(), $organization, 'admin');
        $data = $request->validate($this->repositoryRules($scope->id));

        return response()->json($scope->repositories()->create($data), 201);
    }

    private function repositoryRules(int $organization): array
    {
        return [
            'name' => ['required', 'string', 'max:100'],
            'target' => ['required', ...self::GIT_REF_RULES],
            'team_id' => ['nullable', 'integer', Rule::exists('teams', 'id')->where('organization_id', $organization)],
        ];
    }

    public function updateOrganization(Request $request, int $organization): JsonResponse
    {
        $scope = Access::organization($request->user(), $organization, 'admin');
        $scope->update(['settings' => ReviewPolicy::update($scope->settings ?? [], $request->all())]);

        return response()->json($scope->settings);
    }

    public function updateTeam(Request $request, int $organization, int $team): JsonResponse
    {
        $scope = Access::team($request->user(), $organization, $team, 'admin');
        $scope->update(['settings' => ReviewPolicy::update($scope->settings ?? [], $request->all())]);

        return response()->json($scope->settings);
    }

    public function updateRepository(Request $request, int $organization, int $repository): JsonResponse
    {
        $scope = Access::repository($request->user(), $organization, $repository, 'admin');
        if ($request->has('team_id')) {
            abort_unless(Access::allows($request->user()->id, $scope->organization, 'admin'), 403);
        }
        $changes = $request->validate(array_map(
            fn (array $rules): array => ['sometimes', ...$rules], $this->repositoryRules($organization),
        ));
        if (isset($changes['target']) && $changes['target'] !== $scope->target && $scope->source_ready) {
            $git = $this->reviewSource($scope, 'target');
            $this->reviewCommit($git, $changes['target'], 'target');
        }
        $scope = DB::transaction(function () use ($request, $organization, $repository, $changes): Repository {
            $repo = Access::repository($request->user(), $organization, $repository, 'admin', lockForUpdate: true);
            if (array_key_exists('team_id', $changes)) {
                abort_unless(Access::allows($request->user()->id, $repo->organization, 'admin'), 403);
            }
            $settings = ReviewPolicy::update($repo->settings ?? [], $request->all());
            if ($settings !== ($repo->settings ?? [])) {
                $changes['settings'] = $settings;
            }
            $repo->update($changes);

            return $repo->wasChanged('team_id') ? $repo->load('team') : $repo;
        }, 3);

        return response()->json(ReviewPolicy::effective($scope));
    }

    public function deleteRepository(Request $request, int $organization, int $repository): Response
    {
        DB::transaction(function () use ($request, $organization, $repository): void {
            $repo = Access::repository($request->user(), $organization, $repository, 'admin', lockForUpdate: true);
            $request->validate(['confirmation' => ['required', 'string', Rule::in(['DELETE'])]]);
            $connectionId = $repo->gitlab?->id;

            DB::table('workspace_members')->where(['organization_id' => $organization, 'scope' => 'repository', 'scope_id' => $repository])->delete();
            $repo->reviewIndex()->clear();
            $repo->delete();

            if ($connectionId !== null) {
                // The database queue records cleanup in the same transaction. Sync must wait for commit.
                $cleanup = new RemoveGitLabMirror($connectionId);
                Bus::dispatch(config('queue.default') === 'sync' ? $cleanup->afterCommit() : $cleanup->beforeCommit());
            }
        }, 3);

        return response()->noContent();
    }

    public function showRepository(Request $request, int $organization, int $repository): JsonResponse
    {
        $scope = Access::repository($request->user(), $organization, $repository);
        $visible = $scope->issues()->whereHas('latestVisibleObservation');
        $totals = (clone $visible)->selectRaw('dashboard_status, count(*) as total')->groupBy('dashboard_status')->pluck('total', 'dashboard_status');
        $issues = $visible->with('latestVisibleObservation.run')->latest('updated_at')->limit(50)->get()
            ->map(fn (Issue $issue): array => $this->issuePayload($issue));
        $runs = $scope->runs()->where('dashboard_visible', true)->latest('id')->limit(30)->get();
        $policy = ReviewPolicy::effective($scope);
        $providers = app(ProviderRegistry::class);

        return response()->json([
            'repository' => $scope,
            'role' => Access::role($request->user()->id, $scope->organization, $scope->team_id, $scope->id),
            'policy' => $policy,
            'gitlab' => $scope->gitlab,
            'merge_requests' => $scope->gitlab?->mergeRequests()->latest('updated_at')->limit(100)->get() ?? [],
            'ai_available' => $providers->isAvailable($scope->organization, $policy['values']),
            'ai_profiles' => $providers->available($scope->organization),
            'metrics' => [
                'total' => $totals->sum(),
                'unresolved' => $totals->only(Issue::UNRESOLVED)->sum(),
                'resolved' => (int) ($totals['resolved'] ?? 0),
                'dismissed' => (int) ($totals['dismissed'] ?? 0),
            ],
            'runs' => $runs,
            'issues' => $issues,
        ]);
    }

    public function priorFindings(Request $request, int $organization, int $repository, string $run): JsonResponse
    {
        $scope = Access::repository($request->user(), $organization, $repository);
        $current = $scope->runs()->where('dashboard_visible', true)->findOrFail($run);
        if (! $current->verified || ($current->result['stages']['ai'] ?? 'skipped') === 'skipped') {
            return response()->json([]);
        }

        $earlier = $scope->runs()->where('dashboard_visible', true)->where('verified', true)
            ->where('base_sha', $current->base_sha)->where('head_sha', $current->head_sha)->where('id', '<', $current->id)
            ->select(['id', 'result'])->latest('id')->cursor();

        $severity = ['critical' => 0, 'high' => 1, 'medium' => 2, 'low' => 3];
        $ranks = $findings = [];
        foreach ($current->result['findings'] ?? [] as $finding) {
            if ($finding['source'] === 'ai' && isset($finding['issue_id'])) {
                $ranks[$finding['issue_id']] = $severity[$finding['severity']];
            }
        }
        // A run keeps each verified finding even when AI and security share an issue observation.
        foreach ($earlier as $prior) {
            foreach ($prior->result['findings'] ?? [] as $finding) {
                if ($finding['source'] !== 'ai' || ! isset($finding['issue_id'])) {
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

        $active = $scope->issues()->whereKey(array_keys($findings))
            ->whereIn('dashboard_status', ['open', 'under_investigation', 'reintroduced'])->pluck('id')->flip()->all();
        $findings = array_intersect_key($findings, $active);
        uasort($findings, fn (array $left, array $right): int => $severity[$left['severity']] <=> $severity[$right['severity']]);

        return response()->json(array_values($findings));
    }

    public function startRun(Request $request, int $organization, int $repository): JsonResponse
    {
        $scope = Access::repository($request->user(), $organization, $repository, 'reviewer');
        $input = $request->validate([
            'head' => ['nullable', ...self::GIT_REF_RULES],
            'ai' => 'required|boolean',
            'security' => 'required|boolean',
        ]);
        if (! $input['ai'] && ! $input['security']) {
            throw ValidationException::withMessages(['ai' => 'Select at least one review stage.']);
        }
        abort_unless($scope->source_ready, 409, 'Connect GitLab or attach a Git source before requesting a review.');
        $git = $this->reviewSource($scope, 'head');
        $target = $this->reviewCommit($git, $scope->target, 'target');
        $head = $this->reviewCommit($git, $input['head'] ?? 'HEAD', 'head');
        try {
            $base = $git->mergeBase($target, $head);
        } catch (RuntimeException $exception) {
            throw ValidationException::withMessages(['head' => $exception->getMessage()]);
        }
        $policy = ReviewPolicy::effective($scope)['values'];
        $run = DB::transaction(function () use ($scope, $request, $input, $base, $head, $policy) {
            $run = $scope->runs()->create([
                'requested_by' => $request->user()->id,
                'status' => 'queued', 'base_sha' => $base, 'head_sha' => $head,
                'source_path' => $scope->source_path ?? '', 'policy' => $policy,
                'input' => [
                    'ai' => (bool) $input['ai'], 'security' => (bool) $input['security'],
                    'context_budget' => ReviewPolicy::contextBudget($policy['review_depth']),
                ],
                'dashboard_visible' => $policy['dashboard'],
                'cli_visible' => $policy['cli'],
            ]);
            Bus::dispatch(new RunReview($run->id));

            return $run;
        });

        return response()->json(['id' => $policy['dashboard'] ? $run->id : null, 'status' => $run->status], 202);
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

    public function updateIssue(Request $request, int $organization, int $repository, int $issue): JsonResponse
    {
        $scope = Access::repository($request->user(), $organization, $repository, 'reviewer');
        $actions = ['acknowledge', 'open', 'resolved', 'dismissed', 'accepted_risk', 'under_investigation'];
        $data = $request->validate([
            'action' => ['required', Rule::in($actions)],
            'reason' => 'required_if:action,resolved,dismissed,accepted_risk|nullable|string|max:500',
        ]);
        $updated = DB::transaction(function () use ($scope, $issue, $data, $request): Issue {
            Repository::query()->lockForUpdate()->findOrFail($scope->id);
            $record = $scope->issues()->whereHas('latestVisibleObservation')->lockForUpdate()->findOrFail($issue);
            $isAcknowledgement = $data['action'] === 'acknowledge';
            if (($isAcknowledgement && $record->acknowledged) || (! $isAcknowledgement && $record->status === $data['action'] && $record->dashboard_status === $data['action'])) {
                return $record;
            }
            $record->update($isAcknowledgement ? ['acknowledged' => true] : [
                'status' => $data['action'], 'dashboard_status' => $data['action'],
                'resolved_sha' => null,
            ]);
            DB::table('issue_events')->insert([
                'issue_id' => $record->id, 'user_id' => $request->user()->id,
                'action' => $data['action'], 'reason' => ReviewText::clean($data['reason'] ?? '', 500) ?: null,
                'created_at' => now(),
            ]);

            return $record;
        }, 3);

        return response()->json($this->issuePayload($updated));
    }

    public function showIssue(Request $request, int $organization, int $repository, int $issue): JsonResponse
    {
        $repo = Access::repository($request->user(), $organization, $repository);
        $record = $repo->issues()->whereHas('latestVisibleObservation')->findOrFail($issue);
        $observations = $record->observations()->whereHas('run', fn ($run) => $run->where('dashboard_visible', true))
            ->with('run.mergeRequest')->latest('id')->limit(100)->get()->map(fn ($observation) => [
                'run_id' => $observation->review_run_id, 'commit' => $observation->run->head_sha,
                'merge_request' => $observation->run->mergeRequest?->iid, 'verified' => $observation->run->verified,
                'finding' => $observation->finding, 'classification' => $observation->classification, 'at' => $observation->created_at,
            ]);
        $events = DB::table('issue_events')->where('issue_id', $issue)->where(function ($query): void {
            $query->whereNull('review_run_id')->orWhereIn('review_run_id', DB::table('review_runs')->where('dashboard_visible', true)->select('id'));
        })->orderByDesc('id')->limit(100)->get(['action', 'reason', 'review_run_id', 'commit_sha', 'created_at']);
        $notes = $repo->gitlab ? GitLabNote::query()->whereIn('gitlab_merge_request_id', $repo->gitlab->mergeRequests()->select('id'))
            ->join('gitlab_merge_requests', 'gitlab_merge_requests.id', '=', 'gitlab_notes.gitlab_merge_request_id')
            ->where('issue_id', $issue)->where('codeadvisor', false)->latest('gitlab_notes.id')->limit(100)
            ->get(['gitlab_notes.*', 'gitlab_merge_requests.iid as merge_request']) : [];

        return response()->json($this->issuePayload($record) + compact('observations', 'events', 'notes'));
    }

    private function issuePayload(Issue $issue): array
    {
        $observation = $issue->latestVisibleObservation;

        return [
            'id' => $issue->id, 'status' => $issue->dashboard_status, 'acknowledged' => $issue->acknowledged,
            'finding' => $observation->finding,
            'last_seen_commit' => $observation->run->head_sha,
            'last_seen_at' => $observation->created_at,
        ];
    }

}
