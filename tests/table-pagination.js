const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

class Element {
  constructor() {
    this.children = [];
    this.listeners = {};
    this.hidden = false;
    this.disabled = false;
    const classes = new Set();
    this.classList = {
      contains: (name) => classes.has(name),
      add: (name) => classes.add(name),
      remove: (name) => classes.delete(name),
    };
    this.dataset = {};
    this.textContent = '';
  }
  append(...elements) { this.children.push(...elements); }
  addEventListener(name, callback) { this.listeners[name] = callback; }
  setAttribute(name, value) { this[name] = value; }
  insertAdjacentElement(position, element) { this.controls = element; }
}

const head = { cells: [{}, {}] };
const rows = Array.from({ length: 23 }, (_, i) => ({
  cells: [{ textContent: `Item ${String(i + 1).padStart(2, '0')}` }, { textContent: 'Action' }],
  hidden: false,
}));
const body = new Element();
body.rows = [...rows];
body.append = (row) => { body.rows.push(row); };
const table = new Element();
table.tagName = 'TABLE';
table.tHead = { rows: [head] };
table.tBodies = [body];
table.parentElement = new Element();
table.dataset = { filter: 'search', filterColumns: 'exclude-last' };
const filter = new Element();
filter.value = '';
const context = {
  document: {
    querySelectorAll: () => [table],
    getElementById: () => filter,
    createElement: () => new Element(),
    createTextNode: (text) => ({ textContent: text }),
  },
};
vm.runInNewContext(fs.readFileSync(path.join(__dirname, '..', 'assets', 'js', 'table-pagination.js'), 'utf8'), context);
const controls = table.controls;
const [sizeLabel, info, nav] = controls.children;
const sizeSelect = sizeLabel.children[1];
const [previous, pageInfo, next] = nav.children;
const visible = () => rows.filter((row) => !row.hidden).map((row) => row.cells[0].textContent);
assert.equal(visible().length, 10);
assert.equal(info.textContent, 'Showing 1–10 of 23');
next.listeners.click();
assert.equal(visible()[0], 'Item 11');
assert.equal(body.classList.contains('table-pagination-transition'), true);
next.listeners.click();
assert.equal(visible().length, 3);
assert.equal(pageInfo.textContent, 'Page 3 of 3');
assert.equal(next.disabled, true);
filter.value = 'Item 22';
filter.listeners.input();
assert.deepEqual(visible(), ['Item 22']);
assert.equal(nav.hidden, true);
filter.value = 'Action';
filter.listeners.input();
assert.equal(visible().length, 0);
assert.equal(body.rows[23].hidden, false);
filter.value = '';
filter.listeners.input();
body.rows = [...rows].reverse().concat(body.rows[23]);
table.listeners['table:sorted']();
assert.equal(rows[22].hidden, false);
assert.equal(rows[0].hidden, true);
assert.equal(pageInfo.textContent, 'Page 1 of 3');
assert.equal(previous.disabled, true);
sizeSelect.value = '25';
sizeSelect.listeners.change();
assert.equal(visible().length, 23);
assert.equal(nav.hidden, true);
sizeSelect.value = '10';
sizeSelect.listeners.change();
next.listeners.click();
sizeSelect.value = 'all';
sizeSelect.listeners.change();
assert.equal(visible().length, 23);
assert.equal(pageInfo.textContent, 'Page 1 of 1');

const grid = new Element();
grid.tagName = 'DIV';
grid.dataset = { filter: 'search', pageSizeLabel: 'Items per page' };
grid.children = Array.from({ length: 14 }, (_, i) => ({
  hidden: false,
  dataset: { searchText: `Supplier ${i + 1} product` },
  hasAttribute: () => true,
}));
filter.value = '';
context.document.querySelectorAll = () => [grid];
vm.runInNewContext(fs.readFileSync(path.join(__dirname, '..', 'assets', 'js', 'table-pagination.js'), 'utf8'), context);
const emptyGrid = grid.controls;
const [gridSizeLabel, gridInfo, gridNav] = emptyGrid.controls.children;
assert.equal(grid.children.filter((item) => !item.hidden).length, 10);
assert.equal(gridSizeLabel.children[0].textContent, 'Items per page');
gridNav.children[2].listeners.click();
assert.equal(grid.children.filter((item) => !item.hidden).length, 4);
assert.equal(grid.classList.contains('table-pagination-transition'), true);
filter.value = 'supplier 14';
filter.listeners.input();
assert.equal(grid.children.filter((item) => !item.hidden).length, 1);
assert.equal(gridInfo.textContent, 'Showing 1–1 of 1');
filter.value = 'missing';
filter.listeners.input();
assert.equal(emptyGrid.hidden, false);
assert.equal(grid.children.filter((item) => !item.hidden).length, 0);
console.log('Table pagination tests passed.');
