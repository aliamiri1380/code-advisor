import { useState } from 'preact/hooks';
import { Button, Checkbox, Input } from '@heroui/react';
import { Activity, ArrowLeft, ArrowRight, BarChart3, Bug, ChevronRight, GitBranch, GitPullRequest, LayoutGrid, Play, Plug, RotateCw, ScanLine, Search, Settings2, Sparkles, Terminal } from 'lucide-preact';
import { Analytics, Metrics } from './analytics';
import { api, useResource, useReviewPolling } from './api';
import { Integrations } from './integrations';
import { workspaceUrl } from './navigation';
import { FindingHistory, MergeRequest, MergeRequestList, RunResult, RunRows } from './review-details';
import { MembersPanel, PolicyForm, RepositoryDetailsForm } from './settings';
import { date, Dialog, EmptyState, label, Loading, Notice, PageHeader, Panel, SelectField, sourceLabel, Status, TextInput } from './ui';

const issueStatuses = ['open', 'reintroduced', 'under_investigation', 'resolved', 'dismissed', 'accepted_risk'];
const severities = ['critical', 'high', 'medium', 'low'];
const sections = {
    overview: ['Overview', LayoutGrid], reviews: ['Reviews', ScanLine], 'merge-requests': ['Merge requests', GitPullRequest],
    issues: ['Issues', Bug], analytics: ['Analytics', BarChart3], integrations: ['Integrations', Plug], settings: ['Settings', Settings2],
};

function ReviewDialog({ target, aiAvailable, aiSettingsUrl, dashboardVisible, scanners = [], onSubmit, onClose }) {
    const [pending, setPending] = useState(false);
    const [error, setError] = useState('');

    async function submit(event) {
        event.preventDefault();
        const fields = new FormData(event.currentTarget);
        const ai = fields.has('ai');
        const security = fields.has('security');
        if (!ai && !security) {
            setError('Choose at least one check to run.');
            return;
        }
        setPending(true);
        setError('');
        try {
            await onSubmit({ head: fields.get('head') || null, ai, security });
        } catch (failure) {
            setError(failure.message);
            setPending(false);
        }
    }

    return <Dialog open title="New review" description={`Review changes against the merge base of ${target}.`} busy={pending} onOpenChange={(open) => !open && onClose()}>
        <form className="form-stack" onSubmit={submit}>
            <TextInput label="Branch or commit" name="head" placeholder="HEAD" maxLength={200} autoFocus hint="Leave blank to use the attached Git source’s HEAD." />
            <fieldset className="review-stages"><legend>Checks to run</legend>
                <Checkbox name="ai" defaultSelected={aiAvailable} isDisabled={!aiAvailable}><Checkbox.Content>
                    <Checkbox.Control><Checkbox.Indicator /></Checkbox.Control>
                    <span><strong>AI review</strong><small>{aiAvailable ? 'Reviews changed code with relevant repository context.' : 'No AI provider is available under this repository’s policy.'}</small></span>
                </Checkbox.Content></Checkbox>
                <Checkbox name="security" defaultSelected={scanners.length > 0} isDisabled={scanners.length === 0}><Checkbox.Content>
                    <Checkbox.Control><Checkbox.Indicator /></Checkbox.Control>
                    <span><strong>Security scan</strong><small>{scanners.length ? `Runs ${scanners.join(', ')}. No AI model is required.` : 'No scanners are enabled by this repository’s policy.'}</small></span>
                </Checkbox.Content></Checkbox>
            </fieldset>
            {!aiAvailable && aiSettingsUrl && <a href={aiSettingsUrl} className="inline-link">Set up AI in Workspace settings</a>}
            {!dashboardVisible && <Notice tone="warning" title="Dashboard delivery is off">This run will not appear in dashboard history.</Notice>}
            {error && <Notice tone="danger">{error}</Notice>}
            <div className="dialog-actions">
                <Button variant="outline" isDisabled={pending} onPress={onClose}>Cancel</Button>
                <Button type="submit" isDisabled={pending}><Play size={15} aria-hidden="true" />{pending ? 'Queuing review…' : 'Start review'}</Button>
            </div>
        </form>
    </Dialog>;
}

