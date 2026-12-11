import { Accordion, buttonVariants, Card, Chip, Link, Surface, Typography } from '@heroui/react';
import {
    ArrowDown, ArrowRight, ArrowUpRight, Check, Fingerprint, GitMerge,
    LayoutDashboard, ScanSearch, ShieldCheck, Terminal,
} from 'lucide-preact';
import { Brand } from '../brand';
import { ThemeSelect } from '../theme';
import { ReviewScene } from '../review-scene';

const steps = [
    [Fingerprint, 'Pin the comparison', 'Start from exact base and head commits so the patch and its supporting evidence come from the same snapshot.'],
    [ScanSearch, 'Follow the change', 'Read the diff, then follow relevant callers, tests, and contracts into the repository. Security scans run independently of the AI.'],
    [ShieldCheck, 'Verify the finding', 'Check AI findings against source evidence before reporting them. See what each run covered and where context was incomplete.'],
];

const workflows = [
    [GitMerge, 'GitLab', 'Review merge requests in the flow of work.', 'Connect GitLab.com or a public self-managed instance. Run reviews on updates or request one with a comment, and choose what gets posted back.', '@codeadvisor review'],
    [LayoutDashboard, 'Dashboard', 'Keep the review history in one place.', 'Review a branch or commit, track findings through verified resolution, and keep the discussion with the change. Set review policy at the workspace, team, or repository level.', 'Branch and commit reviews'],
    [Terminal, 'CLI', 'See issues before you push.', 'Review a committed change or your local worktree. Keep standalone history on your device, or bind to a workspace for shared policy and explicit sync.', 'codeadvisor review --worktree'],
];

const questions = [
    ['Do I need an AI key?', 'Bring a workspace API key for OpenAI, an OpenAI-compatible provider, or Anthropic Claude to enable AI review. Built-in credential and transport scans can run without an AI key.'],
    ['Does the CLI upload my results automatically?', 'Standalone CLI results stay in local history. A managed CLI run uploads results only when you explicitly request sync and Dashboard delivery is enabled.'],
    ['Can CodeAdvisor review a self-managed GitLab project?', 'Yes. Connect a publicly reachable GitLab instance with a trusted HTTPS certificate and a project read token. Posting back uses a separate token and your selected delivery settings.'],
];

function StartLink({ href }) {
    return <Link className={buttonVariants({ className: 'site-action' })} href={href}>
        Create an account <ArrowRight size={16} aria-hidden="true" />
    </Link>;
}

