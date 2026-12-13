import { useState } from 'preact/hooks';
import { Button, Checkbox, TextArea } from '@heroui/react';
import { ChevronRight, GitCommit, GitPullRequest, MessageSquare, ScanLine } from 'lucide-preact';
import { Metrics } from './analytics';
import { api, useResource, useReviewPolling } from './api';
import { Collapsible, date, EmptyState, ExternalLink, label, Loading, Notice, PageHeader, Panel, SelectField, sourceLabel, Status, TextInput } from './ui';

export const pendingReview = (run) => run.status === 'queued' || run.status === 'running';

function RunHeading({ run }) {
    return <>
        <span className="icon-tile"><GitCommit size={18} aria-hidden="true" /></span>
        <span className="row-name"><strong className="run-trigger">{label(run.trigger)}</strong>
            <small><code>{run.base_sha.slice(0, 8)} → {run.head_sha.slice(0, 8)}</code> <span aria-hidden="true">·</span> {date(run.created_at)}</small></span>
        <Status value={run.status} />
    </>;
}

export function RunRows({ runs, runUrl }) {
    return <ul className="directory-list">{runs.map((run) => <li key={run.id}>
        <a href={runUrl(run.id)} className="directory-row"><RunHeading run={run} /><ChevronRight size={17} className="row-chevron" aria-hidden="true" /></a>
    </li>)}</ul>;
}

function FindingList({ findings, issueUrl }) {
    return <ul className="finding-list">{findings.map((finding, number) => <li key={`${finding.issue_id}/${finding.source}/${number}`}>
        <div className="issue-topline"><Status value={finding.severity} />
            <span className="subtle capitalize" title={finding.review_run_id ? `Run ${finding.review_run_id}` : undefined}>
                {finding.review_run_id ? 'Earlier review' : label(finding.classification)} · {sourceLabel(finding.source)}</span></div>
        {finding.issue_id ? <a href={issueUrl(finding.issue_id)}>{finding.title}</a> : <strong>{finding.title}</strong>}
        <small><code>{finding.path}:{finding.line}</code></small>
    </li>)}</ul>;
}