function RepositoryRemoval({ path, name, onDeleted }) {
    const [confirming, setConfirming] = useState(false);
    const [confirmation, setConfirmation] = useState('');
    const [pending, setPending] = useState(false);
    const [error, setError] = useState('');

    function close() {
        setConfirming(false);
        setConfirmation('');
        setError('');
    }

    async function remove(event) {
        event.preventDefault();
        if (pending || confirmation !== 'DELETE') return;
        setPending(true);
        setError('');
        try {
            await api(path, { method: 'DELETE', body: { confirmation } });
            await onDeleted();
        } catch (failure) {
            setError(failure.message);
            setPending(false);
        }
    }

    return <>
        <Panel title="Repository removal" description="Permanently remove this repository and its data from CodeAdvisor."
            action={<Button variant="danger-soft" onPress={() => setConfirming(true)}>Delete repository</Button>} />
        {confirming && <Dialog open title="Delete repository?" busy={pending} onOpenChange={(open) => !open && close()}
            description={`“${name}” and its review history, findings, discussions, and integrations will be permanently deleted from CodeAdvisor.`}>
            <form className="form-stack" onSubmit={remove}>
                <p className="fine-print">The source repository and comments already posted to GitLab stay where they are.</p>
                <TextInput label="Type DELETE to confirm" value={confirmation} onInput={(event) => setConfirmation(event.currentTarget.value)}
                    autoComplete="off" spellCheck={false} maxLength={6} disabled={pending} autoFocus required />
                {error && <Notice tone="danger">{error}</Notice>}
                <div className="dialog-actions">
                    <Button variant="outline" isDisabled={pending} onPress={close}>Cancel</Button>
                    <Button type="submit" variant="danger" isDisabled={pending || confirmation !== 'DELETE'}>{pending ? 'Deleting…' : 'Delete repository'}</Button>
                </div>
            </form>
        </Dialog>}
    </>;
}

function ReviewHistory({ runs, runUrl, onReview }) {
    const [status, setStatus] = useState('all');
    const [source, setSource] = useState('all');
    const visible = runs.filter((run) => (status === 'all' || run.status === status) && (source === 'all' || run.trigger === source));
    return <Panel title="Review history" description="Up to 30 recent dashboard-visible runs from GitLab, the dashboard, and synced CLI reviews.">
        {runs.length > 0 && <div className="filter-row">
            <SelectField label="Status" value={status} onChange={setStatus}
                options={[[ 'all', 'All statuses' ], ...[...new Set(runs.map((run) => run.status))].map((value) => [value, label(value)])]} />
            <SelectField label="Review source" value={source} onChange={setSource}
                options={[[ 'all', 'All sources' ], ...[...new Set(runs.map((run) => run.trigger))].map((value) => [value, label(value)])]} />
        </div>}
        {visible.length ? <RunRows runs={visible} runUrl={runUrl} /> : <EmptyState icon={ScanLine}
            title={runs.length ? 'No reviews match these filters' : 'No dashboard reviews yet'}
            action={!runs.length && onReview && <Button onPress={onReview}>New review</Button>}>
            {runs.length ? 'Choose a different status or source.' : 'Run a review or sync a CLI result. Runs appear here when dashboard delivery is enabled.'}
        </EmptyState>}
    </Panel>;
}

function IssueList({ issues, issueUrl }) {
    const [search, setSearch] = useState('');
    const [severity, setSeverity] = useState('all');
    const [status, setStatus] = useState('all');
    const query = search.trim().toLowerCase();
    const visible = issues.filter(({ id, finding, status: current }) => (severity === 'all' || severity === finding.severity) && (status === 'all' || status === current) &&
        `${id} #${id} ${finding.title} ${finding.path}`.toLowerCase().includes(query));
    return <Panel title="Issues" description="Search up to 50 recently updated findings and open an issue to triage it or see its history.">
        {issues.length > 0 && <div className="filter-row issue-filters">
            <div className="search-field"><Search size={16} aria-hidden="true" />
                <Input type="search" aria-label="Search issues" placeholder="Search issues…" value={search} onInput={(event) => setSearch(event.currentTarget.value)} /></div>
            <SelectField label="Severity" value={severity} onChange={setSeverity}
                options={[[ 'all', 'All severities' ], ...severities.map((value) => [value, label(value)])]} />
            <SelectField label="Issue status" value={status} onChange={setStatus}
                options={[[ 'all', 'All statuses' ], ...issueStatuses.map((value) => [value, label(value)])]} />
        </div>}
        {visible.length ? <ul className="directory-list">{visible.map(({ id, finding, status }) => <li key={id}>
            <a className="directory-row" href={issueUrl(id)}>
                <span className="icon-tile amber"><Bug size={18} aria-hidden="true" /></span>
                <span className="row-name"><strong>{finding.title}</strong><small>#{id} <span aria-hidden="true">·</span> <code>{finding.path}:{finding.line}</code></small></span>
                <span className="row-badges"><Status value={finding.severity} /><Status value={status} /></span>
                <ChevronRight className="row-chevron" size={17} aria-hidden="true" />
            </a>
        </li>)}</ul> : <EmptyState icon={Bug} title={issues.length ? 'No issues match these filters' : 'No findings to triage'}>
            {issues.length ? 'Try another search or filter.' : 'Findings will appear after a review delivers results to the dashboard.'}
        </EmptyState>}
    </Panel>;
}

