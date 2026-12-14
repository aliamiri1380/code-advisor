import { useState } from 'preact/hooks';
import { Alert, Autocomplete, Button, Card, Chip, Disclosure, Input, Label, ListBox, Modal, SearchField, Select, Spinner, Tag, TagGroup, useFilter } from '@heroui/react';
import { ArrowUpRight, ChevronRight, ScanLine } from 'lucide-preact';

const statusLabels = {
    dashboard: 'Dashboard', cli: 'CLI', gitlab_auto: 'GitLab automatic', gitlab_manual: 'GitLab manual',
    gitlab_merge: 'GitLab merge', opened: 'Open', accepted_risk: 'Risk accepted', stale: 'Outdated',
};

export const label = (value) => statusLabels[value] ?? String(value ?? '').replaceAll('_', ' ');
export const sourceLabel = (value) => ({ ai: 'AI review', security: 'Security scan', human: 'Human finding' })[value] ?? label(value);
export const date = (value) => value ? new Date(value).toLocaleString(undefined, { dateStyle: 'medium', timeStyle: 'short' }) : '—';

const statusColors = {
    completed: 'success', resolved: 'success', connected: 'success', ready: 'success', merged: 'success',
    critical: 'danger', high: 'danger', failed: 'danger', reintroduced: 'danger',
    partial: 'warning', medium: 'warning', accepted_risk: 'warning', disconnected: 'warning',
    new: 'accent', opened: 'accent', queued: 'accent', running: 'accent',
};

export function Status({ value, children, color = statusColors[value] ?? 'default' }) {
    return <Chip size="sm" variant="soft" color={color} className="status-chip">
        <span className="status-dot" aria-hidden="true" /><Chip.Label>{children ?? label(value)}</Chip.Label>
    </Chip>;
}

export function Breadcrumbs({ items }) {
    return <nav className="breadcrumbs" aria-label="Breadcrumb"><ol>
        {items.map(([name, href], index) => <li key={`${name}/${index}`}>
            {index > 0 && <ChevronRight size={13} aria-hidden="true" />}
            {href ? <a href={href}>{name}</a> : <span aria-current="page">{name}</span>}
        </li>)}
    </ol></nav>;
}

export function PageHeader({ title, description, meta, children }) {
    return <header className="page-heading">
        <div><h1>{title}</h1>{description && <p>{description}</p>}{meta && <div className="heading-meta">{meta}</div>}</div>
        {children && <div className="actions">{children}</div>}
    </header>;
}

export function Panel({ title, description, action, className = '', children }) {
    return <Card className={`panel ${className}`}>
        {(title || action) && <Card.Header className="panel-heading">
            <div>{title && <h2>{title}</h2>}{description && <p>{description}</p>}</div>
            {action}
        </Card.Header>}
        <Card.Content className="panel-content">{children}</Card.Content>
    </Card>;
}

export function EmptyState({ icon: Icon = ScanLine, title, children, action }) {
    return <div className="empty-state">
        <span className="icon-tile"><Icon size={20} aria-hidden="true" /></span>
        <h3>{title}</h3>{children && <p>{children}</p>}{action}
    </div>;
}

export function Notice({ tone = 'accent', title, children }) {
    return <Alert status={tone} role={tone === 'danger' ? 'alert' : 'status'} className="notice">
        <Alert.Indicator />
        <Alert.Content>
            {title && <Alert.Title>{title}</Alert.Title>}
            {children && <Alert.Description>{children}</Alert.Description>}
        </Alert.Content>
    </Alert>;
}

export function Loading({ children = 'Loading…' }) {
    return <p className="loading" role="status"><Spinner size="sm" aria-hidden="true" />{children}</p>;
}

export function TextInput({ label, hint, ...props }) {
    return <label className="field"><span>{label}</span><Input {...props} />{hint && <small>{hint}</small>}</label>;
}

export function SelectField({ label, options, leading, className = 'field', ...props }) {
    return <Select className={className} {...props}>
        {label && <Label>{label}</Label>}
        <Select.Trigger>{leading}<Select.Value /><Select.Indicator /></Select.Trigger>
        <Select.Popover><ListBox>
            {options.map(([key, text]) => <ListBox.Item id={key} key={key} textValue={text}>{text}<ListBox.ItemIndicator /></ListBox.Item>)}
        </ListBox></Select.Popover>
    </Select>;
}

