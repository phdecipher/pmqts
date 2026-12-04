const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const source = fs.readFileSync(path.join(__dirname, '..', 'assets', 'js', 'purchase-item-search.js'), 'utf8');
const node = () => ({
  children: [], listeners: {}, attributes: {}, dataset: {}, hidden: false,
  classList: { toggle() {} },
  append(...children) { this.children.push(...children); },
  replaceChildren(fragment) { this.children = fragment.children; },
  setAttribute(name, value) { this.attributes[name] = value; },
  removeAttribute(name) { delete this.attributes[name]; },
  addEventListener(name, callback) { this.listeners[name] = callback; },
  setCustomValidity(message) { this.validityMessage = message; },
  dispatchEvent(event) { this.lastEvent = event.type; },
  querySelectorAll() { return this.children.filter((child) => child.attributes.role === 'option'); },
  contains(child) { return this.children.includes(child); },
  focus() { this.focused = true; },
  scrollIntoView() {},
});
const setup = (initial = '') => {
  const select = node();
  select.value = initial;
  select.options = [
    { value: '', dataset: {}, textContent: 'Select an item' },
    { value: 'inventory:Paper', dataset: { available: '3' }, textContent: 'Paper (3 available)' },
    { value: 'inventory:Pen', dataset: { available: '7' }, textContent: 'Pen (7 available)' },
    { value: 'custom', dataset: {}, textContent: 'Enter a new item' },
  ];
  const search = node();
  const toggle = node();
  search.querySelector = () => toggle;
  const input = node();
  input.id = 'purchaseItemFilter';
  const list = node();
  const status = node();
  const label = {};
  const custom = node();
  const elements = { purchaseItem: select, purchaseItemSearch: search, purchaseItemFilter: input, purchaseItemOptions: list, purchaseItemSearchStatus: status, customPurchaseItem: custom };
  const document = {
    getElementById: (id) => elements[id] || list.children.find((child) => child.id === id),
    querySelector: () => label,
    createElement: node,
    createDocumentFragment: node,
    addEventListener() {},
  };
  vm.runInNewContext(source, { document, Event: class { constructor(type) { this.type = type; } } });
  return { select, search, input, list, status, label, custom };
};
const picker = setup();
assert.equal(picker.select.hidden, true);
assert.equal(picker.select.required, false);
assert.equal(picker.input.required, true);
assert.equal(picker.input.validityMessage, 'Select an item from the list.');
assert.equal(picker.label.htmlFor, 'purchaseItemFilter');
picker.input.value = 'pen';
picker.input.listeners.input();
assert.equal(picker.status.textContent, '1 matching inventory item.');
assert.deepEqual(picker.list.querySelectorAll().map((option) => option.children[0].textContent), ['Pen', '+ Enter a new item']);
const key = (name) => {
  const event = { key: name, prevented: false, preventDefault() { this.prevented = true; }, stopPropagation() {} };
  picker.input.listeners.keydown(event);
  return event;
};
key('ArrowDown');
assert.equal(key('Enter').prevented, true);
assert.equal(picker.select.value, 'inventory:Pen');
assert.equal(picker.input.value, 'Pen');
assert.equal(picker.input.validityMessage, '');
assert.equal(picker.select.lastEvent, 'change');
assert.equal(picker.list.hidden, true);
picker.input.value = 'missing';
picker.input.listeners.input();
assert.equal(picker.select.value, '');
assert.equal(picker.input.validityMessage, 'Select an item from the list.');
assert.equal(picker.status.textContent, '0 matching inventory items.');
key('ArrowDown');
key('Enter');
assert.equal(picker.select.value, 'custom');
assert.equal(picker.custom.focused, true);
picker.input.listeners.click();
assert.equal(key('Escape').prevented, true);
assert.equal(picker.list.hidden, true);
const restored = setup('inventory:Paper');
assert.equal(restored.input.value, 'Paper');
assert.equal(restored.input.validityMessage, '');
console.log('Purchase item search tests passed.');
