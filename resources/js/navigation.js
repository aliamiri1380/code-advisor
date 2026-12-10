import { useEffect, useState } from 'preact/hooks';

export function workspaceUrl(organization, { team, repository, page = 'overview', detail } = {}) {
    let path = `#/organizations/${organization}`;
    if (repository) path += `/repositories/${repository}`;
    else if (team) path += `/teams/${team}`;
    return `${path}/${page}${detail ? `/${detail}` : ''}`;
}

export function useWorkspaceLocation() {
    const [hash, setHash] = useState(window.location.hash);

    useEffect(() => {
        function changed() {
            setHash(window.location.hash);
            window.scrollTo(0, 0);
        }
        window.addEventListener('hashchange', changed);
        return () => window.removeEventListener('hashchange', changed);
    }, []);

    const match = /^#\/organizations\/(\d+)(?:\/(teams|repositories)\/(\d+))?(?:\/([a-z-]+)(?:\/([a-z0-9-]+))?)?\/?$/i.exec(hash);
    if (!match) return { page: 'overview' };

    const [, organization, scope, id, page, detail] = match;
    return {
        organization: Number(organization),
        team: scope === 'teams' ? Number(id) : null,
        repository: scope === 'repositories' ? Number(id) : null,
        page: page || 'overview',
        detail,
    };
}