function IssueDetails({ path, id, canReview, onSaved, requestUrl }) {
    const { data: issue, error, refresh } = useResource(`${path}/issues/${id}`);
    const [action, setAction] = useState('');
    const [pending, setPending] = useState(false);
    const [updateError, setUpdateError] = useState('');
    const [message, setMessage] = useState('');
    const requiresReason = ['resolved', 'dismissed', 'accepted_risk'].includes(action);

    async function update(nextAction, reason = '') {
        setPending(true);
        setUpdateError('');
        setMessage('');
        try {
            await api(`${path}/issues/${id}`, { method: 'PATCH', body: { action: nextAction, reason } });
            await Promise.all([onSaved(), refresh()]);
            setAction('');
            setMessage(nextAction === 'acknowledge' ? 'Issue acknowledged.' : 'Issue status updated.');
        } catch (failure) {
            setUpdateError(failure.message);
        } finally {
            setPending(false);
        }
    }

    if (!issue) return error ? <Notice tone="danger">{error}</Notice> : <Loading>Loading issue…</Loading>;
    const finding = issue.finding;
    return <>
        <PageHeader title={finding.title} description={`Issue #${id}`} meta={<><Status value={finding.severity} /><Status value={issue.status} />
            {issue.acknowledged && <Status value="completed">Acknowledged</Status>}</>} />
        {error && <Notice tone="danger">{error}</Notice>}
        <Panel title="Finding details">
            <p className="fine-print"><code>{finding.path}:{finding.line}</code> · {(finding.sources ?? [finding.source]).map(sourceLabel).join(' · ')}</p>
            <p className="note-body">{finding.description}</p>
            {finding.evidence && <blockquote className="code-block"><code>{finding.evidence}</code></blockquote>}
            <p className="fine-print">Last seen in <code>{issue.last_seen_commit.slice(0, 8)}</code> on {date(issue.last_seen_at)}</p>
        </Panel>
        {canReview && <Panel title="Triage" description="Acknowledge the finding or record a status. The change is saved to its lifecycle history.">
            <form className="filter-row" onSubmit={(event) => {
                event.preventDefault(); update(action, new FormData(event.currentTarget).get('reason') ?? '');
            }}>
                <SelectField label="Change status" placeholder="Select a status" value={action || null} onChange={setAction} isRequired
                    options={issueStatuses.filter((value) => value !== 'reintroduced' && issue.status !== value).map((value) => [value, label(value)])} />
                {requiresReason && <TextInput label="Reason" name="reason" maxLength={500} required />}
                <Button type="submit" isDisabled={pending || !action}>Apply status</Button>
                {!issue.acknowledged && <Button variant="outline" isDisabled={pending} onPress={() => update('acknowledge')}>Acknowledge</Button>}
            </form>
            {updateError && <Notice tone="danger">{updateError}</Notice>}
            {message && <Notice tone="success">{message}</Notice>}
        </Panel>}
        <FindingHistory issue={issue} requestUrl={requestUrl} />
    </>;
}

