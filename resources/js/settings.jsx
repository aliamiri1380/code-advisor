import { useState } from 'preact/hooks';
import { Button, Checkbox, TextArea, ToggleButton, ToggleButtonGroup } from '@heroui/react';
import { GitPullRequest, LayoutGrid, LockKeyhole, Save, Terminal } from 'lucide-preact';
import { api, useResource } from './api';
import { Collapsible, Loading, MultiSelectField, Notice, Panel, SelectField, Status, TextInput, date } from './ui';

const destinations = {
    dashboard: ['Dashboard', LayoutGrid],
    cli: ['CLI', Terminal],
    gitlab: ['GitLab', GitPullRequest],
};

const usage = {
    automatic_ai: ['dashboard', 'cli', 'gitlab'],
    automatic_security: ['dashboard', 'cli', 'gitlab'],
    every_mr: ['gitlab'],
    target_branches: ['gitlab'],
    mr_labels: ['gitlab'],
    review_depth: ['dashboard', 'cli', 'gitlab'],
    frequency_minutes: ['gitlab'],
    cli_allowed: ['cli'],
    dashboard: ['dashboard'],
    gitlab: ['gitlab'],
    cli: ['cli'],
    gitlab_ai: ['gitlab'],
    gitlab_security: ['gitlab'],
    gitlab_inline: ['gitlab'],
    gitlab_summary: ['gitlab'],
    ai_profile: ['dashboard', 'cli', 'gitlab'],
    allowed_profiles: ['dashboard', 'cli', 'gitlab'],
    review_rules: ['dashboard', 'cli', 'gitlab'],
    include_history: ['dashboard', 'cli', 'gitlab'],
    scanners: ['dashboard', 'cli', 'gitlab'],
};

const scannerOptions = [
    { value: 'credentials', label: 'Credentials', description: 'Built-in exposed secret and credential checks' },
    { value: 'transport', label: 'Transport security', description: 'Built-in TLS and insecure transport checks' },
    { value: 'gitleaks', label: 'Gitleaks', description: 'External secret scanning · requires the gitleaks binary' },
    { value: 'semgrep', label: 'Semgrep', description: 'External static analysis (SAST) · requires the semgrep binary' },
    { value: 'osv', label: 'OSV-Scanner', description: 'External dependency vulnerabilities · requires the osv-scanner binary' },
    { value: 'trivy', label: 'Trivy', description: 'External container and IaC scanning · requires the trivy binary' },
    { value: 'checkov', label: 'Checkov', description: 'External infrastructure-as-code checks · requires the checkov binary' },
];

const groups = {
    Execution: {
        automatic_ai: 'Automatic AI review', automatic_security: 'Automatic security scan', every_mr: 'Review every merge request',
        target_branches: 'Selected target branches', mr_labels: 'Selected MR labels', review_depth: 'Review depth',
        frequency_minutes: 'Minimum interval in minutes', cli_allowed: 'Allow managed CLI reviews',
    },
    Destinations: { dashboard: 'Dashboard', gitlab: 'GitLab', cli: 'CLI sync' },
    'GitLab comments': { gitlab_ai: 'AI findings', gitlab_security: 'Security findings', gitlab_inline: 'Inline discussions', gitlab_summary: 'Summary comments' },
    'Review and model': {
        ai_profile: 'AI profile', allowed_profiles: 'Allowed profiles', review_rules: 'Review conventions',
        include_history: 'Use issue and discussion history', scanners: 'Security scanners',
    },
};

const lists = ['target_branches', 'mr_labels', 'allowed_profiles', 'scanners'];
const descriptions = {
    Execution: 'Choose when automatic reviews run and whether clones can bind to the workspace.',
    Destinations: 'Control where results are delivered. Each destination is independent.',
    'GitLab comments': 'Choose which findings and comment formats are posted when GitLab delivery is on.',
    'Review and model': 'Choose AI profiles, repository context, review conventions, and security scanners.',
};

function PolicyCheckbox({ name, selected, children }) {
    return <Checkbox name={name} defaultSelected={selected} className="policy-check">
        <Checkbox.Content><Checkbox.Control><Checkbox.Indicator /></Checkbox.Control>{children}</Checkbox.Content>
    </Checkbox>;
}

function effectiveLabel(value) {
    if (Array.isArray(value)) return value.join(', ') || 'None';
    if (typeof value === 'boolean') return value ? 'On' : 'Off';
    return String(value ?? '') || 'None';
}

