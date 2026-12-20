import { useState } from 'preact/hooks';
import { Avatar, Button, Drawer } from '@heroui/react';
import { BarChart3, FolderGit2, LayoutGrid, LogOut, Menu, Plus, Settings2, Users } from 'lucide-preact';
import { AiProviderPanel } from './ai-provider';
import { Analytics } from './analytics';
import { api, useResource } from './api';
import { Brand } from './brand';
import { useWorkspaceLocation, workspaceUrl } from './navigation';
import { RepositoryDirectory, ReviewMethods, ScopeOverview, Welcome } from './overview';
import { Repository } from './repository';
import { ApiKeysPanel, MembersPanel, PolicyForm } from './settings';
import { ThemeSelect } from './theme';
import { Breadcrumbs, Dialog, EmptyState, Loading, Notice, PageHeader, Panel, renderEscapeDismiss, SelectField, TextInput } from './ui';

const pages = {
    overview: ['Overview', LayoutGrid], repositories: ['Repositories', FolderGit2],
    analytics: ['Analytics', BarChart3], settings: ['Workspace settings', Settings2],
};

function CreateDialog({ kind, organization, teamId, onCreated, onClose }) {
    const [error, setError] = useState('');
    const [pending, setPending] = useState(false);
    const descriptions = {
        organization: 'An organization keeps your teams, repositories, and review policies together.',
        team: 'Teams group repositories and can set their own access and review policies.',
        repository: 'Create an entry for your code. You can connect GitLab or attach a Git clone in the next step.',
    };

    async function submit(event) {
        event.preventDefault();
        const body = Object.fromEntries(new FormData(event.currentTarget));
        const scope = organization ? `/organizations/${organization.id}` : '';
        const path = { organization: '/organizations', team: `${scope}/teams`, repository: `${scope}/repositories` }[kind];
        if (kind === 'repository') body.team_id = Number(body.team_id) || null;
        setPending(true);
        setError('');
        try {
            await onCreated(await api(path, { method: 'POST', body }));
        } catch (failure) {
            setError(failure.message);
        } finally {
            setPending(false);
        }
    }

    const name = kind[0].toUpperCase() + kind.slice(1);
    return <Dialog open title={`Create ${kind === 'organization' ? 'an' : 'a'} ${kind}`} description={descriptions[kind]} busy={pending} onOpenChange={(open) => !open && onClose()}>
        <form className="form-stack" onSubmit={submit}>
            <TextInput label={`${name} name`} name="name" maxLength={100} autoFocus required />
            {kind === 'repository' && <div className="form-grid">
                <TextInput label="Target branch" name="target" defaultValue="main" maxLength={200} hint="The branch you normally merge into." required />
                <SelectField label="Owning team" name="team_id" defaultValue={teamId ? String(teamId) : 'unassigned'}
                    options={[[ 'unassigned', 'Unassigned' ], ...organization.teams.map((team) => [String(team.id), team.name])]} />
            </div>}
            {error && <Notice tone="danger">{error}</Notice>}
            <div className="dialog-actions">
                <Button variant="outline" isDisabled={pending} onPress={onClose}>Cancel</Button>
                <Button type="submit" isDisabled={pending}>{pending ? 'Creating…' : `Create ${kind}`}</Button>
            </div>
        </form>
    </Dialog>;
}

