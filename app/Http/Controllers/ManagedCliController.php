<?php

namespace App\Http\Controllers;

use App\Models\CliToken;
use App\Models\Repository;
use App\Reviews\IssueTracker;
use App\Reviews\ProviderRegistry;
use App\Reviews\ReviewPolicy;
use App\Reviews\RepositoryMemory;
use App\Workspace\Access;
use CodeAdvisor\Review\ContextBuilder;
use CodeAdvisor\Review\ReviewEngine;
use CodeAdvisor\Review\ReviewIndex;
use CodeAdvisor\Review\ReviewText;
use CodeAdvisor\Review\SecretScanner;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use RuntimeException;

final class ManagedCliController
{
    public function tokens(Request $request, int $organization, int $repository): JsonResponse
    {
        return response()->json($this->ownedTokens($request, $organization, $repository)->latest()->get());
    }

    public function createToken(Request $request, int $organization, int $repository): JsonResponse
    {
        $repo = Access::repository($request->user(), $organization, $repository, 'reviewer');
        abort_unless(ReviewPolicy::effective($repo)['values']['cli_allowed'], 403);
        $input = $request->validate(['name' => 'required|string|max:100']);
        $plain = 'ca_'.Str::random(48);
        $token = CliToken::query()->create([
            'repository_id' => $repo->id, 'user_id' => $request->user()->id,
            'name' => $input['name'], 'hash' => hash('sha256', $plain),
        ]);

        return response()->json(['credential' => $token, 'token' => $plain], 201, ['Cache-Control' => 'no-store']);
    }

    public function revokeToken(Request $request, int $organization, int $repository, string $token): Response
    {
        abort_unless($this->ownedTokens($request, $organization, $repository)->whereKey($token)->delete() === 1, 404);

        return response()->noContent();
    }

    public function binding(Request $request, int $repository): JsonResponse
    {
        [$token, $policy] = $this->authorize($request, $repository);
        $repo = $token->repository;

        return response()->json([
            'id' => $repo->id, 'name' => $repo->name, 'target' => $repo->target,
            'policy' => $policy, 'context_budget' => ReviewPolicy::contextBudget($policy['review_depth']),
            'ai_available' => app(ProviderRegistry::class)->isAvailable($repo->organization, $policy),
        ], headers: ['Cache-Control' => 'no-store']);
    }

    public function history(Request $request, int $repository): JsonResponse
    {
        [$token, $policy] = $this->authorize($request, $repository);
        $history = $policy['cli'] && $policy['include_history'] ? (new RepositoryMemory())->entries($token->repository, cli: true) : [];

        return response()->json($history, headers: ['Cache-Control' => 'no-store']);
    }

