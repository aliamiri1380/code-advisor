import { useState } from 'preact/hooks';
import { Activity, Bug, CheckCircle2, CircleAlert, GitPullRequest, ListFilter, ShieldCheck } from 'lucide-preact';
import { Card } from '@heroui/react';
import { useResource } from './api';
import { EmptyState, Loading, Notice, Panel, SelectField, label, sourceLabel } from './ui';

const issueMetrics = {
    total: ['Total issues', Bug, 'violet'], unresolved: ['Unresolved', CircleAlert, 'amber'],
    resolved: ['Resolved', CheckCircle2, 'green'], dismissed: ['Dismissed', ListFilter, 'slate'],
    accepted_risk: ['Risk accepted', ShieldCheck, 'amber'], new: ['New', Bug, 'violet'],
    known: ['Known', Activity, 'slate'], reintroduced: ['Reintroduced', CircleAlert, 'amber'],
    security: ['Security findings', ShieldCheck, 'green'],
};

export function StatCards({ items }) {
    return <div className="stat-grid">{items.map(({ name, value, icon: Icon, tone, note }) => <Card key={name} className="stat-card">
        <div className="stat-head"><span className={`icon-tile ${tone ?? ''}`}><Icon size={17} aria-hidden="true" /></span><span>{name}</span></div>
        <strong>{value ?? '—'}</strong>{note && <small>{note}</small>}
    </Card>)}</div>;
}

export function Metrics({ values }) {
    return <StatCards items={Object.entries(values).map(([key, value]) => {
        const [name, icon, tone] = issueMetrics[key] ?? [label(key), Activity, 'slate'];
        return { name, value, icon, tone };
    })} />;
}

const dayFormatter = new Intl.DateTimeFormat(undefined, { month: 'short', day: 'numeric', timeZone: 'UTC' });

export function ActivityChart({ trend, days }) {
    const dayLength = 86400000;
    const end = new Date().setUTCHours(0, 0, 0, 0);
    const start = end - (days - 1) * dayLength;
    const byDate = new Map(trend.map((row) => [row.date, row]));
    const step = Math.ceil(days / 30);
    const points = [];
    for (let day = 0; day < days; day += step) {
        const first = start + day * dayLength;
        const last = Math.min(end, first + (step - 1) * dayLength);
        const point = { date: dayFormatter.format(first), range: dayFormatter.formatRange(first, last), ai: 0, security: 0 };
        for (let time = first; time <= last; time += dayLength) {
            const row = byDate.get(new Date(time).toISOString().slice(0, 10));
            point.ai += row?.ai_runs ?? 0;
            point.security += row?.security_runs ?? 0;
        }
        points.push(point);
    }
    const max = Math.max(0, ...points.map(({ ai, security }) => Math.max(ai, security)));
    const tick = Math.ceil(max / 4) || 1;
    const total = (key) => points.reduce((sum, point) => sum + point[key], 0);
    return <figure className="chart" aria-label="Review activity">
        <div className="chart-legend"><span><i />AI review</span><span><i className="security" />Security scan</span></div>
        <div className="chart-graph" aria-hidden="true">
            <div className="chart-scale">{[4, 3, 2, 1, 0].map((value) => <span key={value}>{value * tick}</span>)}</div>
            <div className="chart-body">
                <div className="chart-plot">{points.map((point, index) => <div key={index} className="chart-point" title={`${point.range}: ${point.ai} AI, ${point.security} security`}>
                    <i style={{ height: `${point.ai / (tick * 4) * 100}%` }} /><i className="security" style={{ height: `${point.security / (tick * 4) * 100}%` }} />
                </div>)}</div>
                {!max && <span className="chart-empty">No review stages in this period</span>}
                <div className="chart-dates">{[...new Set([0, Math.floor(points.length / 2), points.length - 1])].map((index) => <span key={index}>{points[index].date}</span>)}</div>
            </div>
        </div>
        <figcaption className="sr-only">Last {days} days: {total('ai')} AI stages and {total('security')} security stages. {step > 1 && `Bars group up to ${step} days.`}</figcaption>
    </figure>;
}

