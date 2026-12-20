<?php

namespace App\Http\Controllers;

use App\Workspace\RepositoryGateway;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

final class ApiV1Controller
{
    public function __construct(private readonly RepositoryGateway $gateway) {}

    public function repositories(Request $request): JsonResponse
    {
        return response()->json(['repositories' => $this->gateway->repositories($request->user())]);
    }

    public function repository(Request $request, int $repository): JsonResponse
    {
        return response()->json($this->gateway->getRepository($request->user(), $repository));
    }

    public function files(Request $request, int $repository): JsonResponse
    {
        return response()->json($this->gateway->listFiles($request->user(), $repository, $request->only(['ref', 'prefix', 'limit', 'offset'])));
    }

    public function file(Request $request, int $repository): JsonResponse
    {
        return response()->json($this->gateway->readFile($request->user(), $repository, $request->only(['path', 'ref', 'start_line', 'end_line'])));
    }

    public function diff(Request $request, int $repository): JsonResponse
    {
        return response()->json($this->gateway->getDiff($request->user(), $repository, $request->only(['base', 'head', 'merge_request_iid', 'max_files'])));
    }

    public function index(Request $request, int $repository): JsonResponse
    {
        return response()->json($this->gateway->indexStats($request->user(), $repository, $request->only(['ref'])));
    }

    public function symbols(Request $request, int $repository): JsonResponse
    {
        return response()->json($this->gateway->findSymbol($request->user(), $repository, $request->only(['symbol', 'ref', 'limit'])));
    }

    public function runs(Request $request, int $repository): JsonResponse
    {
        return response()->json($this->gateway->listRuns($request->user(), $repository, $request->only(['limit', 'offset'])));
    }

    public function run(Request $request, int $repository, string $run): JsonResponse
    {
        return response()->json($this->gateway->getRun($request->user(), $repository, $run));
    }

    public function priorFindings(Request $request, int $repository, string $run): JsonResponse
    {
        return response()->json(['findings' => $this->gateway->priorFindings($request->user(), $repository, $run)]);
    }

    public function startRun(Request $request, int $repository): JsonResponse
    {
        $this->requireWrite($request);
        return response()->json($this->gateway->startRun($request->user(), $repository, $request->only(['ai', 'security', 'head'])), 202);
    }

    public function issues(Request $request, int $repository): JsonResponse
    {
        return response()->json($this->gateway->listIssues($request->user(), $repository, $request->only(['status', 'limit', 'offset'])));
    }

    public function issue(Request $request, int $repository, int $issue): JsonResponse
    {
        return response()->json($this->gateway->getIssue($request->user(), $repository, $issue));
    }

    public function updateIssue(Request $request, int $repository, int $issue): JsonResponse
    {
        $this->requireWrite($request);
        return response()->json($this->gateway->updateIssue($request->user(), $repository, $issue, $request->only(['action', 'reason'])));
    }

    public function mergeRequests(Request $request, int $repository): JsonResponse
    {
        return response()->json($this->gateway->listMergeRequests($request->user(), $repository, $request->only(['state', 'limit', 'offset'])));
    }

    public function mergeRequest(Request $request, int $repository, int $iid): JsonResponse
    {
        return response()->json($this->gateway->getMergeRequest($request->user(), $repository, $iid));
    }

    public function comment(Request $request, int $repository, int $iid): Response|JsonResponse
    {
        $this->requireWrite($request);
        return response()->json($this->gateway->postMergeRequestComment($request->user(), $repository, $iid, $request->only(['body'])), 201);
    }

    private function requireWrite(Request $request): void
    {
        abort_unless($request->user()->tokenCan('write'), 403, 'This API key has read-only access.');
    }
}