export function RunResult({ run, issueUrl, repositoryPath }) {
    const result = run.result;
    const local = !run.verified && run.trigger === 'cli';
    const snapshot = run.verified ? 'Verified Git snapshot' : pendingReview(run) ? 'Verification pending' : 'Unverified snapshot';
    const aiStage = result?.stages?.ai ?? 'skipped';
    const priorPath = repositoryPath && run.verified && aiStage !== 'skipped'
        ? `${repositoryPath}/runs/${run.id}/prior-findings` : null;
    const { data: earlier, error: earlierError, pending: earlierPending } = useResource(priorPath);
    // Earlier runs counted a request for more code as reading the diff, even without a final answer.
    const summary = result?.versions?.engine === '5' && result.context.context_pending > 0
        ? `AI read the full diff for ${result.context.changed_reviewed} of ${result.context.changed} changed files. Some requested context was unavailable.`
        : result?.summary;
    return <div className="result-body">
        <dl className="result-meta">
            <div><dt>Source</dt><dd className="run-trigger">{label(run.trigger)}</dd></div>
            <div><dt>Snapshot</dt><dd>{snapshot}</dd></div>
            {result?.model && <div><dt>AI model</dt><dd>{result.model}</dd></div>}
            <div><dt>GitLab delivery</dt><dd>{label(run.gitlab_status) || '—'}</dd></div>
            <div><dt>CLI delivery</dt><dd>{run.cli_visible ? 'Enabled' : 'Off'}</dd></div>
        </dl>
        {local && <Notice title="Local snapshot">This result was synced from a local {run.snapshot === 'worktree' ? 'working tree' : 'commit'} and doesn’t verify a hosted fix or regression.</Notice>}
        {run.error && <Notice tone="danger">{run.error}</Notice>}
        {result ? <>
            <div className="result-stages">
                <span>AI review <Status value={result.stages.ai} /></span>
                <span>Security scan <Status value={result.stages.security} /></span>
                <span><strong>{result.context.changed}</strong> changed files</span>
            </div>
            {summary && <p className="note-body">{summary}</p>}
            {Object.values(result.errors ?? {}).map((error, index) => <Notice key={index} tone="danger">{error}</Notice>)}
            <div className="result-findings"><h3>Findings in this run <small>{result.findings.length}</small></h3>
                {result.findings.length ? <FindingList findings={result.findings} issueUrl={issueUrl} /> : <p className="subtle">No findings recorded for this run.</p>}
            </div>
            {earlierPending && <Loading>Checking earlier reviews of these commits…</Loading>}
            {earlierError && <p role="status" className="subtle">Couldn’t load findings from earlier reviews.</p>}
            {earlier?.length > 0 && <div className="result-findings"><h3>Earlier confirmed findings <small>{earlier.length}</small></h3>
                <p className="subtle">AI findings still open from earlier reviews of the same base and head. This run either didn’t report them or gave them a lower severity.</p>
                <FindingList findings={earlier} issueUrl={issueUrl} />
            </div>}
            <Collapsible title="Review coverage and context">
                <div className="form-stack">
                    <p>Base <code>{run.base_sha}</code> · Head <code>{run.head_sha}</code></p>
                    {result.versions?.engine && <p>Review engine <code>{result.versions.engine}</code>
                        {result.versions.policy && <> · Policy revision <code>{result.versions.policy}</code></>}</p>}
                    {result.context.changed_reviewed !== undefined ? <>
                        <p>Full diff read for <strong>{result.context.changed_reviewed} of {result.context.changed}</strong> changed files · {result.context.reviewed_batches} of {result.context.change_batches} diff batches read{result.context.truncated > 0 && ` · ${result.context.truncated} files partly read`}</p>
                        {result.context.concluded_batches !== undefined && <p>{result.context.concluded_batches} of {result.context.change_batches} batches returned a final review · {result.context.verification_requests} verification calls</p>}
                        <p>Repository context: {result.context.indexed} of {result.context.files} files indexed · {result.context.history_count} history entries</p>
                        <p>Model: {result.usage?.input_tokens ?? '—'} reported input tokens across {result.context.ai_requests} calls{result.context.context_followups > 0 && ` (${result.context.context_followups} follow-ups)`} · largest request bound {result.context.tokens_upper_bound} / {result.context.budget}{result.context.verification_pending > 0 && ` · ${result.context.verification_pending} unverified candidates`}</p>
                    </> : <>
                        {result.context.changed_sent !== undefined && <p>AI context: {result.context.changed_sent} of {result.context.changed} changed files · {result.context.truncated} shortened patches</p>}
                        {result.context.budget ? <p>Input: {result.usage?.input_tokens ?? '—'} model tokens · bound {result.context.tokens_upper_bound} / {result.context.budget} · history entries {result.context.history_count} · index cache hits {result.context.cache_hits}</p> : null}
                    </>}
                    {result.context.references?.length > 0 && <p>Repository references: <code>{result.context.references.join(', ')}</code></p>}
                    {result.stages.security !== 'skipped' && result.context.omitted > 0 && <p>{result.context.omitted} changed file(s) outside the security scan scope.</p>}
                    {result.context.scanner_status && Object.keys(result.context.scanner_status).length > 0 && <p>Security tools: {Object.entries(result.context.scanner_status).map(([name, status], index) =>
                        <span key={name}>{index > 0 && ' · '}{name} {status.status}{status.findings > 0 ? ` (${status.findings})` : ''}{status.error ? ` — ${status.error}` : ''}</span>)}</p>}
                    <p className="subtle">Run ID <code>{run.id}</code></p>
                </div>
            </Collapsible>
        </> : !run.error && <Loading>Waiting for the review worker…</Loading>}
    </div>;
}

function RunDisclosure({ run, path, issueUrl }) {
    const [expanded, setExpanded] = useState(pendingReview(run));
    return <Collapsible className="run-disclosure" triggerClassName="directory-row" defaultExpanded={pendingReview(run)}
        onExpandedChange={setExpanded} title={<RunHeading run={run} />}>
        <RunResult run={run} issueUrl={issueUrl} repositoryPath={expanded ? path : undefined} />
    </Collapsible>;
}

