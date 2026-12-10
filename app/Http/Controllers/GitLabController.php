<?php

namespace App\Http\Controllers;

use App\GitLab\GitLabClient;
use App\GitLab\GitLabOrigin;
use App\GitLab\GitLabOriginException;
use App\GitLab\ProcessGitLabEvent;
use App\GitLab\SyncGitLab;
use App\Models\GitLabConnection;
use App\Models\GitLabEvent;
use App\Workspace\Access;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;

final class GitLabController
{
    public function connect(Request $request, int $organization, int $repository): JsonResponse
    {
        $repo = Access::repository($request->user(), $organization, $repository, 'admin');
        $input = $request->validate([
            'origin' => 'required|string|max:240', 'project_id' => 'required|integer|min:1',
            'read_token' => 'required|string|max:300|not_regex:/[\x00-\x20\x7f]/',
            'write_token' => 'nullable|string|max:300|not_regex:/[\x00-\x20\x7f]/',
        ]);
        $origin = GitLabOrigin::parse($input['origin'])
            ?? throw ValidationException::withMessages(['origin' => 'Enter a GitLab hostname or HTTPS origin without a project path.']);
        $projectId = (int) $input['project_id'];
        $binding = $this->availableBinding($organization, $repo->id, $origin, $projectId);
        $secret = Str::random(48);
        $attributes = [
            'origin' => $origin->url, 'project_id' => $projectId, 'organization_id' => $organization,
            'read_token' => $input['read_token'], 'write_token' => $input['write_token'] ?? null,
            'active' => true, 'webhook_hash' => hash('sha256', $secret),
        ];
        $client = new GitLabClient($binding->fill($attributes));
        try {
            $project = $client->get($client->project());
            $path = $project['path_with_namespace'] ?? '';
            $branch = $project['default_branch'] ?? '';
            if ((int) ($project['id'] ?? 0) !== (int) $binding->project_id || ! is_string($path) || strlen($path) > 500
                || ! preg_match('~^[A-Za-z0-9_][\w.-]*(?:/[A-Za-z0-9_][\w.-]*)+$~D', $path)
                || ! is_string($branch) || $branch === '' || strlen($branch) > 200 || preg_match('/[\x00-\x20\x7f]/', $branch)) {
                throw new RuntimeException('GitLab did not supply a supported project path and default branch.');
            }
            $writer = $binding->write_token ? $client->identity() : null;
            if ($writer === 0) {
                throw new RuntimeException('GitLab did not identify the comment credential.');
            }
        } catch (GitLabOriginException $error) {
            throw ValidationException::withMessages(['origin' => $error->getMessage()]);
        } catch (RuntimeException $error) {
            throw ValidationException::withMessages(['project_id' => $error->getMessage()]);
        }
        $binding = DB::transaction(function () use ($request, $organization, $repository, $origin, $projectId, $attributes, $path, $branch, $writer): GitLabConnection {
            // Serialize binding changes within the tenant, including older, noncanonical origin strings.
            DB::table('organizations')->where('id', $organization)->lockForUpdate()->first();
            $repo = Access::repository($request->user(), $organization, $repository, 'admin');
            $binding = $this->availableBinding($organization, $repo->id, $origin, $projectId);
            $binding->fill($attributes + ['project_path' => $path, 'default_branch' => $branch, 'writer_id' => $writer])->save();

            return $binding;
        }, 3);
        Bus::dispatch(new SyncGitLab($binding->id));

        return response()->json([
            'connection' => $binding, 'webhook_path' => '/api/gitlab/webhooks/'.$binding->id, 'webhook_secret' => $secret,
        ], 201);
    }

    private function availableBinding(int $organization, int $repository, GitLabOrigin $origin, int $projectId): GitLabConnection
    {
        $binding = GitLabConnection::query()->firstOrNew(['repository_id' => $repository]);
        if ($binding->exists && (GitLabOrigin::parse($binding->origin)?->url !== $origin->url || (int) $binding->project_id !== $projectId)) {
            throw ValidationException::withMessages(['project_id' => 'Use a new repository to bind a different GitLab project.']);
        }
        $duplicate = GitLabConnection::query()->where('organization_id', $organization)->where('project_id', $projectId)
            ->where('repository_id', '!=', $repository)->pluck('origin')
            ->contains(fn (string $stored) => GitLabOrigin::parse($stored)?->url === $origin->url);
        if ($duplicate) {
            throw ValidationException::withMessages(['project_id' => 'This GitLab project is already connected in this organization.']);
        }

        return $binding;
    }