    public function ai(Request $request, int $repository, ProviderRegistry $providers): JsonResponse
    {
        [$token, $policy] = $this->authorize($request, $repository);
        abort_if(strlen($request->getContent()) > 65536, 413);
        $reviewer = $providers->reviewer($token->repository->organization, $policy);
        abort_unless($reviewer, 409, 'No permitted AI provider is configured in Workspace settings.');
        // Preserve the whitespace and line offsets of Git excerpts.
        $input = json_decode($request->getContent(), true);
        abort_unless(is_array($input), 422);
        $context = Validator::make($input, [
            'review_pass' => 'sometimes|required|in:discover,verify',
            'verify_by_number' => 'sometimes|boolean|prohibited_unless:review_pass,verify',
            'can_request_context' => 'sometimes|boolean',
            'unavailable_context' => 'sometimes|required|string|max:200',
            'evidence_notes' => 'sometimes|array|list|max:4', 'evidence_notes.*' => 'array:path,line,evidence,note,snapshot',
            'evidence_notes.*.path' => 'required|string|max:500', 'evidence_notes.*.line' => 'required|integer|between:1,2147483647',
            'evidence_notes.*.evidence' => 'required|string|max:200', 'evidence_notes.*.note' => 'required|string|max:200',
            'evidence_notes.*.snapshot' => 'sometimes|required|in:head,base',
            'changed' => 'required|array|list|max:100', 'changed.*' => 'array:path,diff',
            'changed.*.path' => 'required|string|max:500', 'changed.*.diff' => 'required|string|max:25000',
            'references' => 'present|array|list|max:40', 'references.*' => 'array:path,text,start_line,snapshot',
            'references.*.path' => 'required|string|max:500', 'references.*.text' => 'required|string|max:25000',
            'references.*.start_line' => 'required|integer|min:1', 'references.*.snapshot' => 'sometimes|required|in:head,base',
            'file_count' => 'required|integer|min:0',
            'candidates' => 'required_if:review_pass,verify|prohibited_unless:review_pass,verify|array|list|max:40',
            'candidates.*' => 'array:path,line,evidence,title,description,severity',
            'candidates.*.path' => 'required|string|max:500', 'candidates.*.line' => 'required|integer|between:1,2147483647',
            'candidates.*.evidence' => 'required|string|max:200', 'candidates.*.title' => 'required|string|max:160',
            'candidates.*.description' => 'required|string|max:1400', 'candidates.*.severity' => 'required|in:low,medium,high,critical',
        ])->validate();
        if (isset($context['unavailable_context'])) {
            $context['unavailable_context'] = ReviewText::clean($context['unavailable_context'], 200);
        }
        foreach (['changed' => 'diff', 'references' => 'text'] as $group => $field) {
            foreach ($context[$group] as &$entry) {
                abort_unless(ContextBuilder::usablePath($entry['path']) && ! str_contains($entry[$field], 'PRIVATE KEY-----'), 422);
                $entry[$field] = SecretScanner::redact($entry[$field]);
            }
            unset($entry);
        }
        if (isset($context['candidates'])) {
            foreach ($context['candidates'] as &$candidate) {
                abort_unless(ContextBuilder::usablePath($candidate['path']), 422);
                foreach (['evidence' => 200, 'title' => 160, 'description' => 1400] as $field => $bytes) {
                    $candidate[$field] = ReviewText::clean($candidate[$field], $bytes);
                }
            }
            unset($candidate);
        }
        if (isset($context['evidence_notes'])) {
            foreach ($context['evidence_notes'] as &$note) {
                abort_unless(ContextBuilder::usablePath($note['path']), 422);
                $note['evidence'] = ReviewText::clean($note['evidence'], 200);
                $note['note'] = ReviewText::clean($note['note'], 200);
            }
            unset($note);
        }
        $limit = ReviewPolicy::contextBudget($policy['review_depth']) - ReviewEngine::PROMPT_OVERHEAD;
        $context['history'] = [];
        $context['review_rules'] = ReviewText::clean($policy['review_rules'], min(2000, (int) ($limit * .08)));
        $remaining = $limit - ContextBuilder::bytes($context);
        abort_if($remaining < 0, 422, 'Review context exceeds the current policy budget.');
        if ($policy['include_history']) {
            $paths = [...array_column($context['changed'], 'path'), ...array_column($context['references'], 'path')];
            $history = (new RepositoryMemory())->entries($token->repository, paths: $paths);
            $context['history'] = ContextBuilder::history($history, ReviewIndex::query($context['changed'], $context['candidates'] ?? []), array_fill_keys($paths, true), $remaining);
        }
        try {
            $review = $reviewer->review($context);
        } catch (RuntimeException $exception) {
            abort(502, $exception->getMessage());
        }
        $this->authorize($request, $repository);

        return response()->json($review, headers: ['Cache-Control' => 'no-store']);
    }

    public function result(Request $request, int $repository, string $run): JsonResponse
    {
        [$token, $policy] = $this->authorize($request, $repository);
        abort_unless($policy['cli'], 404);
        $result = $token->repository->runs()->where('cli_visible', true)->findOrFail($run);

        return response()->json($result, headers: ['Cache-Control' => 'no-store']);
    }