function RepositoryOverview({ current, data, link, onReview }) {
    return <>
        {!current.source_ready && <Notice tone="warning" title="Connect a Git source">Connect GitLab or attach a server-side clone to review committed changes. <a href={link('integrations')}>Open integrations</a></Notice>}
        <Metrics values={data.metrics} />
        <div className="dashboard-grid">
            <Panel title="Recent reviews" description="The latest runs delivered to your dashboard." action={<a className="inline-link" href={link('reviews')}>View all <ArrowRight size={15} aria-hidden="true" /></a>}>
                {data.runs.length > 0 ? <RunRows runs={data.runs.slice(0, 5)} runUrl={(id) => link('reviews', id)} /> :
                    <EmptyState icon={Activity} title="No review runs yet" action={onReview && <Button onPress={onReview}><Play size={15} aria-hidden="true" /> Run your first review</Button>}>
                        Results appear after a review delivers to the dashboard.
                    </EmptyState>}
            </Panel>
            <Panel title="Review this repository" description={`Compare branches and commits against ${current.target}.`}>
                <ul className="method-list">
                    <li><a href={link('reviews')}><span className="icon-tile violet"><Sparkles size={17} aria-hidden="true" /></span><span className="row-name"><strong>AI & security checks</strong><small>Choose the stages you need and see their coverage.</small></span><ChevronRight size={16} className="row-chevron" aria-hidden="true" /></a></li>
                    <li><a href={link('merge-requests')}><span className="icon-tile amber"><GitPullRequest size={17} aria-hidden="true" /></span><span className="row-name"><strong>GitLab merge requests</strong><small>{data.gitlab?.active ? 'View MR reviews and discussions.' : 'See how to set up automatic MR reviews.'}</small></span><ChevronRight size={16} className="row-chevron" aria-hidden="true" /></a></li>
                    <li><a href={link('integrations', 'cli')}><span className="icon-tile green"><Terminal size={17} aria-hidden="true" /></span><span className="row-name"><strong>Review locally</strong><small>Use the CLI and sync a result when you choose.</small></span><ChevronRight size={16} className="row-chevron" aria-hidden="true" /></a></li>
                </ul>
            </Panel>
        </div>
    </>;
}

