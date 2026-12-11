import { render } from 'preact';
import { useEffect, useState } from 'preact/hooks';
import { Button, Card } from '@heroui/react';
import { ArrowRight, GitMerge, ShieldCheck, Terminal } from 'lucide-preact';
import { api } from './api';
import { Brand } from './brand';
import { ThemeSelect } from './theme';
import { Loading, Notice, ReviewArtwork, TextInput } from './ui';
import { Workspace } from './workspace';
import '@fontsource-variable/inter';
import '@fontsource-variable/space-grotesk';
import '../css/app.css';

function AuthForm({ onSignIn }) {
    const [register, setRegister] = useState(() => new URLSearchParams(window.location.search).get('signup') === '1');
    const [pending, setPending] = useState(false);
    const [error, setError] = useState('');

    async function submit(event) {
        event.preventDefault();
        const body = Object.fromEntries(new FormData(event.currentTarget));
        setError('');
        setPending(true);
        try {
            const session = await api(`/session/${register ? 'register' : 'login'}`, { method: 'POST', body });
            const url = new URL(window.location.href);
            if (url.searchParams.has('signup')) {
                url.searchParams.delete('signup');
                window.history.replaceState(window.history.state, '', url);
            }
            onSignIn(session.user);
        } catch (failure) {
            setError(failure.message);
        } finally {
            setPending(false);
        }
    }

    return <main className="auth-layout">
        <div className="auth-content">
            <header className="auth-header"><Brand href="/" /><ThemeSelect /></header>
            <Card className="auth-card">
                <Card.Header><h1>{register ? 'Create your account' : 'Welcome back'}</h1>
                    <p>{register ? 'Set up your workspace and start reviewing code.' : 'Sign in to your code review workspace.'}</p></Card.Header>
                <Card.Content>
                    <form className="auth-form" onSubmit={submit}>
                        {register && <TextInput label="Name" name="name" autoComplete="name" maxLength={100} required />}
                        <TextInput label="Email" name="email" type="email" placeholder="you@example.com" autoComplete="username" required />
                        <TextInput label="Password" name="password" type="password" autoComplete={register ? 'new-password' : 'current-password'}
                            minLength={register ? 12 : undefined} maxLength={72} hint={register ? 'Use at least 12 characters.' : undefined} required />
                        {error && <Notice tone="danger">{error}</Notice>}
                        <Button type="submit" isDisabled={pending} size="lg" fullWidth>
                            {pending ? 'Please wait…' : register ? 'Create account' : 'Sign in'}<ArrowRight size={16} aria-hidden="true" />
                        </Button>
                    </form>
                    <div className="auth-switch"><span>{register ? 'Already have an account?' : 'New to CodeAdvisor?'}</span>
                        <Button variant="ghost" size="sm" isDisabled={pending} onPress={() => { setRegister(!register); setError(''); }}>
                            {register ? 'Sign in' : 'Create an account'}
                        </Button></div>
                </Card.Content>
            </Card>
        </div>
        <section className="auth-feature" aria-label="What CodeAdvisor does">
            <div className="auth-feature-content">
                <span className="hero-kicker"><span /> YOUR CODE REVIEW WORKSPACE</span>
                <h2>See the whole change.</h2>
                <p>Review with repository context, catch security issues, and track fixes from first finding to verified resolution.</p>
                <ReviewArtwork />
                <div className="auth-capabilities">
                    <span><GitMerge size={16} aria-hidden="true" /> GitLab reviews</span>
                    <span><ShieldCheck size={16} aria-hidden="true" /> Security scans</span>
                    <span><Terminal size={16} aria-hidden="true" /> Local CLI</span>
                </div>
            </div>
        </section>
    </main>;
}

function App() {
    const [user, setUser] = useState(undefined);
    const [error, setError] = useState('');
    useEffect(() => {
        api('/session').then((session) => setUser(session.user)).catch((failure) => setError(failure.message));
    }, []);

    async function signOut() {
        try {
            await api('/session/logout', { method: 'POST', body: {} });
            setUser(null);
            setError('');
        } catch (failure) {
            setError(failure.message);
        }
    }

    if (user) return <Workspace user={user} error={error} onSignOut={signOut} />;
    if (user === null) return <AuthForm onSignIn={setUser} />;
    return <main className="app-loading">
        <Brand href="/" />
        {error ? <Notice tone="danger">{error}</Notice> : <Loading>Opening workspace…</Loading>}
    </main>;
}

render(<App />, document.getElementById('codeadvisor'));