function WorkspaceNav({ organizations, organization, team, repository, page, onCreate, onNavigate }) {
    const link = (page) => workspaceUrl(organization.id, { page });
    return <div className="sidebar-content">
        <div className="workspace-switch">
            <span className="sidebar-label">WORKSPACE</span>
            {organization && <SelectField aria-label="Organization" className="switch-control" value={organization.id}
                leading={<span className="org-avatar" aria-hidden="true">{organization.name.slice(0, 1).toUpperCase()}</span>}
                options={organizations.map((org) => [org.id, org.name])} onChange={(id) => {
                    window.location.hash = workspaceUrl(id); onNavigate?.();
                }} />}
            <Button variant="ghost" size="sm" className="add-workspace" onPress={() => onCreate('organization')}><Plus size={15} aria-hidden="true" /> New organization</Button>
        </div>
        {organization && <nav aria-label="Workspace" className="workspace-nav">
            <span className="sidebar-label">GENERAL</span>
            {Object.entries(pages).filter(([id]) => id !== 'settings' || organization.role).map(([id, [name, Icon]]) => <a key={id} className="nav-link"
                href={link(id)} aria-current={!repository && !team && id === page ? 'page' : undefined} onClick={onNavigate}>
                <Icon size={17} aria-hidden="true" />{name}
            </a>)}
            <div className="sidebar-group">
                <span className="sidebar-label">TEAMS</span>
                {organization.role === 'admin' && <Button variant="ghost" size="sm" isIconOnly aria-label="Add team" onPress={() => onCreate('team')}><Plus size={17} /></Button>}
            </div>
            {organization.teams.length > 0 ? organization.teams.map((item) => <a key={item.id} className="nav-link sub-link"
                href={workspaceUrl(organization.id, { team: item.id })} aria-current={team?.id === item.id && !repository ? 'page' : undefined} onClick={onNavigate}>
                <Users size={16} aria-hidden="true" />{item.name}
            </a>) : <p className="sidebar-empty">No teams yet</p>}
            <div className="sidebar-group">
                <span className="sidebar-label">REPOSITORIES</span>
                {organization.role === 'admin' && <Button variant="ghost" size="sm" isIconOnly aria-label="Add repository" onPress={() => onCreate('repository')}><Plus size={17} /></Button>}
            </div>
            {organization.repositories.slice(0, 8).map((item) => <a key={item.id} className="nav-link sub-link" href={workspaceUrl(organization.id, { repository: item.id })}
                aria-current={repository?.id === item.id ? 'page' : undefined} onClick={onNavigate}>
                <FolderGit2 size={16} aria-hidden="true" /><span>{item.name}</span><i className={`source-dot ${item.source_ready ? 'ready' : ''}`} aria-hidden="true" />
            </a>)}
            {organization.repositories.length > 8 && <a className="nav-link sub-link" href={link('repositories')} onClick={onNavigate}>View all repositories</a>}
            {organization.repositories.length === 0 && <p className="sidebar-empty">No repositories yet</p>}
        </nav>}
    </div>;
}

function ScopePage({ page, organization, team, onCreate, refresh }) {
    const repositories = organization.repositories.filter((repo) => !team || repo.team_id === team.id);
    const record = team ?? organization;
    const orgPath = `/organizations/${organization.id}`;
    const scopePath = team ? `${orgPath}/teams/${team.id}` : orgPath;
    const titles = {
        overview: [team ? `${team.name} overview` : 'Overview', 'See what’s running, what needs attention, and where to start.'],
        repositories: ['Repositories', 'Browse Git sources and open a repository to run a review.'],
        analytics: ['Analytics', 'Understand review coverage and how issues change over time.'],
        settings: [team ? 'Team settings' : 'Workspace settings', `Manage review defaults and access for ${record.name}.`],
    };
    const [title, description] = titles[page];
    const onAdd = organization.role === 'admin' ? () => onCreate('repository') : undefined;
    return <>
        <PageHeader title={title} description={description}>
            {onAdd && ['overview', 'repositories'].includes(page) && <Button onPress={onAdd}><Plus size={16} aria-hidden="true" /> Add repository</Button>}
        </PageHeader>
        {team && <nav aria-label="Team navigation" className="scope-tabs">
            {Object.entries(pages).filter(([id]) => id !== 'settings' || team.role).map(([id, [name]]) => <a key={id}
                href={workspaceUrl(organization.id, { team: team.id, page: id })} aria-current={id === page ? 'page' : undefined}>{id === 'settings' ? 'Settings' : name}</a>)}
        </nav>}
        {page === 'overview' && <ScopeOverview organization={organization} team={team} repositories={repositories} onAdd={onAdd} />}
        {page === 'repositories' && <RepositoryDirectory organization={organization} repositories={repositories} onAdd={onAdd} />}
        {page === 'analytics' && <Analytics path={orgPath} team={team?.id} repositories={repositories} mergeRequestUrl={(id, iid) =>
            workspaceUrl(organization.id, { repository: id, page: 'merge-requests', detail: iid })} />}
        {page === 'settings' && (record.role ? <>
            {!team && organization.role === 'admin' && <AiProviderPanel path={orgPath} organization={organization} onSaved={refresh} />}
            <PolicyForm path={scopePath} scope={team ? 'team' : 'organization'} settings={record.settings ?? {}}
                policy={record.policy} profiles={organization.ai_profiles} onSaved={refresh} editable={record.role === 'admin'} />
            {!team && <ApiKeysPanel />}
            {record.role === 'admin' && <MembersPanel path={scopePath} />}
        </> : <Panel><EmptyState icon={Settings2} title="Scope settings aren’t available">Open a repository to see the settings you have access to.</EmptyState></Panel>)}
    </>;
}

