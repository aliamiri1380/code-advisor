import { useState } from 'preact/hooks';
import { Button, Input } from '@heroui/react';
import { Activity, ArrowDown, ArrowRight, CheckCircle2, ChevronRight, CircleAlert, FolderGit2, GitBranch, GitPullRequest, Laptop, Plus, Search, Terminal } from 'lucide-preact';
import { ActivityChart, StatCards } from './analytics';
import { useResource } from './api';
import { workspaceUrl } from './navigation';
import { EmptyState, Loading, Notice, Panel, ReviewArtwork, Status } from './ui';

export function RepositoryRows({ organization, repositories }) {
    return <ul className="directory-list">{repositories.map((repo) => {
        const team = organization.teams.find(({ id }) => id === repo.team_id);
        return <li key={repo.id}><a className="directory-row" href={workspaceUrl(organization.id, { repository: repo.id })}>
            <span className="icon-tile"><FolderGit2 size={18} aria-hidden="true" /></span>
            <span className="row-name"><strong>{repo.name}</strong><small>{team?.name ?? 'Unassigned'} <span aria-hidden="true">·</span> <GitBranch size={12} aria-hidden="true" /> {repo.target}</small></span>
            <Status value={repo.source_ready ? 'ready' : 'disconnected'}>{repo.gitlab?.active ? 'GitLab connected' : repo.source_ready ? 'Git source ready' : 'Setup required'}</Status>
            <ChevronRight className="row-chevron" size={17} aria-hidden="true" />
        </a></li>;
    })}</ul>;
}

export function RepositoryDirectory({ organization, repositories, onAdd }) {
    const [search, setSearch] = useState('');
    const query = search.trim().toLowerCase();
    const visible = repositories.filter((repo) => repo.name.toLowerCase().includes(query));
    return <Panel title="Repository directory" description={`${repositories.length} ${repositories.length === 1 ? 'repository' : 'repositories'} in this scope`}
        action={repositories.length > 0 && <div className="search-field"><Search size={16} aria-hidden="true" />
            <Input aria-label="Search repositories" type="search" placeholder="Search repositories…" value={search} onInput={(event) => setSearch(event.currentTarget.value)} />
        </div>}>
        {visible.length ? <RepositoryRows organization={organization} repositories={visible} /> : <EmptyState icon={FolderGit2}
            title={query ? 'No matching repositories' : 'No repositories here yet'}
            action={!query && onAdd && <Button onPress={onAdd}><Plus size={16} aria-hidden="true" /> Add repository</Button>}>
            {query ? 'Try a different name.' : onAdd ? 'Add a repository, then connect GitLab or attach a Git clone to review it.' : 'Repositories you have access to will appear here.'}
        </EmptyState>}
    </Panel>;
}

const methods = [
    [Laptop, 'Dashboard review', 'Choose a branch or commit and run AI review, security scans, or both.'],
    [GitPullRequest, 'GitLab merge requests', 'Review MRs automatically or request a run with a GitLab comment.'],
    [Terminal, 'Local CLI', 'Review local changes and choose when to sync a result to your workspace.'],
];

export function ReviewMethods({ links }) {
    return <Panel title="Ways to review" description="Pick the workflow that fits your change.">
        <ul className="method-list">{methods.map(([Icon, title, description], index) => {
            const content = <><span className={`icon-tile ${['violet', 'amber', 'green'][index]}`}><Icon size={17} aria-hidden="true" /></span>
                <span className="row-name"><strong>{title}</strong><small>{description}</small></span>
                {links?.[index] && <ChevronRight size={16} className="row-chevron" aria-hidden="true" />}</>;
            return <li key={title}>{links?.[index] ? <a href={links[index]}>{content}</a> : <div>{content}</div>}</li>;
        })}</ul>
    </Panel>;
}

