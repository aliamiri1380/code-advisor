import { useEffect, useState } from 'preact/hooks';
import { Button } from '@heroui/react';
import { Check, Copy, GitBranch, GitPullRequest, LayoutGrid, Terminal } from 'lucide-preact';
import { api, useResource } from './api';
import { Dialog, Loading, Notice, Panel, Status, TextInput } from './ui';

function CopyValue({ value, name }) {
    const [message, setMessage] = useState('');
    useEffect(() => setMessage(''), [value]);

    async function copy() {
        try {
            await navigator.clipboard.writeText(value);
            setMessage('Copied');
        } catch {
            setMessage('Select and copy the text manually.');
        }
    }

    return <div className="copy-field">
        {name && <strong>{name}</strong>}
        <div className="copy-value"><code>{value}</code><Button size="sm" variant="ghost" isIconOnly aria-label={`Copy ${name ?? 'command'}`} onPress={copy}>
            {message === 'Copied' ? <Check size={16} /> : <Copy size={16} />}
        </Button></div>
        {message && <small role="status">{message}</small>}
    </div>;
}

function GitLabPanel({ path, binding, admin, policy, onSaved, settingsUrl }) {
    const [hook, setHook] = useState(null);
    const [error, setError] = useState('');
    const [busy, setBusy] = useState(false);
    const [rotating, setRotating] = useState(false);
    const [confirm, setConfirm] = useState(false);

    async function change(event) {
        event?.preventDefault();
        const form = event?.currentTarget;
        setBusy(true);
        setError('');
        if (form) setHook(null);
        try {
            if (form) {
                const fields = Object.fromEntries(new FormData(form));
                fields.project_id = Number(fields.project_id);
                setHook(await api(`${path}/gitlab`, { method: 'POST', body: fields }));
                form.reset();
                setRotating(false);
            } else {
                await api(`${path}/gitlab`, { method: 'DELETE' });
                setHook(null);
                setConfirm(false);
            }
            await onSaved();
        } catch (failure) {
            setError(failure.message);
        } finally {
            setBusy(false);
        }
    }

    return <Panel title="GitLab connection" description="Review merge requests on GitLab.com or your publicly reachable self-hosted GitLab instance."
        action={<Status value={binding?.active ? 'connected' : 'disconnected'}>{binding?.active ? 'Connected' : 'Not connected'}</Status>}>
        {binding && <div className="integration-status"><span className="icon-tile amber"><GitPullRequest size={18} aria-hidden="true" /></span>
            <div><strong>{binding.project_path}</strong><p className="subtle">{binding.origin} · Project #{binding.project_id}</p></div></div>}
        {!admin ? <p className="subtle">A repository administrator can {binding?.active ? 'manage' : 'set up'} this connection.</p> : <>
            {(!binding?.active || rotating) && <div className="integration-step">
                <span className="step-number" aria-hidden="true">1</span>
                <div><h3>{rotating ? 'Update project credentials' : 'Connect your project'}</h3>
                    <form className="form-stack" onSubmit={change}>
                        <div className="form-grid">
                            <TextInput label="GitLab hostname" name="origin" placeholder="gitlab.com" maxLength={240}
                                autoComplete="off" autoCapitalize="none" spellCheck={false} defaultValue={binding?.origin} readOnly={Boolean(binding)}
                                hint="Enter the public hostname or HTTPS URL, without a project path." required />
                            <TextInput label="Project ID" name="project_id" type="number" min={1} defaultValue={binding?.project_id} readOnly={Boolean(binding)} hint="Find the numeric project ID in GitLab." required />
                            <TextInput label="Read token" name="read_token" type="password" autoComplete="new-password" maxLength={300} hint="Needs read_api and read_repository scopes." required />
                            <TextInput label="Comment token (optional)" name="write_token" type="password" autoComplete="new-password" maxLength={300} hint="Use a separate token with api scope and permission to post discussions." />
                        </div>
                        <div className="actions"><Button type="submit" isDisabled={busy}>{busy ? 'Saving…' : rotating ? 'Rotate credentials' : 'Connect GitLab'}</Button>
                            {rotating && <Button variant="outline" isDisabled={busy} onPress={() => { setRotating(false); setError(''); }}>Cancel</Button>}</div>
                    </form>
                </div>
            </div>}
            {binding?.active && !rotating && <div className="actions">
                <Button size="sm" variant="outline" isDisabled={busy} onPress={() => { setRotating(true); setError(''); }}>Manage credentials</Button>
                <Button size="sm" variant="danger-soft" isDisabled={busy} onPress={() => { setError(''); setConfirm(true); }}>Disconnect GitLab</Button>
            </div>}
            {error && !confirm && <Notice tone="danger">{error}</Notice>}
            {(hook || binding?.active) && <div className="integration-step">
                <span className="step-number" aria-hidden="true">2</span>
                <div><h3>Set up the GitLab webhook</h3>
                    <p className="subtle">In GitLab, open <strong>Settings → Webhooks</strong>. Enable <strong>Merge request events</strong> and <strong>Comments</strong>. GitLab must be able to reach the webhook URL.</p>
                    {hook ? <div className="form-stack hook-values">
                        <CopyValue name="Webhook URL" value={new URL(hook.webhook_path, window.location.origin).href} />
                        <CopyValue name="Webhook secret" value={hook.webhook_secret} />
                        <small>Copy the secret before leaving this page.</small>
                    </div> : <p className="fine-print">Use the webhook URL and secret from the connection step. Rotate credentials if you need a new secret.</p>}
                </div>
            </div>}
        </>}
        <div className="integration-step">
            <span className="step-number" aria-hidden="true">3</span>
            <div><h3>Review a merge request</h3>
                <p className="subtle">Open or update a merge request to trigger enabled checks. Authorized GitLab developers can comment <code>@codeadvisor review</code> or <code>@codeadvisor scan</code>.</p>
                <p className="fine-print">GitLab comment delivery is <strong>{policy.gitlab ? 'on' : 'off'}</strong> by policy. <a href={settingsUrl}>See review settings</a> for GitLab comment categories and formats.</p>
            </div>
        </div>
        {confirm && <Dialog open title="Disconnect GitLab?" description="This stops new GitLab events and updates for the project. Existing review history remains available."
            busy={busy} onOpenChange={(open) => !open && setConfirm(false)}>
            {error && <Notice tone="danger">{error}</Notice>}
            <div className="dialog-actions"><Button variant="outline" isDisabled={busy} onPress={() => setConfirm(false)}>Cancel</Button>
                <Button variant="danger" isDisabled={busy} onPress={() => change(null)}>{busy ? 'Disconnecting…' : 'Disconnect GitLab'}</Button></div>
        </Dialog>}
    </Panel>;
}

function CliTokens({ path, allowed }) {
    const { data: tokens, pending, error: loadError, refresh } = useResource(`${path}/cli-tokens`);
    const [secret, setSecret] = useState(null);
    const [error, setError] = useState('');
    const [busy, setBusy] = useState(false);

    async function change(event, token) {
        event?.preventDefault();
        const form = event?.currentTarget;
        setError('');
        setSecret(null);
        setBusy(true);
        try {
            if (token) await api(`${path}/cli-tokens/${token.id}`, { method: 'DELETE' });
            else {
                const result = await api(`${path}/cli-tokens`, { method: 'POST', body: Object.fromEntries(new FormData(form)) });
                setSecret(result.token);
                form.reset();
            }
            await refresh();
        } catch (failure) {
            setError(failure.message);
        } finally {
            setBusy(false);
        }
    }

    return <div className="form-stack">
        {!allowed && <Notice tone="warning">Managed CLI reviews are disabled by this repository’s policy.</Notice>}
        {loadError && <Notice tone="danger">{loadError}</Notice>}
        {pending && !tokens && <Loading>Loading CLI tokens…</Loading>}
        {tokens && (tokens.length > 0 ? <ul className="record-list">{tokens.map((token) => <li key={token.id}>
            <span>{token.name}</span><Button size="sm" variant="danger-soft" isDisabled={busy} onPress={() => change(null, token)}>Revoke</Button>
        </li>)}</ul> : <p className="subtle">No CLI tokens created yet.</p>)}
        {allowed && <form className="filter-row" onSubmit={change}>
            <TextInput label="Token name" name="name" placeholder="Work laptop" maxLength={100} required />
            <Button type="submit" isDisabled={busy}>Create CLI token</Button>
        </form>}
        {secret && <div className="secret-box"><CopyValue name="CLI token" value={secret} /><p className="fine-print">Copy the token now. It won’t be displayed again.</p></div>}
        {error && <Notice tone="danger">{error}</Notice>}
    </div>;
}

function FeatureAvailability({ policy, settingsUrl }) {
    const features = [
        { name: 'Dashboard', description: 'Review history, findings, and issue tracking', icon: LayoutGrid, on: policy.dashboard },
        { name: 'GitLab comments', description: 'Findings, summaries, and discussions on merge requests', icon: GitPullRequest, on: policy.gitlab },
        { name: 'Managed CLI', description: 'Bind a local clone and sync reviewed results', icon: Terminal, on: policy.cli_allowed && policy.cli },
    ];
    return <Panel title="Where reviews can be used" description="These destinations share one policy and one set of findings."
        action={<a className="inline-link" href={settingsUrl}>Review settings</a>}>
        <ul className="feature-list">
            {features.map(({ name, description, icon: Icon, on }) => <li key={name}>
                <span className="icon-tile"><Icon size={16} aria-hidden="true" /></span>
                <span className="row-name"><strong>{name}</strong><small>{description}</small></span>
                <Status value={on ? 'connected' : 'disconnected'}>{on ? 'On' : 'Off'}</Status>
            </li>)}
        </ul>
    </Panel>;
}

export function Integrations({ path, current, binding, admin, canReview, policy, onSaved, section, settingsUrl }) {
    useEffect(() => {
        if (section !== 'cli') return;
        const element = document.getElementById('cli-integration');
        element?.focus({ preventScroll: true });
        element?.scrollIntoView({ block: 'start' });
    }, [section]);

    return <>
        <FeatureAvailability policy={policy} settingsUrl={settingsUrl} />
        <GitLabPanel key={path} path={path} binding={binding} admin={admin} policy={policy} onSaved={onSaved} settingsUrl={settingsUrl} />
        <Panel title="Server-side Git clone" description="Use a checkout visible to the CodeAdvisor server and queue worker.">
            <div className="integration-status"><span className="icon-tile"><GitBranch size={18} aria-hidden="true" /></span>
                <div><strong>Repository #{current.id}</strong><p className="subtle">A CodeAdvisor operator can attach a clone for dashboard reviews, including repos outside GitLab.</p></div></div>
            <CopyValue name="Attach command" value={`php artisan codeadvisor:attach ${current.id} /absolute/path/to/clone`} />
        </Panel>
        <div id="cli-integration" className="section-stack" tabIndex={-1}>
            <Panel title="Local CLI" description="Review committed or working tree changes from a local Git checkout." action={<span className="icon-tile green"><Terminal size={18} aria-hidden="true" /></span>}>
                <p className="subtle">Use <code>bin/codeadvisor</code> from your CodeAdvisor checkout, or <code>codeadvisor</code> if it’s on your PATH.</p>
                <div className="form-stack"><h3>Standalone review</h3><p>Run a security scan from an unbound clone without a model or server connection.</p>
                    <CopyValue name="Local scan command" value="codeadvisor review --worktree --security-only" /></div>
            </Panel>
            <Panel title="Managed CLI" description="Bind a clone to this repository to use workspace policy and optionally sync a result.">
                {canReview ? <CliTokens path={path} allowed={policy.cli_allowed} /> : <p className="subtle">A reviewer or administrator can create a token for their own clone.</p>}
                <div className="form-stack">
                    <CopyValue name="Bind command" value={`codeadvisor bind ${window.location.origin} ${current.id}`} />
                    <CopyValue name="Sync command" value="codeadvisor sync <local-run-id>" />
                    <p className="fine-print">Paste the token at the bind prompt. Upload happens only on explicit sync and when dashboard delivery is enabled. Synced local results show as <strong>Unverified snapshot</strong>.</p>
                </div>
            </Panel>
        </div>
    </>;
}
