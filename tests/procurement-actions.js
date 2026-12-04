const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const makeMenu = () => {
  const listeners = {};
  const summary = {
    rect: { right: 390, top: 100, bottom: 140 },
    focus() { this.focused = true; },
    getBoundingClientRect() { return this.rect; },
  };
  const list = { style: {}, getBoundingClientRect: () => ({ width: 200, height: 150 }) };
  return {
    open: false, listeners, summary, list,
    classList: { add() {} },
    closest() { return null; },
    addEventListener(name, callback) { listeners[name] = callback; },
    querySelector(selector) { return selector === 'summary' ? summary : list; },
    contains(target) { return target === this || target === summary; },
  };
};
const menus = [makeMenu(), makeMenu()];
const progress = { hidden: true, contains: (target) => target === progress };
const listeners = {};
const windowListeners = {};
vm.runInNewContext(fs.readFileSync(path.join(__dirname, '..', 'assets', 'js', 'procurement-actions.js'), 'utf8'), {
  document: {
    querySelectorAll: () => menus,
    getElementById: () => progress,
    addEventListener: (name, callback) => { listeners[name] = callback; },
  },
  window: { innerWidth: 400, innerHeight: 500, addEventListener: (name, callback) => { windowListeners[name] = callback; } },
});

menus[0].open = true;
menus[0].listeners.toggle();
assert.equal(menus[0].list.style.left, '190px');
assert.equal(menus[0].list.style.top, '148px');
menus[0].summary.rect = { right: 390, top: 450, bottom: 490 };
listeners.scroll();
assert.equal(menus[0].list.style.top, '292px', 'Menu should flip above the button near the bottom');
menus[0].summary.rect = { right: 100, top: 100, bottom: 140 };
windowListeners.resize();
assert.equal(menus[0].list.style.left, '8px', 'Menu should stay inside the viewport');
menus[0].summary.rect = { right: 100, top: -50, bottom: -10 };
listeners.scroll();
assert.equal(menus[0].open, false, 'Menu should close when its button scrolls out of view');
menus[0].open = true;
menus[1].open = true;
menus[1].listeners.toggle();
assert.equal(menus[0].open, false);
assert.equal(menus[1].open, true);
listeners.click({ target: progress });
assert.equal(menus[1].open, true, 'Progress controls must not close the active menu');
progress.hidden = false;
listeners.click({ target: {} });
assert.equal(menus[1].open, true, 'The menu must stay open while a search is running');
progress.hidden = true;
let prevented = false;
menus[1].listeners.keydown({ key: 'Escape', preventDefault() { prevented = true; } });
assert.equal(prevented, true);
assert.equal(menus[1].open, false);
assert.equal(menus[1].summary.focused, true);
menus[0].open = true;
listeners.click({ target: {} });
assert.equal(menus[0].open, false);
console.log('Procurement action tests passed.');