export function MultiSelectField({ label, name, options = [], defaultValue = [], placeholder = 'Select…', hint, isDisabled, allowCustom = false, customLabel = 'Add value', hideLabel = false, className = 'field' }) {
    const initial = [...new Set((defaultValue ?? []).map(String).filter(Boolean))];
    const [selected, setSelected] = useState(initial);
    const [draft, setDraft] = useState('');
    const { contains } = useFilter({ sensitivity: 'base' });
    const entries = new Map(options.map((option) => {
        const entry = Array.isArray(option)
            ? { value: String(option[0]), label: option[1], description: option[2] }
            : { value: String(option.value), label: option.label, description: option.description };
        return [entry.value, entry];
    }));
    for (const value of initial) entries.set(value, entries.get(value) ?? { value, label: value });

    function add(value) {
        const entry = String(value ?? '').trim();
        if (!entry) return;
        setSelected((current) => current.includes(entry) ? current : [...current, entry]);
        setDraft('');
    }

    return <div className={`${className} multi-field`}>
        <Autocomplete className="multi-select" selectionMode="multiple" value={selected}
            onChange={(keys) => setSelected([...(keys ?? [])].map(String))} isDisabled={isDisabled}
            placeholder={placeholder} aria-label={label ?? name}>
            {label && !hideLabel && <Label>{label}</Label>}
            <Autocomplete.Trigger>
                <Autocomplete.Value>
                    {({ isPlaceholder }) => isPlaceholder || selected.length === 0
                        ? <span className="multi-placeholder">{placeholder}</span>
                        : <TagGroup size="sm" aria-label={`${label ?? 'Selected'} values`} onRemove={(keys) => setSelected((current) => current.filter((value) => !keys.has(value)))}>
                            <TagGroup.List>
                                {selected.map((value) => <Tag id={value} key={value}>{entries.get(value)?.label ?? value}</Tag>)}
                            </TagGroup.List>
                        </TagGroup>}
                </Autocomplete.Value>
                {selected.length > 0 && <Autocomplete.ClearButton aria-label={`Clear ${label ?? 'selection'}`} />}
                <Autocomplete.Indicator />
            </Autocomplete.Trigger>
            <Autocomplete.Popover>
                <Autocomplete.Filter filter={contains}>
                    <SearchField aria-label={`Search ${label ?? 'options'}`} variant="secondary">
                        <SearchField.Group>
                            <SearchField.SearchIcon />
                            <SearchField.Input placeholder="Search…" />
                            <SearchField.ClearButton />
                        </SearchField.Group>
                    </SearchField>
                    <ListBox renderEmptyState={() => <p className="multi-empty">No matches</p>}>
                        {[...entries.values()].map((option) => <ListBox.Item id={option.value} key={option.value} textValue={option.label}>
                            <span className="multi-option"><strong>{option.label}</strong>{option.description && <small>{option.description}</small>}</span>
                            <ListBox.ItemIndicator />
                        </ListBox.Item>)}
                    </ListBox>
                </Autocomplete.Filter>
            </Autocomplete.Popover>
            {selected.length > 0
                ? selected.map((value) => <input type="hidden" name={`${name}[]`} value={value} key={value} disabled={isDisabled} />)
                : <input type="hidden" name={name} value="" disabled={isDisabled} />}
        </Autocomplete>
        {allowCustom && <div className="multi-add">
            <Input value={draft} onInput={(event) => setDraft(event.currentTarget.value)} isDisabled={isDisabled}
                aria-label={customLabel} placeholder={customLabel} autoComplete="off" spellCheck={false}
                onKeyDown={(event) => {
                    if (event.key !== 'Enter') return;
                    event.preventDefault();
                    add(draft);
                }} />
            <Button type="button" size="sm" variant="outline" isDisabled={isDisabled || !draft.trim()} onPress={() => add(draft)}>Add</Button>
        </div>}
        {hint && <small>{hint}</small>}
    </div>;
}

export function Collapsible({ title, children, className = 'sub-disclosure', triggerClassName, defaultExpanded, onExpandedChange }) {
    return <Disclosure className={className} defaultExpanded={defaultExpanded} onExpandedChange={onExpandedChange}>
        <Disclosure.Heading>
            <Disclosure.Trigger className={triggerClassName}>{title}<Disclosure.Indicator /></Disclosure.Trigger>
        </Disclosure.Heading>
        <Disclosure.Content><Disclosure.Body>{children}</Disclosure.Body></Disclosure.Content>
    </Disclosure>;
}

export function renderEscapeDismiss(onClose) {
    // React Aria's overlay shortcut expects a React synthetic keyboard event.
    return (props) => <section {...props} onKeyDown={(event) => {
        if (event.key !== 'Escape' || event.isComposing || event.defaultPrevented) return;
        event.preventDefault();
        event.stopPropagation();
        onClose();
    }} />;
}