function Breakdown({ values, format }) {
    const total = Object.values(values).reduce((sum, value) => sum + value, 0);
    return <dl className="breakdown">{Object.entries(values).map(([key, value]) => <div key={key}>
        <dt>{format(key)}</dt><dd>{value}</dd><div className="breakdown-track" aria-hidden="true"><i style={{ width: `${total ? value / total * 100 : 0}%` }} /></div>
    </div>)}</dl>;
}

export function Analytics({ path, team, repositories, mergeRequestUrl }) {
    const [days, setDays] = useState(30);
    const [source, setSource] = useState('all');
    const [status, setStatus] = useState('all');
    const filters = new URLSearchParams({ days });
    if (team) filters.set('team', team);
    if (source !== 'all') filters.set('source', source);
    if (status !== 'all') filters.set('status', status);
    const { data, error, pending } = useResource(`${path}/analytics?${filters}`);

    return <div className="section-stack">
        <Panel title="Review analytics" description="Dashboard-visible activity and deduplicated findings for this scope.">
            <div className="filter-row">
                <SelectField label="Time period" value={days} onChange={setDays}
                    options={[7, 30, 90, 365].map((day) => [day, `Last ${day} days`])} />
                <SelectField label="Detection source" value={source} onChange={setSource}
                    options={[[ 'all', 'All sources' ], ...['ai', 'security', 'human'].map((value) => [value, sourceLabel(value)])]} />
                <SelectField label="Issue status" value={status} onChange={setStatus}
                    options={[[ 'all', 'All statuses' ], ...['open', 'resolved', 'reintroduced', 'dismissed', 'accepted_risk', 'under_investigation'].map((value) => [value, label(value)])]} />
            </div>
            <p className="fine-print">Source and status filter findings. Review counts include all dashboard-visible runs in the selected period.</p>
        </Panel>
        {error && <Notice tone="danger">{error}</Notice>}
        {pending && !data && <Loading>Loading analytics…</Loading>}
        {data && <>
            <Metrics values={data.counts} />
            <div className="dashboard-grid">
                <Panel title="Review activity" description={`AI and security stages over the last ${data.days} days`}><ActivityChart trend={data.trend} days={data.days} /></Panel>
                <Panel title="Issue severity" description="Unique issues by highest observed severity"><Breakdown values={data.by_severity} format={label} /></Panel>
            </div>
            <div className="dashboard-grid equal">
                <Panel title="Detection sources" description="An issue can be detected by multiple sources."><Breakdown values={data.by_source} format={sourceLabel} /></Panel>
                <Panel title="Reviews by repository">
                    {data.repositories.length > 0 ? <ul className="record-list">{data.repositories.map((entry) => <li key={entry.repository_id}>
                        <span>{repositories.find((repo) => repo.id === entry.repository_id)?.name ?? `Repository #${entry.repository_id}`}</span><strong>{entry.reviews}</strong>
                    </li>)}</ul> : <EmptyState icon={Activity} title="No review runs">Choose a larger time period or run a review to see activity.</EmptyState>}
                </Panel>
            </div>
            <Panel title="Issues introduced by merge requests">
                {data.introductions.length > 0 ? <ul className="record-list">{data.introductions.map((mr) => <li key={mr.id}>
                    <a href={mergeRequestUrl(mr.repository_id, mr.iid)}>!{mr.iid} {mr.title}</a><strong>{mr.issues} new</strong>
                </li>)}</ul> : <EmptyState icon={GitPullRequest} title="No new issues from merge requests">Introductions appear here when a visible GitLab review finds a new issue.</EmptyState>}
            </Panel>
            <Panel title="Daily activity">
                {data.trend.length === 0 ? <p className="subtle">No dashboard activity in this period.</p> : <div className="table-scroll" tabIndex={0} aria-label="Daily activity table">
                    <table><thead><tr><th>Date</th><th>Observed</th><th>New</th><th>Resolved</th><th>Reintroduced</th><th>AI reviews</th><th>Scans</th></tr></thead>
                        <tbody>{data.trend.map((entry) => <tr key={entry.date}><th scope="row">{entry.date}</th>
                            {['observed', 'new', 'resolved', 'reintroduced', 'ai_runs', 'security_runs'].map((key) => <td key={key}>{entry[key] ?? 0}</td>)}
                        </tr>)}</tbody>
                    </table>
                </div>}
            </Panel>
        </>}
    </div>;
}
