<?php

namespace App\Http\Controllers;

use App\Models\GitLabNote;
use App\Models\Repository;
use App\Reviews\IssueTracker;
use App\Reviews\ReviewPolicy;
use App\Workspace\Access;
use CodeAdvisor\Review\ReviewText;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class DiscussionController
{
    public function update(Request $request, int $organization, int $repository, int $iid, int $note): JsonResponse
    {
        $repo = Access::repository($request->user(), $organization, $repository, 'reviewer');
        $mr = $repo->gitlab()->firstOrFail()->mergeRequests()->where('iid', $iid)->firstOrFail();
        $input = $request->validate([
            'decision' => 'sometimes|nullable|string|max:2000', 'issue_id' => 'sometimes|nullable|integer|min:1',
            'promote' => 'sometimes|boolean', 'title' => 'required_if:promote,true|string|max:160',
            'severity' => 'required_if:promote,true|in:low,medium,high,critical',
        ]);
        $record = DB::transaction(function () use ($request, $repo, $mr, $note, $input): GitLabNote {
            $repository = Repository::query()->lockForUpdate()->findOrFail($repo->id);
            $record = $mr->notes()->where('codeadvisor', false)->lockForUpdate()->findOrFail($note);
            if (array_key_exists('decision', $input)) {
                $record->decision = ReviewText::clean($input['decision'], 2000) ?: null;
                $record->decision_by = $record->decision ? $request->user()->id : null;
            }
            if (array_key_exists('issue_id', $input)) {
                $record->issue_id = $input['issue_id'] ? $repository->issues()->whereHas('latestVisibleObservation')->findOrFail($input['issue_id'])->id : null;
            }
            if (($input['promote'] ?? false) && ! $record->issue_id) {
                $policy = ReviewPolicy::effective($repository)['values'];
                abort_unless($policy['dashboard'] && $mr->refs, 409, 'The merge request needs a pinned snapshot and dashboard delivery.');
                $position = $record->position;
                $head = ReviewText::sha($position['head_sha'] ?? null) ? $position['head_sha'] : $mr->refs['head_sha'];
                $base = ReviewText::sha($position['base_sha'] ?? null) ? $position['base_sha'] : $mr->refs['base_sha'];
                $run = $repository->runs()->create([
                    'requested_by' => $request->user()->id, 'gitlab_merge_request_id' => $mr->id, 'trigger' => 'human',
                    'source_path' => '', 'base_sha' => $base, 'head_sha' => $head, 'status' => 'completed',
                    'input' => ['note' => $record->id], 'policy' => $policy, 'dashboard_visible' => true, 'cli_visible' => $policy['cli'],
                ]);
                $result = [
                    'base' => $base, 'head' => $head, 'summary' => 'Human GitLab finding', 'errors' => [],
                    'stages' => ['ai' => 'skipped', 'security' => 'skipped'],
                    'context' => ['files' => 0, 'changed' => 0, 'references' => [], 'omitted' => 0],
                    'findings' => [[
                        'path' => $position['new_path'] ?? $position['old_path'] ?? '(discussion)',
                        'line' => $position['new_line'] ?? $position['old_line'] ?? 1,
                        'title' => ReviewText::clean($input['title'], 160), 'severity' => $input['severity'],
                        'source' => 'human', 'rule' => 'gitlab-discussion', 'description' => ReviewText::clean($record->body, 1400),
                        'evidence' => ReviewText::clean($record->body, 200),
                    ]],
                ];
                $result['findings'] = (new IssueTracker())->record($repository, $run, $result);
                $record->issue_id = $result['findings'][0]['issue_id'];
                $run->update(['result' => $result]);
            }
            $record->save();

            return $record;
        }, 3);

        return response()->json($record);
    }
}
