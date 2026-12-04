const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const makeForm = () => {
  const listeners = {};
  const attributes = {};
  const button = { disabled: false, focus() { this.focused = true; } };
  return {
    listeners,
    attributes,
    button,
    submit: () => { attributes.submitted = true; },
    addEventListener: (name, callback) => { listeners[name] = callback; },
    querySelector: () => button,
    setAttribute: (name, value) => { attributes[name] = value; },
    removeAttribute: (name) => { delete attributes[name]; },
  };
};
const forms = [makeForm(), makeForm()];
const progress = { hidden: true };
const cancelled = { hidden: true };
const cancel = { addEventListener(name, callback) { this[name] = callback; } };
const label = {
  textContent: '',
  attributes: {},
  setAttribute(name, value) { this.attributes[name] = value; },
  removeAttribute(name) { delete this.attributes[name]; },
};
const listeners = {};
let tick;
let cleared;
let paint;
let submit;
let stopped = 0;
const context = {
  document: {
    querySelectorAll: () => forms,
    getElementById: (id) => ({
      geminiSearchProgress: progress,
      geminiSearchProgressLabel: label,
      cancelSupplierSearch: cancel,
      supplierSearchCancelled: cancelled,
    })[id],
  },
  window: {
    addEventListener: (name, callback) => { listeners[name] = callback; },
    setInterval: (callback, delay) => { assert.equal(delay, 5000); tick = callback; return 42; },
    clearInterval: (id) => { cleared = id; },
    requestAnimationFrame: (callback) => { paint = callback; },
    setTimeout: (callback) => { submit = callback; },
    stop: () => { stopped++; },
  },
};
vm.runInNewContext(fs.readFileSync(path.join(__dirname, '..', 'assets', 'js', 'supplier-search-progress.js'), 'utf8'), context);

let firstPrevented = false;
forms[1].listeners.submit({ preventDefault: () => { firstPrevented = true; } });
assert.equal(firstPrevented, true);
assert.equal(progress.hidden, false);
assert.equal(forms[1].attributes['aria-busy'], 'true');
assert.ok(forms.every((form) => form.button.disabled));
assert.equal(label.textContent, 'Getting the shopping list ready...');
assert.equal(forms[1].attributes.submitted, undefined);
paint();
assert.equal(forms[1].attributes.submitted, undefined);
submit();
assert.equal(forms[1].attributes.submitted, true);
tick();
assert.equal(label.textContent, 'Browsing virtual storefronts...');
assert.equal(label.attributes['data-animation'], 'odd');
const messages = new Set([label.textContent]);
for (let i = 0; i < 20; i++) {
  tick();
  messages.add(label.textContent);
  assert.equal(label.attributes['data-animation'], i % 2 === 0 ? 'even' : 'odd');
}
assert.equal(messages.size, 21, 'Expected a different message throughout the search');
let prevented = false;
forms[0].listeners.submit({ preventDefault: () => { prevented = true; } });
assert.equal(prevented, true);
listeners.pageshow();
assert.equal(cleared, 42);
assert.equal(progress.hidden, true);
assert.ok(forms.every((form) => !form.button.disabled && !('aria-busy' in form.attributes)));
forms[0].listeners.submit({ preventDefault: () => {} });
assert.equal(label.textContent, 'Getting the shopping list ready...');
assert.equal(label.attributes['data-animation'], undefined);
paint();
cancel.click();
submit();
assert.equal(stopped, 1);
assert.equal(forms[0].attributes.submitted, undefined, 'Cancelled search must not submit later');
assert.equal(progress.hidden, true);
assert.equal(cancelled.hidden, false);
assert.equal(forms[0].button.focused, true);
assert.ok(forms.every((form) => !form.button.disabled && !('aria-busy' in form.attributes)));
forms[0].listeners.submit({ preventDefault: () => {} });
assert.equal(cancelled.hidden, true);
paint();
submit();
cancel.click();
assert.equal(stopped, 2);
assert.equal(progress.hidden, true);
console.log('Supplier search progress tests passed.');
