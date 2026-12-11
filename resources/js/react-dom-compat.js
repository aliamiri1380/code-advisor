import { options } from 'preact';
import reactDom, { createPortal as preactPortal } from 'preact/compat';

export * from 'preact/compat';

const keyboardFields = ['key', 'code', 'location', 'altKey', 'ctrlKey', 'metaKey', 'shiftKey', 'repeat', 'isComposing',
    'type', 'target', 'currentTarget', 'defaultPrevented'];
const previousEventHook = options.event;
options.event = (event) => {
    // React Aria spreads synthetic events. Native keyboard fields are inherited accessors in Preact.
    if (event instanceof KeyboardEvent) {
        for (const field of keyboardFields) {
            if (Object.hasOwn(event, field)) continue;
            const descriptor = Object.getOwnPropertyDescriptor(KeyboardEvent.prototype, field)
                ?? Object.getOwnPropertyDescriptor(Event.prototype, field);
            if (descriptor) Object.defineProperty(event, field, { ...descriptor, enumerable: true });
        }
    }
    return previousEventHook?.(event) ?? event;
};

export function createPortal(children, container) {
    // Adapt React Aria's synthetic collection nodes to Preact's creation and removal methods.
    if (container?.ownerDocument === container && typeof container.createElementNS !== 'function') {
        container.createElementNS = (_namespace, tag) => {
            const node = container.createElement(tag);
            // Preact skips comment nodes when placing siblings; these are collection elements.
            node.nodeType = 1;
            node.remove ??= () => node.parentNode?.removeChild(node);
            return node;
        };
    }

    return preactPortal(children, container);
}

export default { ...reactDom, createPortal };