export function MergeRequestList({ path, requestUrl, dashboardUrl }) {
    const [state, setState] = useState('all');
    const [iid, setIid] = useState('');
    const [page, setPage] = useState(1);
    const query = new URLSearchParams({ page });
    if (state !== 'all') query.set('state', state);
    if (iid) query.set('iid', iid);
    const { data, error, pending, refresh } = useResource(`${path}/merge-requests?${query}`);

    return <Panel title="Merge requests" description="Open, merged, and closed GitLab merge requests with their reviews and discussions."
        action={<Button size="sm" variant="outline" isDisabled={pending} onPress={refresh}>Refresh</Button>}>
        <form className="filter-row" onSubmit={(event) => {
            event.preventDefault(); setIid(new FormData(event.currentTarget).get('iid')); setPage(1);
        }}>
            <SelectField label="MR state" value={state} onChange={(value) => { setState(value); setPage(1); }}
                options={[[ 'all', 'All states' ], ['opened', 'Open'], ['merged', 'Merged'], ['closed', 'Closed']]} />
            <TextInput label="MR number" type="number" name="iid" min={1} placeholder="Any number" />
            <Button variant="secondary" type="submit">Find MR</Button>
        </form>
        {error && <Notice tone="danger">{error}</Notice>}
        {pending && !data && <Loading>Loading merge requests…</Loading>}
        {data && <>
            {data.data.length ? <ul className="directory-list">{data.data.map((mr) => <li key={mr.id}>
                <a href={requestUrl(mr.iid)} className="directory-row"><span className="icon-tile"><GitPullRequest size={17} aria-hidden="true" /></span>
                    <span className="row-name"><strong>{mr.title}</strong><small>!{mr.iid} <span aria-hidden="true">·</span> {mr.target_branch}</small></span>
                    <Status value={mr.state} /><ChevronRight size={17} className="row-chevron" aria-hidden="true" /></a>
            </li>)}</ul> : <EmptyState icon={GitPullRequest} title={state !== 'all' || iid ? 'No matching merge requests' : 'No synced merge requests yet'}>
                {state !== 'all' || iid ? 'Try a different state or merge request number.' : 'Open or update a merge request in GitLab once the webhook is set up.'}
            </EmptyState>}
            {(data.prev_page_url || data.next_page_url) && <div className="pagination">
                <Button variant="outline" size="sm" isDisabled={!data.prev_page_url} onPress={() => setPage(page - 1)}>Previous</Button>
                <span>Page {page}</span>
                <Button variant="outline" size="sm" isDisabled={!data.next_page_url} onPress={() => setPage(page + 1)}>Next</Button>
            </div>}
        </>}
        {dashboardUrl && <p className="fine-print">To review a branch or commit directly, open <a href={dashboardUrl}>Reviews</a>.</p>}
    </Panel>;
}