    public function disconnect(Request $request, int $organization, int $repository): JsonResponse
    {
        $binding = Access::repository($request->user(), $organization, $repository, 'admin')->gitlab()->firstOrFail();
        $binding->update(['active' => false, 'read_token' => null, 'write_token' => null, 'webhook_hash' => null]);

        return response()->json(['connection' => $binding]);
    }

    public function webhook(Request $request, string $binding): JsonResponse
    {
        $connection = GitLabConnection::query()->where('active', true)->findOrFail($binding);
        $secret = $request->header('X-Gitlab-Token');
        abort_unless($connection->webhook_hash && is_string($secret) && strlen($secret) <= 300
            && hash_equals($connection->webhook_hash, hash('sha256', $secret)), 404);
        abort_if(strlen($request->getContent()) > 524288, 413);
        abort_unless((int) $request->input('project.id') === $connection->project_id, 404);
        $attributes = $request->input('object_attributes', []);
        $kind = $request->input('object_kind');
        $input = match ($kind) {
            'merge_request' => [
                'iid' => (int) ($attributes['iid'] ?? 0), 'action' => $attributes['action'] ?? '',
                'head' => $attributes['last_commit']['id'] ?? null,
            ],
            'note' => [
                'iid' => ($attributes['noteable_type'] ?? '') === 'MergeRequest' ? (int) $request->input('merge_request.iid') : 0,
                'actor' => (int) ($attributes['author_id'] ?? $request->input('user.id')),
                'note' => (int) ($attributes['id'] ?? 0),
                'command' => preg_match('/^\s*@codeadvisor\s+(review|scan)\s*$/iD', (string) ($attributes['note'] ?? ''), $command) ? strtolower($command[1]) : null,
            ],
            default => ['iid' => 0],
        };
        if ($input['iid'] < 1) {
            return response()->json(['accepted' => true], 202);
        }
        $key = $request->header('Idempotency-Key') ?? $request->header('X-Gitlab-Event-UUID') ?? $request->getContent();
        DB::transaction(function () use ($connection, $input, $kind, $key): void {
            $event = GitLabEvent::query()->firstOrCreate([
                'gitlab_connection_id' => $connection->id, 'event_key' => hash('sha256', $key),
            ], ['input' => $input + ['kind' => $kind]]);
            if ($event->wasRecentlyCreated) {
                Bus::dispatch(new ProcessGitLabEvent($event->id));
            }
        }, 3);

        return response()->json(['accepted' => true], 202);
    }

    public function mergeRequests(Request $request, int $organization, int $repository): JsonResponse
    {
        $repo = Access::repository($request->user(), $organization, $repository);
        $binding = $repo->gitlab()->firstOrFail();
        $filters = $request->validate(['state' => 'sometimes|in:opened,closed,merged', 'iid' => 'sometimes|integer|min:1', 'page' => 'sometimes|integer|min:1']);
        $mrs = $binding->mergeRequests()->when(isset($filters['state']), fn ($query) => $query->where('state', $filters['state']))
            ->when(isset($filters['iid']), fn ($query) => $query->where('iid', $filters['iid']))->orderByDesc('iid')->simplePaginate(30);

        return response()->json($mrs);
    }

    public function mergeRequest(Request $request, int $organization, int $repository, int $iid): JsonResponse
    {
        $repo = Access::repository($request->user(), $organization, $repository);
        $binding = $repo->gitlab()->firstOrFail();
        $mr = $binding->mergeRequests()->where('iid', $iid)->firstOrFail();
        $runs = $mr->runs()->where('dashboard_visible', true)->latest('id')->get();
        $findings = $runs->flatMap(fn ($run) => $run->result['findings'] ?? []);

        return response()->json([
            'merge_request' => $mr,
            'url' => $binding->origin.'/'.$binding->project_path.'/-/merge_requests/'.$iid,
            'runs' => $runs,
            'notes' => $mr->notes()->where('codeadvisor', false)->orderBy('remote_id')->get(),
            'metrics' => ['total' => $findings->unique('issue_id')->count()] + collect(['new', 'known', 'resolved', 'reintroduced'])
                ->mapWithKeys(fn ($classification) => [$classification => $findings->where('classification', $classification)->unique('issue_id')->count()])->all(),
        ]);
    }

}