function UsageBadges({ fields = [] }) {
    if (!fields.length) return null;
    return <span className="usage-badges" aria-label={`Applies to ${fields.map((id) => destinations[id][0]).join(', ')}`}>
        {fields.map((id) => {
            const [name, Icon] = destinations[id];
            return <span className={`usage-badge ${id}`} key={id} title={name}><Icon size={12} aria-hidden="true" />{name}</span>;
        })}
    </span>;
}

const booleanFields = ['automatic_ai', 'automatic_security', 'every_mr', 'cli_allowed', 'dashboard', 'gitlab', 'cli', 'gitlab_ai', 'gitlab_security', 'gitlab_inline', 'gitlab_summary', 'include_history'];
const choiceFields = ['review_depth', 'ai_profile'];

function PolicyField({ settingKey, label, value, policy, profiles = {}, canEdit, settings, branches = [], labels = [], inheritLabel = 'Inherit' }) {
    const effective = policy?.values?.[settingKey];
    const source = policy?.sources?.[settingKey];
    const hasOwnValue = value !== null && value !== undefined && value !== '' && !(Array.isArray(value) && value.length === 0);
    const initialMode = booleanFields.includes(settingKey)
        ? value === true ? 'on' : value === false ? 'off' : 'inherit'
        : hasOwnValue ? 'custom' : 'inherit';
    const [mode, setMode] = useState(initialMode);
    const ownValue = Array.isArray(value) ? value.join(', ') : value ?? '';
    const profileNames = [...new Set(['default', ...Object.keys(profiles), ...(value ? [String(value)] : [])])];
    const options = settingKey === 'scanners' ? scannerOptions
        : settingKey === 'allowed_profiles' ? Object.keys(profiles).map((name) => ({ value: name, label: name, description: profiles[name] }))
            : settingKey === 'target_branches' ? branches
                : settingKey === 'mr_labels' ? labels : [];

    function selectMode(keys) {
        const next = [...keys][0];
        if (next) setMode(String(next));
    }

    return <div className={`setting ${settingKey === 'review_rules' ? 'wide-setting' : ''}`}>
        <div className="setting-heading">
            <span className="setting-title">{label}</span>
            <UsageBadges fields={usage[settingKey]} />
        </div>
        {booleanFields.includes(settingKey)
            ? <>
                <ToggleButtonGroup className="policy-segments" selectionMode="single" selectedKeys={[mode]}
                    onSelectionChange={selectMode} isDisabled={!canEdit} aria-label={`${label} state`}>
                    <ToggleButton id="inherit">{inheritLabel}</ToggleButton>
                    <ToggleButton id="on">On</ToggleButton>
                    <ToggleButton id="off">Off</ToggleButton>
                </ToggleButtonGroup>
                <input type="hidden" name={settingKey} value={mode === 'on' ? 'true' : mode === 'off' ? 'false' : 'inherit'} disabled={!canEdit} />
            </>
            : choiceFields.includes(settingKey)
                ? <SelectField aria-label={label} name={settingKey} defaultValue={String(value ?? 'inherit')} isDisabled={!canEdit}
                    options={[
                        ['inherit', inheritLabel],
                        ...(settingKey === 'review_depth' ? ['compact', 'standard', 'deep'] : profileNames)
                            .map((choice) => [choice, profiles[choice] ? `${choice} · ${profiles[choice]}` : choice]),
                    ]} />
                : <>
                    <ToggleButtonGroup className="policy-segments" selectionMode="single" selectedKeys={[mode]}
                        onSelectionChange={selectMode} isDisabled={!canEdit} aria-label={`${label} source`}>
                        <ToggleButton id="inherit">{inheritLabel}</ToggleButton>
                        <ToggleButton id="custom">Custom</ToggleButton>
                    </ToggleButtonGroup>
                    {mode === 'custom' ? (settingKey === 'review_rules'
                        ? <TextArea aria-label={label} name={settingKey} rows={3} maxLength={2000} defaultValue={ownValue} disabled={!canEdit} />
                        : lists.includes(settingKey)
                            ? <MultiSelectField label={label} hideLabel name={settingKey} defaultValue={Array.isArray(value) ? value : []}
                                options={options} isDisabled={!canEdit} allowCustom={settingKey === 'target_branches' || settingKey === 'mr_labels'}
                                customLabel={settingKey === 'target_branches' ? 'Add a branch' : 'Add a label'}
                                placeholder={settingKey === 'scanners' ? 'Choose scanners' : settingKey === 'allowed_profiles' ? 'Choose profiles' : 'Choose values'}
                                hint={settingKey === 'scanners' ? 'External scanners run only when their binary is installed on the review host. Unavailable tools are reported per run. Clear all to disable scanning.' : undefined} />
                            : <TextInput aria-label={label} name={settingKey} type={settingKey === 'frequency_minutes' ? 'number' : 'text'}
                                min={0} max={1440} defaultValue={ownValue} disabled={!canEdit} />)
                        : <input type="hidden" name={settingKey} value="inherit" disabled={!canEdit} />}
                </>}
        {policy && <div className="setting-effective">
            <small>Effective: <strong>{effectiveLabel(effective)}</strong> · {source === 'default' ? 'default' : source === 'repository' ? 'set here' : `from ${source}`}</small>
            {policy.locked?.[settingKey] && <small><LockKeyhole size={12} aria-hidden="true" /> Locked by {policy.locked[settingKey]}</small>}
        </div>}
        {canEdit && <PolicyCheckbox name={`lock_${settingKey}`} selected={settings.locked_fields?.includes(settingKey)}>
            <span className="policy-lock"><LockKeyhole size={11} aria-hidden="true" /> Lock for lower scopes</span>
        </PolicyCheckbox>}
    </div>;
}

