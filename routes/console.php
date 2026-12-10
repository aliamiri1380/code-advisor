<?php

use App\GitLab\PublishReview;
use App\GitLab\SyncGitLab;
use App\Models\GitLabConnection;
use App\Models\Repository;
use App\Models\ReviewRun;
use CodeAdvisor\Review\GitRepository;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Schedule;

Artisan::command('codeadvisor:attach {repository} {path}', function (): int {
    $repository = Repository::query()->find($this->argument('repository'));
    if (! $repository) {
        $this->error('No repository found with that ID.');

        return 1;
    }

    try {
        $git = new GitRepository($this->argument('path'));
        $git->commit('HEAD');
        $git->commit($repository->target);
    } catch (RuntimeException $exception) {
        $this->error($exception->getMessage());

        return 1;
    }
    $repository->forceFill(['source_path' => $git->directory])->save();
    $this->info('Git source attached to repository #'.$repository->id.'.');

    return 0;
})->purpose('Attach an operator-approved local clone or mirror to a CodeAdvisor repository');

Artisan::command('codeadvisor:sync-gitlab {binding?}', function (): void {
    GitLabConnection::query()->where('active', true)->when($this->argument('binding'), fn ($query, $id) => $query->whereKey($id))
        ->eachById(fn (GitLabConnection $binding) => Bus::dispatch(new SyncGitLab($binding->id)));
})->purpose('Queue GitLab merge request and discussion synchronization');

Artisan::command('codeadvisor:publish-pending', function (): void {
    ReviewRun::query()->where('gitlab_status', 'pending')->where('updated_at', '<', now()->subMinutes(5))
        ->eachById(fn (ReviewRun $run) => Bus::dispatch(new PublishReview($run->id)));
})->purpose('Recover pending GitLab publications');

Schedule::command('codeadvisor:sync-gitlab')->everyFifteenMinutes();
Schedule::command('codeadvisor:publish-pending')->everyFiveMinutes();
