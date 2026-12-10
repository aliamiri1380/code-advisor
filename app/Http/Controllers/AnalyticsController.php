<?php

namespace App\Http\Controllers;

use App\Models\Issue;
use App\Workspace\Access;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class AnalyticsController
{
    public function show(Request $request, int $organization, ?int $repository = null): JsonResponse
    {
        $input = $request->validate([
            'days' => 'sometimes|integer|between:1,365', 'team' => 'sometimes|integer|min:1',
            'source' => 'sometimes|in:ai,security,human', 'status' => 'sometimes|in:open,resolved,reintroduced,dismissed,accepted_risk,under_investigation',
        ]);
        $org = Access::organization($request->user(), $organization);
        $repositories = Access::repositories($request->user(), $org);
        if ($repository !== null) {
            $repositories->whereKey(Access::repository($request->user(), $organization, $repository)->id);
        }
        if (isset($input['team'])) {
            $repositories->where('team_id', Access::team($request->user(), $organization, (int) $input['team'])->id);
        }
        $days = (int) ($input['days'] ?? 30);
        $start = now()->startOfDay()->subDays($days - 1);
        $runs = DB::table('review_runs')->whereIn('repository_id', $repositories->select('id')->getQuery())
            ->where('dashboard_visible', true)->where('created_at', '>=', $start);
        $counts = array_fill_keys(['total', 'unresolved', 'resolved', 'dismissed', 'accepted_risk', 'new', 'known', 'reintroduced', 'security'], 0);
        $bySource = array_fill_keys(['ai', 'security', 'human', 'multi_source'], 0);
        $bySeverity = array_fill_keys(['critical', 'high', 'medium', 'low'], 0);
        $byDay = [];
        $introductions = [];
        $issues = [];
        $seen = DB::table('issue_observations as observations')->joinSub(clone $runs, 'runs', 'runs.id', '=', 'observations.review_run_id')
            ->join('issues', fn ($join) => $join->on('issues.id', '=', 'observations.issue_id')->on('issues.repository_id', '=', 'runs.repository_id'))
            ->when(isset($input['status']), fn ($query) => $query->where('issues.dashboard_status', $input['status']))
            ->select(['issues.id', 'issues.dashboard_status', 'observations.finding', 'observations.classification', 'runs.created_at', 'runs.gitlab_merge_request_id']);
        $severityRank = array_flip(array_keys($bySeverity));
        foreach ($seen->cursor() as $row) {
            $finding = json_decode($row->finding, true, flags: JSON_THROW_ON_ERROR);
            $sources = $finding['sources'] ?? [$finding['source']];
            if (isset($input['source']) && ! in_array($input['source'], $sources, true)) {
                continue;
            }
            $id = $row->id;
            $issues[$id] ??= ['status' => $row->dashboard_status, 'severity' => $finding['severity'], 'sources' => [], 'classes' => []];
            $issues[$id]['sources'] += array_fill_keys($sources, true);
            $issues[$id]['classes'][$row->classification] = true;
            if ($severityRank[$finding['severity']] < $severityRank[$issues[$id]['severity']]) {
                $issues[$id]['severity'] = $finding['severity'];
            }
            $day = substr($row->created_at, 0, 10);
            $byDay[$day]['observed'][$id] = true;
            if (in_array($row->classification, ['new', 'resolved', 'reintroduced'], true)) {
                $byDay[$day][$row->classification][$id] = true;
            }
            if ($row->classification === 'new' && $row->gitlab_merge_request_id) {
                $introductions[$row->gitlab_merge_request_id][$id] = true;
            }
        }
        $events = DB::table('issue_events')->whereIn('issue_id', array_keys($issues))->whereNotNull('user_id')
            ->where('action', 'resolved')->where('created_at', '>=', $start);
        foreach ($events->cursor() as $event) {
            $byDay[substr($event->created_at, 0, 10)]['resolved'][$event->issue_id] = true;
        }
        foreach ($issues as $issue) {
            $counts['total']++;
            if (in_array($issue['status'], Issue::UNRESOLVED, true)) {
                $counts['unresolved']++;
            }
            if (in_array($issue['status'], ['resolved', 'dismissed', 'accepted_risk'], true)) {
                $counts[$issue['status']]++;
            }
            foreach (['new', 'known', 'reintroduced'] as $classification) {
                $counts[$classification] += (int) isset($issue['classes'][$classification]);
            }
            foreach ($issue['sources'] as $source => $present) {
                $bySource[$source]++;
            }
            $bySource['multi_source'] += (int) (count($issue['sources']) > 1);
            $counts['security'] += (int) isset($issue['sources']['security']);
            $bySeverity[$issue['severity']]++;
        }
        foreach ((clone $runs)->select(['created_at', 'result'])->cursor() as $row) {
            $day = substr($row->created_at, 0, 10);
            $stages = $row->result ? json_decode($row->result, true, flags: JSON_THROW_ON_ERROR)['stages'] : [];
            foreach ($stages as $stage => $status) {
                if ($status !== 'skipped') {
                    $byDay[$day][$stage.'_runs'][] = true;
                }
            }
        }
        ksort($byDay);
        $mrs = DB::table('gitlab_merge_requests as mrs')->join('gitlab_connections as connections', 'connections.id', '=', 'mrs.gitlab_connection_id')
            ->whereIn('mrs.id', array_keys($introductions))->get(['mrs.id', 'mrs.iid', 'mrs.title', 'connections.repository_id'])
            ->map(fn ($mr) => (array) $mr + ['issues' => count($introductions[$mr->id])]);

        return response()->json([
            'days' => $days, 'counts' => $counts, 'by_source' => $bySource, 'by_severity' => $bySeverity, 'introductions' => $mrs,
            'trend' => collect($byDay)->map(fn ($row, $date) => ['date' => $date] + array_map('count', $row))->values(),
            'repositories' => (clone $runs)->selectRaw('repository_id, count(*) as reviews')->groupBy('repository_id')->get(),
        ]);
    }
}