export function RepositoryDetailsForm({ path, repository, teams, defaultBranch, onSaved, editable }) {
    const [pending, setPending] = useState(false);
    const [error, setError] = useState('');
    const [saved, setSaved] = useState(false);
    const { name, target, team_id: teamId } = repository;
    const team = teamId == null ? 'unassigned' : String(teamId);

    async function submit(event) {
        event.preventDefault();
        if (!editable || pending) return;
        const fields = new FormData(event.currentTarget);
        const nextName = fields.get('name').trim();
        const nextTarget = fields.get('target').trim();
        const nextTeam = fields.get('team_id');
        const changes = {};
        if (nextName !== name) changes.name = nextName;
        if (nextTarget !== target) changes.target = nextTarget;
        if (nextTeam !== null && nextTeam !== team) changes.team_id = nextTeam === 'unassigned' ? null : Number(nextTeam);
        setPending(true);
        setError('');
        setSaved(false);
        try {
            await api(`${path}/settings`, { method: 'PATCH', body: changes });
            await onSaved();
            setSaved(true);
        } catch (failure) {
            setError(failure.message);
        } finally {
            setPending(false);
        }
    }

    return <Panel title="Repository details" description="Manage the repository name, target branch, and owning team."
        action={!editable && <Status value="viewer">Read only</Status>}>
        <form className="form-stack" key={JSON.stringify([name, target, team])} onSubmit={submit}>
            <div className="form-grid">
                <TextInput label="Repository name" name="name" defaultValue={name} maxLength={100} required disabled={!editable || pending} />
                <TextInput label="Target branch" name="target" defaultValue={target} maxLength={200} required disabled={!editable || pending}
                    hint={defaultBranch ? `Manual reviews compare against this branch. GitLab default: ${defaultBranch}.` : 'Manual reviews compare against this branch.'} />
                {teams ? <div className="form-stack">
                    <SelectField label="Owning team" name="team_id" defaultValue={team} isDisabled={pending}
                        options={[[ 'unassigned', 'Unassigned' ], ...teams.map(({ id, name }) => [String(id), name])]} />
                    <small className="fine-print">The owning team contributes access and review settings.</small>
                </div> : <TextInput label="Owning team" value={repository.team?.name ?? 'Unassigned'} disabled />}
            </div>
            {error && <Notice tone="danger">{error}</Notice>}
            {saved && <Notice tone="success">Repository details saved.</Notice>}
            {editable && <div className="actions"><Button type="submit" isDisabled={pending}><Save size={16} aria-hidden="true" />{pending ? 'Saving…' : 'Save details'}</Button></div>}
        </form>
    </Panel>;
}

