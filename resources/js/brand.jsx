import { Link } from '@heroui/react';
import { ShieldCheck } from 'lucide-preact';

export function Brand({ href }) {
    const content = <><span className="brand-mark"><ShieldCheck size={20} aria-hidden="true" /></span><span>CodeAdvisor</span></>;
    return href ? <Link className="brand" href={href}>{content}</Link> : <div className="brand">{content}</div>;
}
