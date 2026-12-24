const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const script = fs.readFileSync(path.join(__dirname, '../../public/js/places-map-fallback.js'), 'utf8');
const timers = new Map();
let nextTimer = 1;
let observer;

function makeCard(url) {
  const placeholder = { textContent: 'Open the venue map below for its location.', hidden: false };
  const label = { textContent: 'Map preview' };
  const frame = {
    querySelector(selector) {
      return selector === '[data-place-map-placeholder]' ? placeholder : label;
    },
  };
  const listeners = new Map();
  const image = {
    dataset: { src: url },
    hidden: true,
    src: '',
    closest() { return frame; },
    addEventListener(name, callback) { listeners.set(name, callback); },
    removeEventListener(name) { listeners.delete(name); },
    emit(name) { listeners.get(name)?.(); },
  };
  return { image, frame, placeholder, label };
}

const cards = [makeCard('/map/one'), makeCard('/map/two'), makeCard('/map/three')];
const context = {
  document: { querySelectorAll: () => cards.map((card) => card.image) },
  window: { IntersectionObserver: true },
  IntersectionObserver: class {
    constructor(callback, options) {
      this.callback = callback;
      this.options = options;
      this.observed = new Set();
      observer = this;
    }
    observe(target) { this.observed.add(target); }
    unobserve(target) { this.observed.delete(target); }
    reveal(target) { this.callback([{ target, isIntersecting: true }]); }
  },
  setTimeout(callback, delay) {
    const id = nextTimer++;
    timers.set(id, { callback, delay });
    return id;
  },
  clearTimeout(id) { timers.delete(id); },
};

vm.runInNewContext(script, context);
assert.equal(observer.observed.size, 3);
assert.equal(observer.options.rootMargin, '180px 0px');
assert.ok(cards.every((card) => !card.image.src), 'offscreen maps must not be fetched');

observer.reveal(cards[0].frame);
observer.reveal(cards[1].frame);
assert.equal(cards[0].image.src, '/map/one');
assert.equal(cards[1].image.src, '', 'concurrent maps should be queued');
assert.equal(cards[2].image.src, '', 'offscreen map should remain unfetched');

cards[0].image.emit('load');
assert.equal(cards[0].image.hidden, false);
assert.equal(cards[0].placeholder.hidden, true);
const wait = [...timers.entries()].find(([, value]) => value.delay === 350);
assert.ok(wait, 'next image should wait briefly after previous load');
timers.delete(wait[0]);
wait[1].callback();
assert.equal(cards[1].image.src, '/map/two');

cards[1].image.emit('error');
assert.equal(cards[1].image.hidden, true);
assert.match(cards[1].placeholder.textContent, /unavailable/i);
assert.equal(cards[1].label.textContent, 'Map unavailable');
assert.equal(cards[2].image.src, '');
console.log('Places map loading smoke passed');