export function PolicyForm({ path, scope, settings = {}, policy, profiles = {}, branches = [], labels = [], onSaved, editable = true }) {
    const [pending, setPending] = useState(false);
    const [error, setError] = useState('');
    const [saved, setSaved] = useState(false);
    const inheritedLock = (key) => policy?.locked?.[key] && policy.locked[key] !== scope;

    async function submit(event) {
        event.preventDefault();
        const fields = new FormData(event.currentTarget);
        const locked = new Set((settings.locked_fields ?? []).filter(inheritedLock));
        const changes = {};
        for (const key of Object.values(groups).flatMap(Object.keys)) {
            const entries = lists.includes(key) ? fields.getAll(`${key}[]`) : [];
            if (!fields.has(key) && entries.length === 0) continue;
            const value = fields.get(key);
            if (value === 'inherit') changes[key] = null;
            else if (lists.includes(key)) changes[key] = entries.map((entry) => entry.trim()).filter(Boolean);
            else if (key === 'frequency_minutes') changes[key] = value === '' ? null : Number(value);
            else if (key === 'review_rules') changes[key] = value ?? '';
            else if (value === 'true' || value === 'false') changes[key] = value === 'true';
            else changes[key] = value;
            if (fields.has(`lock_${key}`)) locked.add(key);
        }
        changes.locked_fields = [...locked];
        setPending(true);
        setError('');
        setSaved(false);
        try {
            await api(`${path}/settings`, { method: 'PATCH', body: changes });
            await onSaved();
            setSaved(true);
        } catch (failure) {
            setError(failure.message);
        } finally {
            setPending(false);
        }
    }

    return <Panel title="Review settings" description="Defaults inherit from organization to team to repository. Locked settings cannot be changed at a lower scope."
        action={!editable && <Status value="viewer">Read only</Status>}>
        <form className="form-stack" key={JSON.stringify(settings)} onSubmit={submit}>
            <p className="fine-print policy-legend">Badges show where a setting applies. <strong>{scope === 'organization' ? 'Default' : 'Inherit'}</strong> {scope === 'organization' ? 'uses built-in values' : 'keeps the parent value'}; <strong>On/Off</strong> or <strong>Custom</strong> overrides it at this scope.</p>
            {Object.entries(groups).map(([group, fields], index) => <Collapsible className="policy-group" key={group} defaultExpanded={index === 0}
                title={<span><strong>{group}</strong><small>{descriptions[group]}</small></span>}>
                <div className="settings-grid">
                    {Object.entries(fields).map(([key, label]) => <PolicyField key={key} settingKey={key} label={label} value={settings[key]}
                        policy={policy} profiles={profiles} canEdit={editable && !inheritedLock(key)} settings={settings}
                        branches={branches} labels={labels} inheritLabel={scope === 'organization' ? 'Default' : 'Inherit'} />)}
                </div>
                {group === 'Execution' && <>
                    <p className="fine-print">Review depth controls the evidence that fits in each AI pass. All depths search the repository and review eligible diff batches.</p>
                    <p className="fine-print">With every-MR coverage off, choose one or more target branches or labels in the fields above.</p>
                </>}
                {group === 'GitLab comments' && policy && !policy.values.gitlab && <Notice tone="warning">
                    GitLab delivery is off. These comment settings take effect when <strong>GitLab</strong> is turned on under Destinations.
                </Notice>}
            </Collapsible>)}
            {error && <Notice tone="danger">{error}</Notice>}
            {saved && <Notice tone="success">Settings saved.</Notice>}
            {editable && <div className="actions"><Button type="submit" isDisabled={pending}><Save size={16} aria-hidden="true" />{pending ? 'Saving…' : 'Save settings'}</Button></div>}
        </form>
    </Panel>;
}

export function MembersPanel({ path }) {
    const { data: members, error: loadError, pending, refresh } = useResource(`${path}/members`);
    const [error, setError] = useState('');
    const [busy, setBusy] = useState(false);
    const [message, setMessage] = useState('');

    async function change(event, member) {
        event?.preventDefault();
        setError('');
        setMessage('');
        setBusy(true);
        const form = event?.currentTarget;
        try {
            if (member) await api(`${path}/members/${member.id}`, { method: 'DELETE' });
            else await api(`${path}/members`, { method: 'POST', body: Object.fromEntries(new FormData(form)) });
            form?.reset();
            await refresh();
            setMessage(member ? 'Access revoked.' : 'Member access saved.');
        } catch (failure) {
            setError(failure.message);
        } finally {
            setBusy(false);
        }
    }

    return <Panel title="Members" description="Grant or update access for an existing CodeAdvisor account at this scope.">
        {pending && !members && <Loading>Loading members…</Loading>}
        {loadError && <Notice tone="danger">{loadError}</Notice>}
        {members && (members.length > 0 ? <ul className="record-list">{members.map((member) => <li key={member.id}>
            <span className="row-name"><strong>{member.name}</strong><small>{member.email}</small></span><Status value={member.role} />
            <Button variant="danger-soft" size="sm" isDisabled={busy} aria-label={`Revoke access for ${member.email}`} onPress={() => change(null, member)}>Revoke</Button>
        </li>)}</ul> : <p className="subtle">No member grants at this scope.</p>)}
        <form className="filter-row" onSubmit={change}>
            <TextInput label="Account email" type="email" name="email" required />
            <SelectField label="Role" name="role" defaultValue="viewer" options={[
                ['viewer', 'Viewer'], ['reviewer', 'Reviewer'], ['admin', 'Administrator'],
            ]} />
            <Button type="submit" isDisabled={busy}>Save access</Button>
        </form>
        <p className="fine-print">Viewers can read results. Reviewers can run reviews and triage issues. Administrators can manage settings and access.</p>
        {error && <Notice tone="danger">{error}</Notice>}
        {message && <Notice tone="success">{message}</Notice>}
    </Panel>;
}