export function Workspace({ user, onSignOut, error }) {
    const { data, error: workspaceError, pending, refresh } = useResource('/organizations');
    const route = useWorkspaceLocation();
    const [creating, setCreating] = useState(null);
    const [menuOpen, setMenuOpen] = useState(false);
    const organizations = data ?? [];
    const organization = route.organization ? organizations.find(({ id }) => id === route.organization) : organizations[0];
    const team = organization?.teams.find(({ id }) => id === route.team);
    const repository = organization?.repositories.find(({ id }) => id === route.repository);
    const unavailable = Boolean((route.organization && !organization) || (route.team && !team) || (route.repository && !repository));
    const page = Object.hasOwn(pages, route.page) ? route.page : 'overview';
    const home = organizations.length ? workspaceUrl(organization?.id ?? organizations[0].id) : '#/';
    const initials = user.name.trim().split(/\s+/).slice(0, 2).map((part) => part[0]).join('').toUpperCase();
    const breadcrumbs = !organization ? [['Workspace']] : [
        [organization.name, home],
        ...(team ? [[team.name, workspaceUrl(organization.id, { team: team.id })]] : []),
        ...(repository ? [['Repositories', workspaceUrl(organization.id, { page: 'repositories' })], [repository.name]] : [[pages[page][0]]]),
    ];

    function create(kind) {
        setMenuOpen(false);
        setCreating(kind);
    }

    async function created(record) {
        const destination = {
            organization: () => workspaceUrl(record.id),
            team: () => workspaceUrl(organization.id, { team: record.id }),
            repository: () => workspaceUrl(organization.id, { repository: record.id, page: 'integrations' }),
        }[creating]();
        await refresh();
        setCreating(null);
        window.location.hash = destination;
    }

    const navProps = { organizations, organization, team, repository, page, onCreate: create };
    return <div className="workspace">
        <a className="skip-link" href="#main-content" onClick={(event) => {
            event.preventDefault(); document.getElementById('main-content')?.focus();
        }}>Skip to content</a>
        <aside className="sidebar" aria-label="Workspace navigation"><div className="sidebar-brand"><Brand href={home} /></div>
            <WorkspaceNav {...navProps} />
            <div className="sidebar-footer"><span className="footer-indicator" /> Review workspace</div>
        </aside>
        <div className="workspace-content">
            <header className="topbar">
                <div className="mobile-topbar">
                    <Button variant="ghost" isIconOnly aria-label="Open workspace navigation" aria-expanded={menuOpen} onPress={() => setMenuOpen(true)}><Menu size={20} /></Button>
                    <Brand href={home} />
                </div>
                <Breadcrumbs items={breadcrumbs} />
                <div className="user-menu">
                    <ThemeSelect />
                    <Avatar size="sm" className="user-avatar" aria-hidden="true"><Avatar.Fallback>{initials}</Avatar.Fallback></Avatar>
                    <span className="account-name">{user.name}</span>
                    <Button variant="ghost" size="sm" isIconOnly onPress={onSignOut} aria-label="Sign out" title="Sign out"><LogOut size={17} /></Button>
                </div>
            </header>
            <main id="main-content" className="workspace-main" tabIndex={-1}>
                {error && <Notice tone="danger">{error}</Notice>}
                {workspaceError && <Notice tone="danger" title={workspaceError}><Button size="sm" variant="ghost" onPress={refresh}>Retry</Button></Notice>}
                {!data ? pending && <Loading>Loading workspace…</Loading> : unavailable ? <Panel>
                    <EmptyState icon={FolderGit2} title="This workspace page is unavailable" action={<a className="action-link" href={home}>Back to workspace</a>}>
                        The organization, team, or repository may have changed, or you may no longer have access.
                    </EmptyState>
                </Panel> : repository ? <Repository key={repository.id} repository={repository} organization={organization}
                    page={route.page} detail={route.detail} reloadWorkspace={refresh} /> : organization ?
                    <ScopePage key={`${organization.id}/${team?.id ?? ''}/${page}`} page={page} organization={organization} team={team} onCreate={create} refresh={refresh} /> : <>
                        <PageHeader title="Welcome to CodeAdvisor" description="Set up a workspace for your first review." />
                        <Welcome onCreate={() => create('organization')} /><ReviewMethods />
                    </>}
            </main>
        </div>
        <Drawer.Backdrop isOpen={menuOpen} onOpenChange={setMenuOpen}>
            <Drawer.Content placement="left" className="navigation-drawer">
                <Drawer.Dialog render={renderEscapeDismiss(() => setMenuOpen(false))}>
                    <Drawer.Header><Drawer.Heading>Workspace navigation</Drawer.Heading><Drawer.CloseTrigger aria-label="Close navigation" /></Drawer.Header>
                    <Drawer.Body><WorkspaceNav {...navProps} onNavigate={() => setMenuOpen(false)} /></Drawer.Body>
                </Drawer.Dialog>
            </Drawer.Content>
        </Drawer.Backdrop>
        {creating && <CreateDialog key={creating} kind={creating} organization={organization} teamId={team?.id}
            onClose={() => setCreating(null)} onCreated={created} />}
    </div>;
}
