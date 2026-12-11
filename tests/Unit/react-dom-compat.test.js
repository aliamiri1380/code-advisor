import assert from 'node:assert/strict';
import { test } from 'node:test';
import { h, render } from 'preact';
import { BaseCollection, ItemNode } from '../../node_modules/react-aria/dist/private/collections/BaseCollection.mjs';
import { Document } from '../../node_modules/react-aria/dist/private/collections/Document.mjs';
import { createPortal } from '../../resources/js/react-dom-compat.js';

function StatusOption({ id }) {
    return h('item', { ref: (element) => element?.setProps({ id, textValue: id }, null, ItemNode, id) });
}

test('review status options update when a review is queued or finishes', () => {
    const host = {};
    const collectionDocument = new Document(new BaseCollection());

    function renderFilter(statuses) {
        const options = ['all', ...statuses].map((id) => h(StatusOption, { key: id, id }));
        render(createPortal(options, collectionDocument), host);
        return Array.from(collectionDocument.getCollection(), (item) => item.key);
    }

    assert.deepEqual(renderFilter(['completed', 'failed']), ['all', 'completed', 'failed']);
    assert.deepEqual(renderFilter(['queued', 'completed', 'failed']), ['all', 'queued', 'completed', 'failed']);
    assert.deepEqual(renderFilter(['failed', 'completed']), ['all', 'failed', 'completed']);
});