function GitLabNote({ note, issueUrl }) {
    const path = note.position?.new_path ?? note.position?.old_path;
    const line = note.position?.new_line ?? note.position?.old_line;
    return <>
        <div className="issue-topline"><strong>{note.author || 'GitLab reviewer'}</strong><small>{date(note.posted_at)}</small>
            {path && <code>{path}:{line ?? '—'}</code>}{note.resolved && <Status value="resolved" />}
        </div>
        <p className="note-body">{note.body}</p>
        {note.decision && <p className="decision-note"><strong>Decision:</strong> {note.decision}</p>}
        {issueUrl && note.issue_id && <a className="inline-link" href={issueUrl(note.issue_id)}>Issue #{note.issue_id} <ChevronRight size={14} aria-hidden="true" /></a>}
        {note.revisions?.length > 0 && <Collapsible title="Previous versions">
            <ul className="record-list revisions">{note.revisions.slice().reverse().map((revision, index) => <li key={index}>
                <small>{date(revision.at)}{revision.resolved ? ' · resolved' : ''}</small><p className="note-body">{revision.body}</p>
            </li>)}</ul>
        </Collapsible>}
    </>;
}

function NoteEditor({ note, url, onSaved }) {
    const [promote, setPromote] = useState(false);
    const [error, setError] = useState('');
    const [busy, setBusy] = useState(false);

    async function submit(event) {
        event.preventDefault();
        const values = new FormData(event.currentTarget);
        const body = { decision: values.get('decision'), issue_id: values.get('issue_id') ? Number(values.get('issue_id')) : null };
        if (promote) Object.assign(body, { promote: true, title: values.get('title'), severity: values.get('severity') });
        setBusy(true);
        setError('');
        try {
            await api(url, { method: 'PATCH', body });
            setPromote(false);
            await onSaved();
        } catch (failure) {
            setError(failure.message);
        } finally {
            setBusy(false);
        }
    }

    return <Collapsible title="Record decision or link issue">
        <form className="form-stack" key={`${note.decision}/${note.issue_id}`} onSubmit={submit}>
            <label className="field"><span>Decision</span><TextArea name="decision" rows={2} maxLength={2000} defaultValue={note.decision ?? ''} /></label>
            {!note.issue_id && <Checkbox isSelected={promote} onChange={setPromote}><Checkbox.Content>
                <Checkbox.Control><Checkbox.Indicator /></Checkbox.Control> Promote to human finding
            </Checkbox.Content></Checkbox>}
            <div className="filter-row">
                {!promote && <TextInput label="Existing issue ID" name="issue_id" type="number" min={1} defaultValue={note.issue_id ?? ''} />}
                {promote && <><TextInput label="Issue title" name="title" maxLength={160} required />
                    <SelectField label="Severity" name="severity" defaultValue="medium"
                        options={['low', 'medium', 'high', 'critical'].map((severity) => [severity, severity])} /></>}
                <Button type="submit" isDisabled={busy} size="sm">Save discussion</Button>
            </div>
            {error && <Notice tone="danger">{error}</Notice>}
        </form>
    </Collapsible>;
}

export function MergeRequest({ path, iid, canReview, issueUrl }) {
    const url = `${path}/merge-requests/${iid}`;
    const { data, error, pending, refresh } = useResource(url);
    useReviewPolling(data?.runs, refresh, pending || Boolean(error));
    if (!data) return error ? <Notice tone="danger">{error}</Notice> : <Loading>Loading merge request…</Loading>;
    const mr = data.merge_request;
    return <>
        <PageHeader title={mr.title} description={`Merge request !${mr.iid}`} meta={<><Status value={mr.state} /><code>{mr.source_branch} → {mr.target_branch}</code></>}>
            <ExternalLink href={data.url}>Open in GitLab</ExternalLink><Button variant="outline" size="sm" isDisabled={pending} onPress={refresh}>Refresh MR</Button>
        </PageHeader>
        {error && <Notice tone="danger">{error}</Notice>}
        <Metrics values={data.metrics} />
        <Panel title="MR review history" description="Expand a run to see its coverage and findings.">
            {data.runs.length ? <div className="run-disclosures">{data.runs.map((run) => <RunDisclosure key={run.id} run={run} path={path} issueUrl={issueUrl} />)}</div> :
                <EmptyState icon={ScanLine} title="No dashboard reviews yet">Run a review in GitLab to see its results here when dashboard delivery is enabled.</EmptyState>}
        </Panel>
        <Panel title="GitLab discussions" description="Read human discussion history, follow linked issues, and record decisions.">
            {data.notes.length ? <div className="discussion-list">{data.notes.map((note) => <article key={note.id}>
                <GitLabNote note={note} issueUrl={issueUrl} />
                {canReview && <NoteEditor note={note} url={`${url}/notes/${note.id}`} onSaved={refresh} />}
            </article>)}</div> : <EmptyState icon={MessageSquare} title="No discussions synced">GitLab comments and their revisions appear here after syncing.</EmptyState>}
        </Panel>
    </>;
}

export function FindingHistory({ issue, requestUrl }) {
    return <>
        <div className="dashboard-grid equal">
            <Panel title="Observations" description="Where this issue was seen and whether each snapshot was verified.">
                <ul className="timeline">{issue.observations.map((entry) => <li key={entry.run_id}>
                    <div className="issue-topline"><Status value={entry.classification} /> <small>{date(entry.at)}</small></div>
                    <p><code>{entry.finding.path}:{entry.finding.line} · {entry.commit.slice(0, 8)}</code></p>
                    <small>{entry.verified ? 'Verified snapshot' : 'Unverified snapshot'}</small>
                    {entry.merge_request && <a className="inline-link" href={requestUrl(entry.merge_request)}>MR !{entry.merge_request}</a>}
                </li>)}</ul>
            </Panel>
            <Panel title="Lifecycle and feedback" description="Status changes, acknowledgements, and recorded reasons.">
                {issue.events.length ? <ul className="timeline">{issue.events.map((entry, index) => <li key={index}>
                    <div className="issue-topline"><Status value={entry.action} /> <small>{date(entry.created_at)}</small></div>
                    {entry.reason && <p className="note-body">{entry.reason}</p>}{entry.commit_sha && <code>{entry.commit_sha.slice(0, 8)}</code>}
                </li>)}</ul> : <p className="subtle">No lifecycle events.</p>}
            </Panel>
        </div>
        <Panel title="Linked discussions">
            {issue.notes.length ? <div className="discussion-list">{issue.notes.map((note) => <article key={note.id}><GitLabNote note={note} />
                {note.merge_request && <a className="inline-link" href={requestUrl(note.merge_request)}>MR !{note.merge_request}</a>}
            </article>)}</div> : <EmptyState icon={MessageSquare} title="No linked discussions">Link a GitLab discussion to this issue to keep its decisions here.</EmptyState>}
        </Panel>
    </>;
}
