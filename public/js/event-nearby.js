(() => {
'use strict';
const status = document.querySelector('[data-event-nearby-status]');
function select(values, anchor = 'tonight') {
 const url = new URL(location.href);
 for (const key of ['scope','country','region','city','location','lat','lon','radius','location_source','page']) url.searchParams.delete(key);
 for (const [key,value] of Object.entries(values)) if(value !== null && value !== undefined && value !== '') url.searchParams.set(key,String(value));
 if(location.pathname === '/') url.hash=anchor;
 location.assign(url.href);
}
window.TrybeEventLocation = {select};
document.querySelectorAll('[data-event-more-container]').forEach(container => {
 const button=container.querySelector('[data-event-more-btn]'),template=container.querySelector('[data-event-more-template]'),grid=container.querySelector('[data-event-more-grid]'),message=container.querySelector('[data-event-more-status]');
 if(!button||!template||!grid)return;
 button.addEventListener('click',()=>{
  if(button.disabled||button.hidden)return;button.disabled=true;
  const fragment=template.content.cloneNode(true),cards=[...fragment.querySelectorAll('[data-event-card]')];
  fragment.querySelectorAll('[data-event-image-src]').forEach(image=>{image.src=image.dataset.eventImageSrc;delete image.dataset.eventImageSrc;});
  cards.forEach(card=>card.classList.remove('reveal'));
  grid.append(fragment);template.remove();button.setAttribute('aria-expanded','true');button.hidden=true;
  if(message)message.textContent=`Showing ${grid.querySelectorAll('[data-event-card]').length} of ${container.dataset.eventTotal} events in this selection. Browse the full list for every event.`;
  cards[0]?.focus({preventScroll:true});cards[0]?.scrollIntoView({block:'nearest',behavior:matchMedia('(prefers-reduced-motion: reduce)').matches?'instant':'smooth'});
 });
});
async function approximateCity(button) {
 if(status)status.textContent='Device location is unavailable. Checking your approximate city instead…';
 const controller=new AbortController(), timer=setTimeout(()=>controller.abort(),8000);
 try {
  const response=await fetch('/api/get-location',{signal:controller.signal,headers:{Accept:'application/json'}});
  if(!response.ok)throw new Error('Approximate location unavailable');
  const area=await response.json(),lat=Number(area.latitude),lon=Number(area.longitude);
  if(!Number.isFinite(lat)||!Number.isFinite(lon)||Math.abs(lat)>90||Math.abs(lon)>180)
   throw new Error('Approximate location unavailable');
  select({lat:lat.toFixed(4),lon:lon.toFixed(4),radius:75,location_source:'ip_approximate'});
 } catch {
  button.disabled=false;
  if(status)status.textContent='We could not determine your area. Choose a city below to see local events.';
 } finally {clearTimeout(timer);}
}
function locate(button, automatic = false) {
 if(!navigator.geolocation) {button.disabled=true;approximateCity(button);return;}
 button.disabled=true;if(status)status.textContent=automatic?'Checking your city for nearby events…':'Waiting for location permission…';
 navigator.geolocation.getCurrentPosition(position => select({lat:position.coords.latitude.toFixed(4),lon:position.coords.longitude.toFixed(4),radius:75,location_source:'device'}), () => {
  approximateCity(button);
 }, {enableHighAccuracy:false,timeout:10000,maximumAge:300000});
}
document.querySelectorAll('[data-event-nearby]').forEach(button => button.addEventListener('click', () => locate(button)));
// A first visit needs device permission to distinguish Ho or Koforidua from
// Accra. Ask at most once per browser session; a declined request leaves the
// country-wide selection intact and the city picker available.
const discovery=document.querySelector('#event-discovery-context');
if(discovery && navigator.geolocation) {
 try {
  const context=JSON.parse(discovery.textContent),params=new URL(location.href).searchParams;
  const chosen=['scope','country','region','city','location','lat','lon','search'].some(key=>params.has(key));
  if(!context.selected && !chosen && !window.sessionStorage.getItem('trybe:event-location-asked')) {
   window.sessionStorage.setItem('trybe:event-location-asked','1');
   const button=document.querySelector('[data-event-nearby]');if(button)locate(button,true);
  }
 } catch(error) { /* Browsers that disable storage still have the manual picker. */ }
}
const form=document.querySelector('[data-event-location-form]');
if(!form)return;
const country=form.querySelector('[data-event-country]'),region=form.querySelector('[data-event-region]'),city=form.querySelector('[data-event-city]');
form.addEventListener('submit',()=>{
 if(country.value||region.value||city.value){
  const scope=form.querySelector('[data-event-scope]');if(scope)scope.disabled=true;
  form.querySelectorAll('[data-event-gps]').forEach(input=>input.disabled=true);
 }
});
let request;
function options(select,values,label) {
 select.replaceChildren();const all=document.createElement('option');all.value='';all.textContent=label;select.append(all);
 for(const value of values){const option=document.createElement('option');option.value=typeof value==='string'?value:value.code;option.textContent=typeof value==='string'?value:(value.name||value.code);select.append(option);}
}
async function areas(clearRegions) {
 request?.abort();request=new AbortController();const current=request;
 if(clearRegions){options(region,[],'All states / regions');options(city,[],'All cities');}
 else options(city,[],'All cities');
 if(!country.value)return;
 try {
  const url=new URL('/api/event-areas',location.origin);url.searchParams.set('country',country.value);if(region.value)url.searchParams.set('region',region.value);
  const response=await fetch(url,{signal:current.signal,headers:{Accept:'application/json'}});if(!response.ok)throw new Error('Unavailable');const data=await response.json();
  if(current!==request)return;
  if(clearRegions)options(region,data.regions||[],'All states / regions');options(city,data.cities||[],'All cities');
  if(status)status.textContent='Choose a city, or show all events in this country.';
 } catch(error) {if(current===request&&error.name!=='AbortError'&&status)status.textContent='Area choices are unavailable. You can still show events for the selected country.';}
}
country.addEventListener('change',()=>areas(true));region.addEventListener('change',()=>areas(false));
})();