export function Welcome({ organization, repositories = [], onCreate }) {
    const destination = organization ? workspaceUrl(organization.id, { page: 'repositories' }) : null;
    const hasRepositories = repositories.length > 0;
    const ready = repositories.some((repo) => repo.source_ready);
    return <section className="overview-hero">
        <div className="hero-copy">
            <span className="hero-kicker"><span /> {ready ? 'CODE REVIEW WORKSPACE' : 'GET STARTED'}</span>
            <h2>{ready ? 'See the whole change.' : hasRepositories ? 'Connect your first Git source.' : 'Your first review starts here.'}</h2>
            <p>{ready ? 'Review code with repository context, catch security issues, and follow fixes across changes.' :
                hasRepositories ? 'Connect a GitLab project or attach a Git clone to run reviews from your dashboard.' :
                    organization ? 'Add a repository to bring AI reviews, security scans, and issue history into one place.' :
                        'Create an organization to group your teams, connect repositories, and track reviews.'}</p>
            <div className="hero-actions">
                {!hasRepositories && onCreate ? <Button className="hero-button" onPress={onCreate}>
                    <Plus size={16} aria-hidden="true" /> {organization ? 'Add repository' : 'Create organization'}
                </Button> : destination && <a className="hero-link" href={destination}>Browse repositories <ArrowRight size={16} aria-hidden="true" /></a>}
                {ready && <a className="hero-secondary" href="#review-workflows" onClick={(event) => {
                    event.preventDefault();
                    const workflows = document.getElementById('review-workflows');
                    workflows?.focus({ preventScroll: true });
                    workflows?.scrollIntoView({ block: 'nearest' });
                }}>Ways to review <ArrowDown size={14} aria-hidden="true" /></a>}
            </div>
        </div>
        <ReviewArtwork />
    </section>;
}

export function ScopeOverview({ organization, team, repositories, onAdd }) {
    const path = `/organizations/${organization.id}`;
    const { data, error, pending, refresh } = useResource(`${path}/analytics?days=30${team ? `&team=${team.id}` : ''}`);
    const ready = repositories.filter((repo) => repo.source_ready);
    const dashboardRepo = ready.find((repo) => repo.role !== 'viewer') ?? ready[0] ?? repositories[0];
    const gitlabRepo = repositories.find((repo) => repo.gitlab?.active) ?? repositories.find((repo) => repo.role === 'admin') ?? dashboardRepo;
    const scope = (page) => workspaceUrl(organization.id, { team: team?.id, page });
    const repoPage = (repo, page, detail) => repo ? workspaceUrl(organization.id, { repository: repo.id, page, detail }) : scope('repositories');
    const reviewCount = data?.repositories.reduce((sum, row) => sum + Number(row.reviews), 0);

    return <>
        <Welcome organization={organization} repositories={repositories} onCreate={onAdd} />
        <StatCards items={[
            { name: 'Repositories', value: repositories.length, icon: FolderGit2, tone: 'violet', note: `${ready.length} ready to review` },
            { name: 'Review runs', value: reviewCount, icon: Activity, tone: 'violet', note: 'Visible in the last 30 days' },
            { name: 'Unresolved issues', value: data?.counts.unresolved, icon: CircleAlert, tone: 'amber', note: 'Observed in the last 30 days' },
            { name: 'Resolved issues', value: data?.counts.resolved, icon: CheckCircle2, tone: 'green', note: 'Observed in the last 30 days' },
        ]} />
        <div className="dashboard-grid">
            <Panel title="Review activity" description="AI and security stages in the last 30 days" action={<a className="inline-link" href={scope('analytics')}>Analytics <ArrowRight size={15} aria-hidden="true" /></a>}>
                {error ? <Notice tone="danger" title={error}><Button variant="ghost" size="sm" onPress={refresh}>Retry</Button></Notice> :
                    data ? <ActivityChart trend={data.trend} days={30} /> : pending && <Loading />}
            </Panel>
            <div id="review-workflows" tabIndex={-1}>
                <ReviewMethods links={[repoPage(dashboardRepo, 'overview'), repoPage(gitlabRepo, gitlabRepo?.gitlab?.active ? 'merge-requests' : 'integrations'), repoPage(dashboardRepo, 'integrations', 'cli')]} />
            </div>
        </div>
        <Panel title="Repositories" description="Open a repository to review changes or explore findings." action={<a className="inline-link" href={scope('repositories')}>View all <ArrowRight size={15} aria-hidden="true" /></a>}>
            {repositories.length > 0 ? <RepositoryRows organization={organization} repositories={repositories.slice(0, 5)} /> : <EmptyState icon={FolderGit2} title="No repositories here yet">
                {onAdd ? 'Add a repository to start reviewing code.' : 'Ask an administrator to grant access to a repository.'}
            </EmptyState>}
        </Panel>
    </>;
}
