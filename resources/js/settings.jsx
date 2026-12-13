import { useState } from 'preact/hooks';
import { Button, Checkbox, TextArea } from '@heroui/react';
import { LockKeyhole, Save } from 'lucide-preact';
import { api, useResource } from './api';
import { Collapsible, Loading, Notice, Panel, SelectField, Status, TextInput } from './ui';

const groups = {
    Execution: {
        automatic_ai: 'Automatic AI review', automatic_security: 'Automatic security scan', every_mr: 'Review every merge request',
        target_branches: 'Selected target branches', mr_labels: 'Selected MR labels', review_depth: 'Review depth',
        frequency_minutes: 'Minimum interval in minutes', cli_allowed: 'Allow managed CLI reviews',
    },
    Destinations: { dashboard: 'Dashboard', gitlab: 'GitLab', cli: 'CLI' },
    'GitLab comments': { gitlab_ai: 'AI findings', gitlab_security: 'Security findings', gitlab_inline: 'Inline discussions', gitlab_summary: 'Summary comments' },
    'Review and model': {
        ai_profile: 'AI profile', allowed_profiles: 'Allowed profiles', review_rules: 'Review conventions',
        include_history: 'Use issue and discussion history', scanners: 'Security scanners',
    },
};

const lists = ['target_branches', 'mr_labels', 'allowed_profiles', 'scanners'];
const strings = ['review_rules', 'frequency_minutes', ...lists];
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

export function PolicyForm({ path, scope, settings = {}, policy, profiles = {}, onSaved, editable = true }) {
    const [pending, setPending] = useState(false);
    const [error, setError] = useState('');
    const [saved, setSaved] = useState(false);
    const inheritedLock = (key) => policy?.locked?.[key] && policy.locked[key] !== scope;

    async function submit(event) {
        event.preventDefault();
        const fields = new FormData(event.currentTarget);
        const changes = { locked_fields: (settings.locked_fields ?? []).filter(inheritedLock) };
        for (const key of Object.values(groups).flatMap(Object.keys)) {
            if (!fields.has(key) && !fields.has(`override_${key}`)) continue;
            const value = fields.get(key);
            if (strings.includes(key) && !fields.has(`override_${key}`)) changes[key] = null;
            else if (lists.includes(key)) changes[key] = value.split(',').map((entry) => entry.trim()).filter(Boolean);
            else if (key === 'frequency_minutes') changes[key] = Number(value);
            else if (key === 'review_rules') changes[key] = value ?? '';
            else changes[key] = value === 'inherit' ? null : value === 'true' ? true : value === 'false' ? false : value;
            if (fields.has(`lock_${key}`)) changes.locked_fields.push(key);
        }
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

    const names = [...new Set(['default', ...Object.keys(profiles), ...(settings.ai_profile ? [settings.ai_profile] : [])])];
    return <Panel title="Review settings" description="Defaults inherit from organization to team to repository. Locked settings cannot be changed at a lower scope."
        action={!editable && <Status value="viewer">Read only</Status>}>
        <form className="form-stack" key={JSON.stringify(settings)} onSubmit={submit}>
            {Object.entries(groups).map(([group, fields], index) => <Collapsible className="policy-group" key={group} defaultExpanded={index === 0}
                title={<span><strong>{group}</strong><small>{descriptions[group]}</small></span>}>
                <div className="settings-grid">
                    {Object.entries(fields).map(([key, label]) => {
                        const value = settings[key];
                        const effective = policy?.values[key];
                        const canEdit = editable && !inheritedLock(key);
                        const choices = key === 'review_depth' ? ['compact', 'standard', 'deep'] : key === 'ai_profile' ? names : ['true', 'false'];
                        const fieldValue = Array.isArray(value) ? value.join(', ') : value ?? '';
                        return <div className={`setting ${key === 'review_rules' ? 'wide-setting' : ''}`} key={key}>
                            {key === 'review_rules' ? <label className="field"><span>{label}</span><TextArea name={key} rows={3} maxLength={2000} defaultValue={fieldValue} disabled={!canEdit} /></label>
                                : strings.includes(key) ? <TextInput label={label} name={key} type={key === 'frequency_minutes' ? 'number' : 'text'} min={0} max={1440}
                                    placeholder={key === 'scanners' ? 'credentials, transport, gitleaks, semgrep, osv, trivy, checkov' : undefined} defaultValue={fieldValue} disabled={!canEdit} />
                                    : <SelectField label={label} name={key} defaultValue={String(value ?? 'inherit')} isDisabled={!canEdit}
                                        options={[
                                            ['inherit', 'Inherit'],
                                            ...choices.map((choice) => [choice, choice === 'true' ? 'On' : choice === 'false' ? 'Off' : profiles[choice] ? `${choice} · ${profiles[choice]}` : choice]),
                                        ]} />}
                            {policy && <div className="setting-effective"><small>Effective: <strong>{effectiveLabel(effective)}</strong> · {policy.sources[key]}</small>
                                {policy.locked?.[key] && <small><LockKeyhole size={12} aria-hidden="true" /> Locked by {policy.locked[key]}</small>}</div>}
                            {strings.includes(key) && canEdit && <PolicyCheckbox name={`override_${key}`} selected={value != null}>Override inherited value</PolicyCheckbox>}
                            {canEdit && <PolicyCheckbox name={`lock_${key}`} selected={settings.locked_fields?.includes(key)}>Lock at this scope</PolicyCheckbox>}
                        </div>;
                    })}
                </div>
                {group === 'Execution' && <>
                    <p className="fine-print">Review depth controls the evidence that fits in each AI pass. All depths search the repository and review eligible diff batches.</p>
                    <p className="fine-print">With every-MR coverage off, enter one or more target branches or labels separated by commas.</p>
                </>}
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
