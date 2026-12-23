const fs = require('node:fs');
const vm = require('node:vm');
const script = fs.readFileSync('public/js/event-nearby.js', 'utf8');

function visit({selected = false, query = '', allowed = true} = {}) {
    let destination = null;
    let prompts = 0;
    const stored = new Map();
    const status = {textContent: ''};
    const button = {disabled: false, addEventListener() {}};
    const page = new URL('https://9yttrybe.com/' + query);
    const document = {
        querySelector(selector) {
            if (selector === '[data-event-nearby-status]') return status;
            if (selector === '#event-discovery-context') return {textContent: JSON.stringify({selected})};
            if (selector === '[data-event-nearby]') return button;
            return null;
        },
        querySelectorAll(selector) { return selector === '[data-event-nearby]' ? [button] : []; },
    };
    const navigator = {geolocation: {getCurrentPosition(success, failure) {
        prompts++;
        if (allowed) success({coords: {latitude: 6.61, longitude: 0.47}});
        else failure(new Error('denied'));
    }}};
    const location = {href: page.href, pathname: '/', assign(url) { destination = url; }};
    const window = {sessionStorage: {getItem(key) {return stored.get(key)}, setItem(key, value) {stored.set(key, value)}}};
    vm.runInNewContext(script, {document, navigator, location, window, URL});
    return {destination, prompts, status: status.textContent};
}

const first = visit();
if (first.prompts !== 1 || !first.destination?.includes('lat=6.6100')) throw new Error('First visit did not use device location');
if (!first.destination.includes('lat=6.6100') || !first.destination.includes('lon=0.4700')) throw new Error('Device coordinates were lost');
if (visit({selected: true}).prompts !== 0 || visit({query: '?country=GH&city=Ho'}).prompts !== 0) throw new Error('A chosen city was overridden');
const denied = visit({allowed: false});
if (denied.destination || !denied.status.includes('Choose your city')) throw new Error('Declined permission did not preserve the country selection');
console.log('PASS first visit, selected city, and declined location checks.');