export function ApiKeysPanel() {
    const { data: keys, error: loadError, pending, refresh } = useResource('/api-keys');
    const [error, setError] = useState('');
    const [busy, setBusy] = useState(false);
    const [created, setCreated] = useState(null);

    async function create(event) {
        event.preventDefault();
        setError('');
        setBusy(true);
        const form = event.currentTarget;
        try {
            setCreated(await api('/api-keys', { method: 'POST', body: Object.fromEntries(new FormData(form)) }));
            form.reset();
            await refresh();
        } catch (failure) {
            setError(failure.message);
        } finally {
            setBusy(false);
        }
    }

    async function revoke(key) {
        setError('');
        setBusy(true);
        try {
            await api(`/api-keys/${key.id}`, { method: 'DELETE' });
            if (created?.key?.id === key.id) setCreated(null);
            await refresh();
        } catch (failure) {
            setError(failure.message);
        } finally {
            setBusy(false);
        }
    }

    const mcpUrl = `${window.location.origin}/mcp`;
    return <Panel title="API keys" description="Create scoped API keys for AI agents and scripts. Each key acts as your account and is limited to repositories and actions you can access.">
        <p className="fine-print">Send keys only in the <code>X-API-Key</code> or <code>Authorization: Bearer</code> header to <code>/mcp</code> or <code>/api/v1</code>. Query-string tokens are rejected. Keys are stored hashed and shown once.</p>
        {created && <Notice tone="warning" title="Copy this API key now">
            <p>This key will not be shown again.</p>
            <div className="secret-box"><strong>{created.key.name}</strong><p className="code-block">{created.token}</p></div>
            <p className="fine-print">MCP endpoint: <code>{mcpUrl}</code></p>
            <pre className="code-block">{JSON.stringify({ mcpServers: { codeadvisor: { type: 'http', url: mcpUrl, headers: { 'X-API-Key': created.token } } } }, null, 2)}</pre>
        </Notice>}
        {pending && !keys && <Loading>Loading API keys…</Loading>}
        {loadError && <Notice tone="danger">{loadError}</Notice>}
        {keys && (keys.length > 0 ? <ul className="record-list">{keys.map((key) => <li key={key.id}>
            <span className="row-name"><strong>{key.name}</strong><small>{key.scope === 'write' ? 'Read and write' : 'Read only'} · expires {date(key.expires_at)}{key.expired ? ' (expired)' : ''} · last used {key.last_used_at ? date(key.last_used_at) : 'never'}</small></span>
            <Status value={key.expired ? 'expired' : 'active'}>{key.expired ? 'Expired' : 'Active'}</Status>
            <Button variant="danger-soft" size="sm" isDisabled={busy} aria-label={`Revoke ${key.name}`} onPress={() => revoke(key)}>Revoke</Button>
        </li>)}</ul> : <p className="subtle">No API keys yet.</p>)}
        <form className="filter-row" onSubmit={create} key={created?.key?.id ?? 'form'}>
            <TextInput label="Key name" name="name" maxLength={100} placeholder="Claude Desktop" required disabled={busy} />
            <SelectField label="Access" name="scope" defaultValue="read" options={[
                ['read', 'Read only'], ['write', 'Read and write (reviews and issue updates)'],
            ]} />
            <TextInput label="Expires" type="date" name="expires_at" required disabled={busy}
                min={new Date(Date.now() + 86400000).toISOString().slice(0, 10)} />
            <Button type="submit" isDisabled={busy}>{busy ? 'Working…' : 'Create API key'}</Button>
        </form>
        <p className="fine-print">Write access can queue reviews, update issues, and post GitLab comments where your role allows it. Key, member, and integration administration stays in the web session.</p>
        {error && <Notice tone="danger">{error}</Notice>}
    </Panel>;
}