    public function sync(Request $request, int $repository): JsonResponse
    {
        [$token, $policy] = $this->authorize($request, $repository);
        abort_unless($policy['dashboard'], 403, 'Dashboard delivery is disabled.');
        abort_if(strlen($request->getContent()) > 524288, 413);
        $input = $request->validate([
            'client_run_id' => 'required|uuid', 'snapshot' => 'required|in:commit,worktree',
            'result' => 'required|array:base,head,stages,summary,context,errors,findings,model,usage,versions',
            'result.base' => ['required', 'regex:/\A(?:[a-f0-9]{40}|[a-f0-9]{64})\z/'],
            'result.head' => ['required', 'regex:/\A(?:[a-f0-9]{40}|[a-f0-9]{64})\z/'],
            'result.stages' => 'required|array:ai,security',
            'result.stages.ai' => 'required|in:completed,partial,skipped,unavailable,failed',
            'result.stages.security' => 'required|in:completed,partial,skipped,unavailable,failed',
            'result.summary' => 'nullable|string|max:1800', 'result.model' => 'nullable|string|max:150',
            'result.context' => 'required|array:files,changed,references,omitted,indexed,index_omitted,cache_hits,input_bytes,budget,tokens_upper_bound,retrieval_ms,history_count,scanners,scanner_status,changed_sent,truncated,changed_reviewed,change_batches,reviewed_batches,concluded_batches,ai_requests,verification_requests,verification_pending,context_followups,context_pending',
            'result.context.files' => 'required|integer|min:0', 'result.context.changed' => 'required|integer|min:0',
            'result.context.omitted' => 'required|integer|min:0', 'result.context.references' => 'present|array|list|max:100',
            'result.context.references.*' => 'required|string|max:500',
            'result.context.scanners' => 'sometimes|array|list|max:10', 'result.context.scanners.*' => 'string|max:50',
            'result.context.scanner_status' => 'sometimes|array|max:10',
            'result.context.scanner_status.*' => 'array:status,findings,scanned,error',
            'result.context.scanner_status.*.status' => 'required|in:completed,partial,unavailable,failed,timed_out,skipped',
            'result.context.scanner_status.*.findings' => 'sometimes|integer|min:0',
            'result.context.scanner_status.*.scanned' => 'sometimes|integer|min:0',
            'result.context.scanner_status.*.error' => 'sometimes|nullable|string|max:300',
            ...array_fill_keys(array_map(fn ($key) => 'result.context.'.$key, [
                'indexed', 'index_omitted', 'cache_hits', 'input_bytes', 'budget', 'tokens_upper_bound', 'retrieval_ms', 'history_count', 'changed_sent', 'truncated',
                'changed_reviewed', 'change_batches', 'reviewed_batches', 'concluded_batches', 'ai_requests', 'verification_requests', 'verification_pending', 'context_followups', 'context_pending',
            ]), 'sometimes|integer|min:0'),
            'result.errors' => 'present|array:ai,security',
            'result.errors.ai' => 'sometimes|required|string|max:'.ReviewEngine::MAX_AI_ERROR_BYTES,
            'result.errors.security' => 'sometimes|required|string|max:350',
            'result.usage' => 'nullable|array:input_tokens,output_tokens,cost_usd,latency_ms',
            'result.usage.*' => 'numeric|min:0',
            'result.versions' => 'sometimes|array:engine,index,policy', 'result.versions.*' => 'string|max:80',
            'result.findings' => 'present|array|list|max:250',
            'result.findings.*' => 'array:source,rule,severity,path,line,title,description,evidence',
            'result.findings.*.source' => 'required|in:ai,security',
            'result.findings.*.rule' => 'required|string|max:100',
            'result.findings.*.severity' => 'required|in:low,medium,high,critical',
            'result.findings.*.path' => ['required', 'string', 'max:500', function ($attribute, $value, $fail): void {
                if (is_string($value) && ! ContextBuilder::usablePath($value)) {
                    $fail('Include a safe repository-relative path.');
                }
            }],
            'result.findings.*.line' => 'required|integer|between:1,2147483647',
            'result.findings.*.title' => 'required|string|max:160',
            'result.findings.*.description' => 'required|string|max:1400',
            'result.findings.*.evidence' => 'required|string|max:200',
        ]);
        $result = $input['result'];
        $result['summary'] = ReviewText::clean($result['summary'] ?? '', 1800);
        foreach ($result['errors'] as $stage => $error) {
            $result['errors'][$stage] = ReviewText::clean($error, $stage === 'ai' ? ReviewEngine::MAX_AI_ERROR_BYTES : 350);
        }
        $result['context']['references'] = array_values(array_filter($result['context']['references'], ContextBuilder::usablePath(...)));
        foreach (['model', 'versions'] as $field) {
            if (isset($result[$field])) {
                $result[$field] = is_array($result[$field]) ? array_map(fn ($text) => ReviewText::clean($text, 80), $result[$field]) : ReviewText::clean($result[$field], 150);
            }
        }
        if (isset($result['context']['scanners'])) {
            $result['context']['scanners'] = array_map(fn ($name) => ReviewText::clean($name, 50), $result['context']['scanners']);
        }
        foreach ($result['context']['scanner_status'] ?? [] as $name => $status) {
            $result['context']['scanner_status'][$name]['error'] = isset($status['error'])
                ? ReviewText::clean($status['error'], 300) : null;
        }
        foreach ($result['findings'] as &$finding) {
            foreach (['rule' => 100, 'title' => 160, 'description' => 1400, 'evidence' => 200] as $field => $limit) {
                $finding[$field] = ReviewText::clean($finding[$field], $limit);
            }
            $finding['line'] = (int) $finding['line'];
        }
        unset($finding);

        return DB::transaction(function () use ($request, $repository, $token, $input, $result): JsonResponse {
            $repo = Repository::query()->lockForUpdate()->findOrFail($repository);
            [, $policy] = $this->authorize($request, $repository);
            abort_unless($policy['dashboard'], 403, 'Dashboard delivery is disabled.');
            $key = hash('sha256', 'cli:'.$token->user_id.':'.$input['client_run_id']);
            $digest = hash('sha256', json_encode([$input['snapshot'], $result], JSON_THROW_ON_ERROR));
            $existing = $repo->runs()->where('trigger_key', $key)->first();
            if ($existing) {
                abort_unless(hash_equals($existing->input['digest'], $digest), 409, 'That CLI run ID already belongs to another result.');

                return response()->json(['id' => $existing->id, 'verified' => false]);
            }
            $stages = $result['stages'];
            $hasResults = array_intersect($stages, ['completed', 'partial']) !== [];
            $hasErrors = array_intersect($stages, ['failed', 'partial', 'unavailable']) !== [];
            $run = $repo->runs()->create([
                'requested_by' => $token->user_id, 'status' => $hasResults ? ($hasErrors ? 'partial' : 'completed') : 'failed',
                'source_path' => '', 'base_sha' => $result['base'], 'head_sha' => $result['head'],
                'trigger' => 'cli', 'trigger_key' => $key, 'snapshot' => $input['snapshot'], 'verified' => false,
                'input' => ['digest' => $digest], 'policy' => $policy, 'dashboard_visible' => true, 'cli_visible' => $policy['cli'],
            ]);
            $result['findings'] = (new IssueTracker())->record($repo, $run, $result);
            $run->update(['result' => $result]);

            return response()->json(['id' => $run->id, 'verified' => false], 201);
        }, 3);
    }

    private function ownedTokens(Request $request, int $organization, int $repository): Builder
    {
        $repo = Access::repository($request->user(), $organization, $repository, 'reviewer');

        return CliToken::query()->where('repository_id', $repo->id)->where('user_id', $request->user()->id);
    }

    private function authorize(Request $request, int $repository): array
    {
        $plain = $request->bearerToken();
        abort_unless(is_string($plain) && preg_match('/\Aca_[a-zA-Z0-9]{48}\z/', $plain), 401);
        $token = CliToken::query()->with('repository.organization', 'repository.team')->where('hash', hash('sha256', $plain))->first();
        abort_unless($token, 401);
        abort_unless($token->repository_id === $repository, 404);
        $repo = $token->repository;
        abort_unless(Access::allows($token->user_id, $repo->organization, 'reviewer', $repo->team_id, $repo->id), 403);
        $policy = ReviewPolicy::effective($repo)['values'];
        abort_unless($policy['cli_allowed'], 403, 'Managed CLI reviews are disabled.');

        return [$token, $policy];
    }
}
