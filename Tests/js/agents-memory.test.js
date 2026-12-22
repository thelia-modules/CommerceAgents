'use strict';

// Node built-in test runner (node --test local/modules/CommerceAgents/Tests/js).
// "Reset to preset" replaces the mission of an agent: it must never replace it with nothing.
const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');

const SOURCE = path.join(__dirname, '../../templates/backOffice/default-twig/assets/js/agents-memory.js');

/** Runs the script on a page that holds the reset button and the mission, then clicks the button and confirms. */
function resetTo(resetValue) {
    let click;
    const target = { value: 'My own mission', dispatchEvent() {}, focus() {} };
    const button = {
        dataset: { resetTarget: 'agent-role-prompt', resetValue },
        addEventListener(type, listener) {
            click = listener;
        },
    };
    const document = {
        querySelectorAll: () => [],
        getElementById: (id) => ({ 'agent-role-prompt-reset': button, 'agent-role-prompt': target })[id] ?? null,
    };
    new Function('document', 'window', 'Event', fs.readFileSync(SOURCE, 'utf8'))(document, { confirm: () => true }, class {});
    click();

    return target.value;
}

test('the reset puts the text of the preset back', () => {
    assert.equal(resetTo('The mission of the preset'), 'The mission of the preset');
});

test('the reset leaves the mission alone when there is no preset text', () => {
    for (const empty of ['', '   ', undefined]) {
        assert.equal(resetTo(empty), 'My own mission');
    }
});
