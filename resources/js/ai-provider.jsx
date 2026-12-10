import { useState } from 'preact/hooks';
import { Button } from '@heroui/react';
import { api } from './api';
import { Dialog, Notice, Panel, SelectField, Status, TextInput } from './ui';

const providers = {
    openai: { label: 'OpenAI / compatible', model: 'gpt-4.1-mini', keys: 'https://platform.openai.com/api-keys' },
    anthropic: { label: 'Anthropic (Claude)', model: 'claude-haiku-4-5', keys: 'https://platform.claude.com/settings/keys' },
};

export function AiProviderPanel({ path, organization, onSaved }) {
    const configured = organization.ai_provider;
    const [provider, setProvider] = useState(configured ?? 'openai');
    const [pending, setPending] = useState(false);
    const [confirm, setConfirm] = useState(false);
    const [error, setError] = useState('');
    const [message, setMessage] = useState('');

    async function change(event) {
        event?.preventDefault();
        const form = event?.currentTarget;
        setError('');
        setMessage('');
        setPending(true);
        try {
            if (form) {
                const fields = Object.fromEntries(new FormData(form));
                await api(`${path}/ai-provider`, { method: 'PUT', body: { ...fields, provider } });
                form.elements.namedItem('api_key').value = '';
            } else {
                await api(`${path}/ai-provider`, { method: 'DELETE' });
                setConfirm(false);
            }
            await onSaved();
            setMessage(form ? 'AI provider saved.' : 'Workspace API key removed.');
        } catch (failure) {
            setError(failure.message);
        } finally {
            setPending(false);
        }
    }

    const details = providers[provider];
    const model = provider === configured ? organization.ai_model : details.model;
    const baseUrl = configured === 'openai' ? organization.ai_base_url ?? '' : '';
    return <Panel title="AI providers" description="Add an API key for this workspace. AI reviews send relevant code to the selected provider and use your provider account."
        action={<Status value={configured ? 'connected' : 'disconnected'}>{configured ? 'Key saved' : 'No workspace key'}</Status>}>
        {configured && <p className="subtle">Current provider: <strong>{configured === 'openai' ? (baseUrl ? 'OpenAI-compatible' : 'OpenAI') : providers[configured].label}</strong> · <code>{organization.ai_model}</code></p>}
        <form className="form-stack" onSubmit={change}>
            <div className="form-grid">
                <SelectField label="Provider" value={provider} onChange={setProvider} isDisabled={pending}
                    options={Object.entries(providers).map(([id, details]) => [id, details.label])} />
                <TextInput key={`${provider}/${model}`} label="Model ID" name="model" defaultValue={model} maxLength={150}
                    autoComplete="off" autoCapitalize="none" spellCheck={false} disabled={pending} required />
            </div>
            {provider === 'openai' && <TextInput key={baseUrl} label="Provider base URL (optional)" name="base_url" defaultValue={baseUrl}
                placeholder="https://api.example.com/v1" hint="Leave blank for OpenAI. For a compatible provider, use its public HTTPS base URL before /chat/completions."
                inputMode="url" autoComplete="off" autoCapitalize="none" spellCheck={false} maxLength={500} disabled={pending} />}
            <TextInput key={provider} label="API key" name="api_key" type="password" autoComplete="new-password" maxLength={1024} disabled={pending} required />
            <p className="fine-print">Use a key from your provider. The saved key is encrypted and stays hidden. <a href={details.keys} target="_blank" rel="noreferrer">Get a key for {provider === 'openai' ? 'OpenAI' : 'Claude'}</a>.</p>
            {error && !confirm && <Notice tone="danger">{error}</Notice>}
            {message && <Notice tone="success">{message}</Notice>}
            <div className="actions">
                <Button type="submit" isDisabled={pending}>{pending && !confirm ? 'Saving…' : 'Save provider'}</Button>
                {configured && <Button type="button" variant="danger-soft" isDisabled={pending} onPress={() => { setError(''); setConfirm(true); }}>Remove key</Button>}
            </div>
        </form>
        {confirm && <Dialog open title="Remove workspace API key?" description="Future AI reviews will no longer use this key. Your review history and security scans are unaffected."
            busy={pending} onOpenChange={(open) => !open && setConfirm(false)}>
            {error && <Notice tone="danger">{error}</Notice>}
            <div className="dialog-actions">
                <Button variant="outline" isDisabled={pending} onPress={() => setConfirm(false)}>Cancel</Button>
                <Button variant="danger" isDisabled={pending} onPress={() => change()}>{pending ? 'Removing…' : 'Remove key'}</Button>
            </div>
        </Dialog>}
    </Panel>;
}
