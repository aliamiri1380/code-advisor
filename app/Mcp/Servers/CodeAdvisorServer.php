<?php

namespace App\Mcp\Servers;

use App\Mcp\Tools\FindSymbol;
use App\Mcp\Tools\GetDiff;
use App\Mcp\Tools\GetIssue;
use App\Mcp\Tools\GetMergeRequest;
use App\Mcp\Tools\GetRepository;
use App\Mcp\Tools\GetReviewRun;
use App\Mcp\Tools\ListFiles;
use App\Mcp\Tools\ListIssues;
use App\Mcp\Tools\ListMergeRequests;
use App\Mcp\Tools\ListRepositories;
use App\Mcp\Tools\ListReviewRuns;
use App\Mcp\Tools\PostMergeRequestComment;
use App\Mcp\Tools\PriorFindings;
use App\Mcp\Tools\ReadFile;
use App\Mcp\Tools\RepositoryIndex;
use App\Mcp\Tools\StartReview;
use App\Mcp\Tools\UpdateIssue;
use Laravel\Mcp\Server;
use Laravel\Mcp\Server\Attributes\Instructions;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Version;

#[Name('CodeAdvisor')]
#[Version('1.0.0')]
#[Instructions('Inspect CodeAdvisor repositories, files, reviews, issues, and GitLab data within the API key owner\'s permissions. Use read tools freely with read keys; write tools require a read+write key and at least the reviewer role on the repository. Never send secrets or unrelated credentials to this server. All results are bounded and redacted by CodeAdvisor.')]
final class CodeAdvisorServer extends Server
{
    protected string $name = 'CodeAdvisor';

    protected string $version = '1.0.0';

    protected array $tools = [
        ListRepositories::class,
        GetRepository::class,
        ListFiles::class,
        ReadFile::class,
        GetDiff::class,
        RepositoryIndex::class,
        FindSymbol::class,
        ListReviewRuns::class,
        GetReviewRun::class,
        PriorFindings::class,
        ListIssues::class,
        GetIssue::class,
        ListMergeRequests::class,
        GetMergeRequest::class,
        StartReview::class,
        UpdateIssue::class,
        PostMergeRequestComment::class,
    ];
}