export default function Landing({ workspaceUrl, signupUrl }) {
    return <div className="site">
        <Link className="site-skip" href="#content">Skip to content</Link>
        <header className="site-header">
            <div className="site-width site-header-inner">
                <Brand href="/" />
                <nav aria-label="Main navigation" className="site-nav">
                    <Link href="#how-it-works">How it works</Link>
                    <Link href="#workflows">Workflows</Link>
                    <Link href="#faq">FAQ</Link>
                </nav>
                <div className="site-header-actions">
                    <ThemeSelect />
                    <Link className={buttonVariants({ variant: 'outline', size: 'sm', className: 'site-action site-open' })} href={workspaceUrl}>
                        Workspace <ArrowUpRight size={14} aria-hidden="true" />
                    </Link>
                </div>
            </div>
        </header>

        <main id="content" tabIndex={-1}>
            <Surface className="site-width site-hero" aria-labelledby="site-title" render={(props) => <section {...props} />}>
                <div className="site-hero-copy">
                    <Chip color="accent" variant="soft" className="site-chip">
                        <ShieldCheck size={14} aria-hidden="true" /><Chip.Label>Repository-aware AI code review</Chip.Label>
                    </Chip>
                    <Typography type="h1" id="site-title" className="site-title">See the change.<br /><span>Know the impact.</span></Typography>
                    <Typography color="muted" className="site-lead">Review GitLab merge requests, branches, and local changes with the whole repository in view. Get findings backed by source, plus independent security scans.</Typography>
                    <div className="site-actions">
                        <StartLink href={signupUrl} />
                        <Link className={buttonVariants({ variant: 'outline', className: 'site-action' })} href="#how-it-works">
                            See how it works <ArrowDown size={16} aria-hidden="true" />
                        </Link>
                    </div>
                    <ul className="site-hero-facts" aria-label="Review capabilities">
                        <li><Check size={15} aria-hidden="true" /> Source-verified AI findings</li>
                        <li><Check size={15} aria-hidden="true" /> Bring your own AI provider</li>
                    </ul>
                </div>
                <ReviewScene />
            </Surface>

            <Surface className="site-width site-panel site-surface-strip" aria-label="Available workflows" render={(props) => <nav {...props} />}>
                <Typography type="body-sm" color="muted">One review engine. <strong>Wherever you work.</strong></Typography>
                {workflows.map(([Icon, name]) => <Link key={name} href={`#workflow-${name.toLowerCase()}`}>
                    <span className="site-icon"><Icon size={16} aria-hidden="true" /></span>{name}
                </Link>)}
            </Surface>

            <section id="how-it-works" className="site-width site-section" aria-labelledby="how-title">
                <header className="site-section-heading">
                    <Typography type="body-sm" color="muted">How it works</Typography>
                    <Typography type="h2" id="how-title">From patch to proof.</Typography>
                    <Typography color="muted">A code change makes more sense when you can see what depends on it.</Typography>
                </header>
                <ol className="site-steps">
                    {steps.map(([Icon, title, description], index) => <li key={title}>
                        <Card className="site-panel site-card">
                            <div className="site-card-meta">
                                <span className="site-icon"><Icon size={18} aria-hidden="true" /></span>
                                <Chip size="sm" variant="soft" className="site-chip" aria-hidden="true"><Chip.Label>Step {index + 1}</Chip.Label></Chip>
                            </div>
                            <Card.Header>
                                <Card.Title>{title}</Card.Title>
                                <Card.Description>{description}</Card.Description>
                            </Card.Header>
                        </Card>
                    </li>)}
                </ol>
            </section>

            <section id="workflows" className="site-workflows" aria-labelledby="workflows-title">
                <div className="site-width site-section">
                    <header className="site-section-heading">
                        <Typography type="body-sm" color="muted">Workflows</Typography>
                        <Typography type="h2" id="workflows-title">Meet your code where it is.</Typography>
                        <Typography color="muted">From a change on your laptop to a merge request your team is ready to ship.</Typography>
                    </header>
                    <div className="site-workflow-grid">
                        {workflows.map(([Icon, name, title, description, example]) => <Card
                            className="site-panel site-card site-workflow" id={`workflow-${name.toLowerCase()}`} key={name} render={(props) => <article {...props} />}>
                            <Chip color="accent" variant="soft" size="sm" className="site-chip">
                                <Icon size={14} aria-hidden="true" /><Chip.Label>{name}</Chip.Label>
                            </Chip>
                            <Card.Header>
                                <Card.Title>{title}</Card.Title>
                                <Card.Description>{description}</Card.Description>
                            </Card.Header>
                            <Card.Footer>
                                {name === 'Dashboard'
                                    ? <Typography type="body-sm" color="muted">{example}</Typography>
                                    : <Typography type="code">{example}</Typography>}
                            </Card.Footer>
                        </Card>)}
                    </div>
                </div>
            </section>

            <section id="faq" className="site-width site-section site-faq" aria-labelledby="faq-title">
                <header className="site-section-heading">
                    <Typography type="body-sm" color="muted">Before you start</Typography>
                    <Typography type="h2" id="faq-title">Good to know.</Typography>
                </header>
                <Accordion className="site-panel site-accordion" variant="surface" allowsMultipleExpanded>
                    {questions.map(([question, answer]) => <Accordion.Item key={question} id={question}>
                        <Accordion.Heading>
                            <Accordion.Trigger>{question}<Accordion.Indicator /></Accordion.Trigger>
                        </Accordion.Heading>
                        <Accordion.Panel><Accordion.Body>{answer}</Accordion.Body></Accordion.Panel>
                    </Accordion.Item>)}
                </Accordion>
            </section>

            <Surface variant="secondary" className="site-width site-panel site-cta" aria-labelledby="start-title" render={(props) => <section {...props} />}>
                <div>
                    <Typography type="h2" id="start-title">Make your next review count.</Typography>
                    <Typography color="muted">Start with a branch, a merge request, or the change on your laptop.</Typography>
                </div>
                <StartLink href={signupUrl} />
            </Surface>
        </main>

        <footer className="site-width site-footer">
            <Brand href="/" />
            <p>Repository-aware code review for GitLab, the web, and the command line.</p>
            <Link href={workspaceUrl}>Open workspace <ArrowUpRight size={15} aria-hidden="true" /></Link>
        </footer>
    </div>;
}