export function Repository({ repository, organization, page, detail, reloadWorkspace }) {
    const path = `/organizations/${organization.id}/repositories/${repository.id}`;
    const link = (page, detail) => workspaceUrl(organization.id, { repository: repository.id, page, detail });
    const issueUrl = (id) => link('issues', id);
    const requestUrl = (id) => link('merge-requests', id);
    const [creating, setCreating] = useState(false);
    const [message, setMessage] = useState('');
    const { data, error, pending, refresh } = useResource(path);
    useReviewPolling(data?.runs, refresh, pending || Boolean(error));
    const current = data?.repository ?? repository;
    const role = data?.role ?? repository.role;
    const admin = role === 'admin';
    const canReview = admin || role === 'reviewer';
    const onReview = canReview && current.source_ready && data ? () => setCreating(true) : undefined;
    const selected = Object.hasOwn(sections, page) ? page : 'overview';
    const detailPage = detail && ['reviews', 'issues', 'merge-requests'].includes(selected);
    const saved = () => Promise.all([refresh(), reloadWorkspace()]);

    async function start(body) {
        const run = await api(`${path}/runs`, { method: 'POST', body });
        setMessage(run.id ? 'Review requested. Status updates automatically.' : 'Review queued with dashboard delivery turned off.');
        await refresh();
        setCreating(false);
        window.location.hash = link('reviews', run.id);
    }

    async function deleted() {
        const organizations = await reloadWorkspace();
        const destination = organizations?.some(({ id }) => id === organization.id)
            ? workspaceUrl(organization.id, { page: 'repositories' }) : '#/';
        window.location.replace(destination);
    }

    function view() {
        if (!data) return pending && <Loading>Loading repository…</Loading>;
        switch (selected) {
            case 'reviews': {
                if (!detail) return <ReviewHistory runs={data.runs} runUrl={(id) => link('reviews', id)} onReview={onReview} />;
                const run = data.runs.find(({ id }) => id === detail);
                return run ? <>
                    <PageHeader title="Review result" description={date(run.created_at)} meta={<><Status value={run.status} />
                        <code title={`${run.base_sha} → ${run.head_sha}`}>{run.base_sha.slice(0, 8)} → {run.head_sha.slice(0, 8)}</code></>} />
                    <Panel><RunResult run={run} issueUrl={issueUrl} repositoryPath={path} /></Panel>
                </> : <Panel><EmptyState title="Review not in recent history">This run may be older than the dashboard’s 30 most recent runs or no longer visible.</EmptyState></Panel>;
            }
            case 'merge-requests':
                if (detail && /^\d+$/.test(detail)) return <MergeRequest path={path} iid={detail} canReview={canReview} issueUrl={issueUrl} />;
                return data.gitlab ? <MergeRequestList path={path} requestUrl={requestUrl} dashboardUrl={link('reviews')} /> : <Panel title="Merge requests">
                    <EmptyState icon={GitPullRequest} title="GitLab isn’t connected" action={<a className="action-link" href={link('integrations')}>View GitLab setup</a>}>
                        Connect a project to see open, merged, and closed merge requests with their reviews and discussions.
                    </EmptyState>
                </Panel>;
            case 'issues':
                return detail && /^\d+$/.test(detail) ? <IssueDetails key={detail} path={path} id={detail} canReview={canReview} onSaved={refresh} requestUrl={requestUrl} /> :
                    <IssueList issues={data.issues} issueUrl={issueUrl} />;
            case 'analytics':
                return <Analytics path={path} repositories={[current]} mergeRequestUrl={(_, iid) => requestUrl(iid)} />;
            case 'integrations':
                return <Integrations path={path} current={current} binding={data.gitlab} admin={admin}
                    canReview={canReview} policy={data.policy.values} onSaved={saved} section={detail} settingsUrl={link('settings')} />;
            case 'settings': {
                const mergeRequests = data.merge_requests ?? [];
                const branches = [...new Set([
                    current.target, data.gitlab?.active ? data.gitlab.default_branch : null,
                    ...mergeRequests.map((mr) => mr.target_branch), ...(current.settings?.target_branches ?? []),
                ].filter(Boolean))].map((branch) => ({ value: branch, label: branch }));
                const labels = [...new Set([
                    ...mergeRequests.flatMap((mr) => mr.labels ?? []), ...(current.settings?.mr_labels ?? []),
                ].filter(Boolean))].map((name) => ({ value: name, label: name }));
                return <>
                    <RepositoryDetailsForm path={path} repository={current} teams={organization.role === 'admin' ? organization.teams : null}
                        defaultBranch={data.gitlab?.active ? data.gitlab.default_branch : undefined} onSaved={saved} editable={admin} />
                    <PolicyForm path={path} scope="repository" settings={current.settings ?? {}} policy={data.policy}
                        profiles={data.ai_profiles} branches={branches} labels={labels} onSaved={saved} editable={admin} />
                    {admin && <>
                        <MembersPanel path={path} />
                        <RepositoryRemoval path={path} name={current.name} onDeleted={deleted} />
                    </>}
                </>;
            }
            default:
                return <RepositoryOverview current={current} data={data} link={link} onReview={onReview} />;
        }
    }

    return <>
        {!detailPage && <PageHeader title={current.name} description="Review changes, track findings, and manage this repository’s integrations." meta={<>
            <span className="branch-meta"><GitBranch size={15} aria-hidden="true" /> <code>{current.target}</code></span>
            <Status value={current.source_ready ? 'ready' : 'disconnected'}>{data?.gitlab?.active ? 'GitLab connected' : current.source_ready ? 'Git source ready' : 'Setup required'}</Status>
            {role && <Status value={role} />}
        </>}>
            <Button variant="outline" isDisabled={pending} onPress={saved}><RotateCw size={15} aria-hidden="true" /> Refresh</Button>
            {onReview ? <Button onPress={onReview}><Play size={15} aria-hidden="true" /> New review</Button> :
                !current.source_ready && selected !== 'integrations' && <a className="action-link" href={link('integrations')}><Plug size={15} aria-hidden="true" /> Set up Git source</a>}
        </PageHeader>}
        {error && <Notice tone="danger" title={error}><Button variant="ghost" size="sm" onPress={saved}>Retry</Button></Notice>}
        {message && selected === 'reviews' && <Notice tone="success">{message}</Notice>}
        <nav aria-label="Repository sections" className="scope-tabs">
            {Object.entries(sections).map(([id, [name, Icon]]) => <a key={id} href={link(id)} aria-current={id === selected ? 'page' : undefined}>
                <Icon size={16} aria-hidden="true" />{name}
            </a>)}
        </nav>
        {detailPage && <a className="inline-link back-link" href={link(selected)}><ArrowLeft size={15} aria-hidden="true" /> Back to {sections[selected][0].toLowerCase()}</a>}
        <div className="section-stack">{view()}</div>
        {creating && data && <ReviewDialog target={current.target} aiAvailable={data.ai_available} dashboardVisible={data.policy.values.dashboard}
            scanners={data.policy.values.scanners ?? []}
            aiSettingsUrl={organization.role === 'admin' ? workspaceUrl(organization.id, { page: 'settings' }) : undefined}
            onSubmit={start} onClose={() => setCreating(false)} />}
    </>;
}