export function Dialog({ open, onOpenChange, title, description, busy, children }) {
    return <Modal.Backdrop isOpen={open} onOpenChange={onOpenChange} isDismissable={!busy} isKeyboardDismissDisabled={busy}>
        <Modal.Container>
            <Modal.Dialog className="app-dialog" render={busy ? undefined : renderEscapeDismiss(() => onOpenChange(false))}>
                {!busy && <Modal.CloseTrigger aria-label="Close dialog" />}
                <Modal.Header><Modal.Heading>{title}</Modal.Heading>{description && <p className="subtle">{description}</p>}</Modal.Header>
                <Modal.Body>{children}</Modal.Body>
            </Modal.Dialog>
        </Modal.Container>
    </Modal.Backdrop>;
}

export function ExternalLink({ href, children }) {
    return <a className="inline-link" href={href} target="_blank" rel="noreferrer">{children}<ArrowUpRight size={14} aria-hidden="true" /></a>;
}

export function ReviewArtwork() {
    return <svg className="review-artwork" viewBox="0 0 460 240" fill="none" aria-hidden="true">
        <defs>
            <pattern id="review-grid" width="21" height="21" patternUnits="userSpaceOnUse"><circle cx="1" cy="1" r="1" fill="#a2a5fb" opacity=".25" /></pattern>
            <linearGradient id="review-trace" x1="38" x2="416" y1="171" y2="52" gradientUnits="userSpaceOnUse">
                <stop stopColor="#8b81ff" stopOpacity=".16" /><stop offset=".65" stopColor="#a9a0ff" /><stop offset="1" stopColor="#b9a9ff" stopOpacity=".35" />
            </linearGradient>
            <linearGradient id="review-tile" x1="205" x2="290" y1="43" y2="181" gradientUnits="userSpaceOnUse">
                <stop stopColor="#8274f5" /><stop offset="1" stopColor="#443497" />
            </linearGradient>
        </defs>
        <path fill="url(#review-grid)" d="M42 14h400v220H42z" />
        <g stroke="url(#review-trace)" opacity=".45">
            <ellipse cx="248" cy="120" rx="177" ry="82" transform="rotate(-18 248 120)" />
            <ellipse cx="248" cy="120" rx="180" ry="80" transform="rotate(13 248 120)" strokeDasharray="3 6" />
        </g>
        <path d="M13 191h89c28 0 46-18 46-47v-13m-5 83h56c38 0 66-25 69-63m52-52h30c32 0 52-19 52-48V24M316 125h69c25 0 40 16 40 39v34M91 64h54c31 0 55 23 55 53" stroke="url(#review-trace)" strokeWidth="1.4" />
        <path d="M70 164h45c36 0 51-19 51-55V88c0-18 15-32 33-32h166m-52 101h23c28 0 40 16 40 40v15" stroke="#8882ff" strokeOpacity=".48" strokeDasharray="4 7" />
        <circle cx="148" cy="131" r="4" fill="#c8beff" /><circle cx="91" cy="64" r="3.5" fill="#a7a1ff" />
        <circle cx="402" cy="24" r="4" fill="#c2b6ff" /><circle cx="425" cy="197" r="4" fill="#8ef1d0" />
        <circle cx="143" cy="214" r="3.5" fill="#8c82ff" /><circle cx="365" cy="56" r="3" fill="#8ef1d0" />
        <rect x="188" y="44" width="136" height="136" rx="28" transform="rotate(-10 188 44)" fill="#242050" stroke="#8d81ff" strokeOpacity=".45" />
        <rect x="201" y="57" width="111" height="111" rx="23" fill="url(#review-tile)" stroke="#a69bff" />
        <path d="M256.5 78c10.9 7.8 23 9.4 29 10.4v22.1c0 18.1-11.2 30.3-29 38.5-17.8-8.2-29-20.4-29-38.5V88.4c6-1 18.1-2.6 29-10.4Z" stroke="#e8e5ff" strokeWidth="2.7" strokeLinejoin="round" />
        <path d="m245.5 113 8 8 15-16" stroke="#b3fde3" strokeWidth="3.1" strokeLinecap="round" strokeLinejoin="round" />
        <rect x="77" y="109" width="50" height="34" rx="10" fill="#29255b" stroke="#7368bf" />
        <path d="m94 121-5 5 5 5m16-10 5 5-5 5m-7-10-3 10" stroke="#cfc9ff" strokeWidth="1.7" strokeLinecap="round" strokeLinejoin="round" />
        <rect x="350" y="97" width="43" height="33" rx="9" fill="#28355a" stroke="#6b9bb4" />
        <path d="m361 113 6 6 15-11" stroke="#a1f1d6" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round" />
    </svg>;
}
