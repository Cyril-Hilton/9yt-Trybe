(() => {
'use strict';
const root = document.documentElement;
const reduced = matchMedia('(prefers-reduced-motion: reduce)');
const limitedConnection = navigator.connection?.saveData || /^(slow-2g|2g|3g)$/.test(navigator.connection?.effectiveType || '');
const video = document.querySelector('#hero-video');
const toggle = document.querySelector('#motion-toggle');
 const selectedSource=[...video.querySelectorAll('source')].find(source=>!source.media||matchMedia(source.media).matches);
 const clips=[{src:selectedSource?.dataset.src||selectedSource?.src,poster:video.poster},{src:matchMedia('(max-width: 600px)').matches?(video.dataset.secondMobileSrc||video.dataset.secondSrc):video.dataset.secondSrc,poster:video.dataset.secondPoster}];
 const loadHero=()=>{if(!video.getAttribute('src')&&clips[clipIndex].src){video.src=clips[clipIndex].src;video.load();}};
 let clipIndex=0;
 video.addEventListener('ended',()=>{clipIndex=(clipIndex+1)%clips.length;video.src=clips[clipIndex].src;video.poster=clips[clipIndex].poster;video.load();if(!paused&&!reduced.matches)video.play().catch(()=>{});});
let paused = reduced.matches || limitedConnection;
const revealCards = () => {document.querySelectorAll('.event-grid .reveal,.browse-grid .reveal,.news-grid .reveal').forEach((el,i) => el.style.setProperty('--reveal-delay', `${(i%3)*90}ms`));};
let frame = 0;
const motion = () => {
 root.classList.toggle('reduced', reduced.matches);
 root.classList.toggle('paused', paused);
 toggle.setAttribute('aria-pressed', String(paused));
 toggle.innerHTML = paused ? 'Resume motion <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linejoin="round" aria-hidden="true"><path d="m8 5 11 7-11 7Z"/></svg>' : 'Pause motion <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" aria-hidden="true"><path d="M8 5v14M16 5v14"/></svg>';
 if (paused || reduced.matches) video.pause(); else {loadHero();video.play().catch(() => {});}
 if (paused || reduced.matches) document.querySelectorAll('[data-parallax],.tilt').forEach(el => el.style.transform = '');
};
toggle.addEventListener('click', () => { paused = !paused; motion(); });
reduced.addEventListener('change', () => { paused = reduced.matches; motion(); });
motion();
const observer = new IntersectionObserver(entries => entries.forEach(entry => {
 if (entry.isIntersecting) {entry.target.classList.add('visible');observer.unobserve(entry.target);}
}), {threshold:.08});
root.classList.add('js-motion');
revealCards();
document.querySelectorAll('.reveal').forEach(el => observer.observe(el));
new IntersectionObserver(entries => entries.forEach(entry => {
 if (entry.isIntersecting && !paused && !reduced.matches) video.play().catch(() => {}); else video.pause();
})).observe(video);
const hero = document.querySelector('.hero');
hero.addEventListener('pointermove', e => {
 if (paused || reduced.matches || e.pointerType !== 'mouse') return;
 cancelAnimationFrame(frame);
 frame = requestAnimationFrame(() => {
 const r = hero.getBoundingClientRect();
 const x = (e.clientX-r.left)/r.width-.5, y = (e.clientY-r.top)/r.height-.5;
 hero.querySelectorAll('[data-parallax]').forEach(el => { const n = Number(el.dataset.parallax);el.style.setProperty('--mouse-x',`${x*n}px`);el.style.setProperty('--mouse-y',`${y*n}px`);});
 });
});
hero.addEventListener('pointerleave', () => hero.querySelectorAll('[data-parallax]').forEach(el => {el.style.setProperty('--mouse-x','0px');el.style.setProperty('--mouse-y','0px');}));
document.querySelectorAll('.tilt').forEach(el => {
 el.addEventListener('pointermove', e => {
  if (paused || reduced.matches || e.pointerType !== 'mouse') return;
  const r = el.getBoundingClientRect();el.style.transform = `perspective(900px) rotateX(${((e.clientY-r.top)/r.height-.5)*-3}deg) rotateY(${((e.clientX-r.left)/r.width-.5)*4}deg)`;
 });
 el.addEventListener('pointerleave', () => el.style.transform = '');
});
let scrollPending = false;
addEventListener('scroll', () => {
 if (scrollPending || paused || reduced.matches) return;
 scrollPending = true;requestAnimationFrame(() => {
 root.style.setProperty('--glass-blur', `${14+Math.min(scrollY/70,14)}px`);
 root.style.setProperty('--page-progress',String(Math.min(1,scrollY/Math.max(1,document.documentElement.scrollHeight-innerHeight))));
 root.style.setProperty('--scroll-turn',`${scrollY*.025}deg`);
 hero.style.setProperty('--hero-scroll',`${Math.min(scrollY*.14,120)}px`);
 document.querySelectorAll('.editorial-break,.discovery-image').forEach(el=>{const r=el.getBoundingClientRect();if(r.bottom>0&&r.top<innerHeight)el.style.setProperty('--section-shift',`${Math.max(-40,Math.min(40,(innerHeight/2-r.top-r.height/2)*.07))}px`);});
 scrollPending = false;
 });
}, {passive:true});
const safeUrl = value => {try {const u = new URL(value,location.origin);return /^https?:$/.test(u.protocol) ? u.href : '#';} catch {return '#';}};
const make = (tag, className, content) => {const el=document.createElement(tag);if(className)el.className=className;if(content != null)el.textContent=content;return el;};
const imageObserver = new IntersectionObserver(entries=>entries.forEach(entry=>{if(!entry.isIntersecting)return;const img=entry.target;img.src=img.dataset.lazySrc;delete img.dataset.lazySrc;imageObserver.unobserve(img);}),{rootMargin:'400px 0px'});
function deferImage(img,url){img.dataset.lazySrc=safeUrl(url);img.decoding='async';img.fetchPriority='low';imageObserver.observe(img);}
// Static maps share a small provider budget. Fetch visible maps one at a time
// so a row of place cards does not fire several uncached requests together.
const mapImageQueue=[];
let mapImageLoading=false;
function pumpMapImages(){
 if(mapImageLoading||!mapImageQueue.length)return;
 const img=mapImageQueue.shift();mapImageLoading=true;
 let finished=false,timer;
 const done=()=>{if(finished)return;finished=true;clearTimeout(timer);img.removeEventListener('load',done);img.removeEventListener('error',done);setTimeout(()=>{mapImageLoading=false;pumpMapImages();},350);};
 img.addEventListener('load',done);img.addEventListener('error',done);
 timer=setTimeout(()=>{img.dispatchEvent(new Event('error'));done();},10000);
 img.src=img.dataset.lazySrc;delete img.dataset.lazySrc;
}
const mapImageObserver=new IntersectionObserver(entries=>entries.forEach(entry=>{if(!entry.isIntersecting)return;const img=entry.target;mapImageObserver.unobserve(img);mapImageQueue.push(img);pumpMapImages();}),{rootMargin:'180px 0px'});
function deferMapImage(img,url){img.dataset.lazySrc=safeUrl(url);img.decoding='async';img.fetchPriority='low';mapImageObserver.observe(img);}
document.querySelectorAll('img[data-lazy-src]').forEach(img=>deferImage(img,img.dataset.lazySrc));

function externalArrowLabel(className,text){const label=make('span',className,text);const ns='http://www.w3.org/2000/svg';const icon=document.createElementNS(ns,'svg');for(const [key,value]of Object.entries({width:'14',height:'14',viewBox:'0 0 24 24',fill:'none',stroke:'currentColor','stroke-width':'1.5','aria-hidden':'true'}))icon.setAttribute(key,value);icon.style.cssText='display:inline-block;vertical-align:middle;margin-left:6px';const path=document.createElementNS(ns,'path');path.setAttribute('d','M7 17 17 7M7 7h10v10');icon.append(path);label.append(icon);return label;}

function imageBox(url, alt, unavailableText = 'Photo unavailable', isMap = false) {
 const box=make('div','card-image');
 if(!url){box.classList.add('no-photo');box.append(make('span','mono',unavailableText));return box;}
 const img=make('img');img.alt=alt;img.loading='lazy';(isMap?deferMapImage:deferImage)(img,url);
 img.addEventListener('error',()=>{img.remove();box.classList.add('no-photo');box.querySelector('.map-preview-label')?.remove();box.prepend(make('span','mono',unavailableText));});
 box.append(img,externalArrowLabel('image-arrow',''));return box;
}
async function json(url, signal) {
 const controller = new AbortController();
 const timeout = setTimeout(()=>controller.abort(),12000);
 const abort = () => controller.abort();signal?.addEventListener('abort',abort,{once:true});
 try { const response = await fetch(url,{signal:controller.signal,headers:{Accept:'application/json'}});if(!response.ok)throw new Error('Unavailable');return await response.json(); }
 finally {clearTimeout(timeout);signal?.removeEventListener('abort',abort);}
}
let discoveryContext={};try{discoveryContext=JSON.parse(document.querySelector('#event-discovery-context')?.textContent||'{}');}catch{}
const selectedCountry=document.querySelector('[data-event-country]');
const selectedCity=discoveryContext.city||document.querySelector('[data-event-city]')?.value||'';
const countryCode=discoveryContext.country||selectedCountry?.value||'';
const countryName=countryCode?(discoveryContext.countryLabel||selectedCountry?.selectedOptions[0]?.textContent||countryCode):'';
let city=selectedCity||countryName||'Your area',coords=countryCode==='GH'&&selectedCity==='Accra'?{latitude:5.6037,longitude:-.1870}:null,category='all',newsMode='for-you',radius=5000,newsRequest,placesRequest,areaRequest,manualPlaceChoice=false,approximateLocation=false;
if(Number.isFinite(Number(discoveryContext.lat))&&Number.isFinite(Number(discoveryContext.lon))&&discoveryContext.lat!==null&&discoveryContext.lon!==null&&discoveryContext.lat!==undefined){coords={latitude:Number(discoveryContext.lat),longitude:Number(discoveryContext.lon)};}
const newsCityInput=document.querySelector('#news-city');if(newsCityInput)newsCityInput.value=city;
const newsButtons=[...document.querySelectorAll('[data-news]')];
document.querySelector('#news-location-form').addEventListener('submit', e => {e.preventDefault();city=document.querySelector('#news-city').value.trim().slice(0,80)||'Ghana';loadNews('local');});
async function loadNews(mode) {
 newsMode=mode;newsRequest?.abort();newsRequest=new AbortController();const request = newsRequest;
 newsButtons.forEach(b=>{const active=b.dataset.news===mode;b.setAttribute('aria-selected',String(active));b.tabIndex=active?0:-1;});
 const panel=document.querySelector('#news-panel'),status=document.querySelector('#news-status');
 panel.setAttribute('aria-labelledby',`news-${mode}`);panel.setAttribute('aria-busy','true');
 status.textContent='Tuning into the daily feed…';
 // Regional queries use the existing cached English news service.
 
 try {
 const data=await json(`/api/news?view=landing&scope=${encodeURIComponent(mode)}&location=${encodeURIComponent(city||'Ghana')}`,request.signal);
 if(request!==newsRequest)return;
 panel.replaceChildren();
 const articles=Array.isArray(data.articles)?data.articles:[];
 for(const article of articles.slice(0,6)){
 const card=make('article','news-card'),a=make('a');a.href=safeUrl(article.url);a.target='_blank';a.rel='noopener noreferrer';
 const copy=make('div','card-copy');copy.append(make('p','mono',article.source||'Culture'),make('h3','',article.title||'Entertainment story'),make('p','',(article.description||'').replace(/<[^>]*>/g,'').slice(0,140)),externalArrowLabel('mono','READ STORY'));
 a.append(imageBox(article.image,''),copy);card.append(a);panel.append(card);card.classList.add('reveal');card.style.setProperty('--reveal-delay',`${(panel.children.length-1)%3*90}ms`);observer.observe(card);
 }
 if(!articles.length){const empty=make('div','feed-empty glass');empty.append(make('span','big-star','✦'),make('h3','','No stories on this frequency yet.'),make('p','','Try For You or check back after the next feed update.'));panel.append(empty);}
 status.textContent=(mode==='local'?`Local focus: ${city||'Ghana'}. `:mode==='international'?'International culture. ':'Your daily culture mix. ')+`${articles.length} stories from the cached English feed.`;
 }catch(err){if(request!==newsRequest)return;status.textContent='The feed is unavailable right now. Your last stories are still here; try another tab to retry.';}
 finally {if(request===newsRequest)panel.setAttribute('aria-busy','false');}
}
newsButtons.forEach((b,i)=>{
 b.addEventListener('click',()=>loadNews(b.dataset.news));
 b.addEventListener('keydown',e=>{let next;if(e.key==='ArrowRight')next=(i+1)%3;if(e.key==='ArrowLeft')next=(i+2)%3;if(e.key==='Home')next=0;if(e.key==='End')next=2;if(next!==undefined){e.preventDefault();newsButtons[next].focus();loadNews(newsButtons[next].dataset.news);}});
});
loadNews('for-you');
// Refresh the server-cached feed without claiming a real-time provider connection.
setInterval(()=>{if(!document.hidden)loadNews(newsMode);},300000);
let areaPreference='';try{areaPreference=sessionStorage.getItem('trybe.discovery-area')||'';}catch{}
 const rememberArea=query=>{try{sessionStorage.setItem('trybe.discovery-area',query);}catch{}};
 const placeStatus=document.querySelector('#place-status');
 document.querySelectorAll('[data-location-label]').forEach(el=>el.textContent=discoveryContext.coordinate_source==='ip_approximate'?(selectedCity||'Near you')+' · approximate':selectedCity?selectedCity+' · city':(discoveryContext.scope==='gps'?'Location on':'Choose a city'));
const placeButtons=[...document.querySelectorAll('[data-place]')];
placeButtons.forEach(b=>b.addEventListener('click',()=>{
 category=b.dataset.place;placeButtons.forEach(p=>p.setAttribute('aria-pressed',String(p===b)));
 if(coords)loadPlaces();else placeStatus.textContent='Share your location to find places nearby.';
}));
let photoProviderRetryTimer;
let placeRequestRetryTimer;
async function loadPlaces(retryAttempted=false){
 if(!coords)return;
 clearTimeout(photoProviderRetryTimer);
 clearTimeout(placeRequestRetryTimer);
 placesRequest?.abort();placesRequest=new AbortController();const request=placesRequest;
 const grid=document.querySelector('#places-grid');grid.setAttribute('aria-busy','true');placeStatus.textContent='Finding the places around you…';
 // Use the existing venue service and its supported nightlife categories.
 const categories=[category];
 try {
 const results=await Promise.allSettled(categories.map(c=>json(`/api/nearby-venues?lat=${coords.latitude}&lng=${coords.longitude}&category=${c}&radius=${radius}`,request.signal)));
 if(request!==placesRequest)return;
 const retrySeconds=Math.max(30,...results.filter(r=>r.status==='fulfilled').map(r=>Number(r.value.photo_provider_retry_after)||0));
 if(results.some(r=>r.status==='fulfilled'&&r.value.fallback_from==='google'))photoProviderRetryTimer=setTimeout(()=>{if(!document.hidden)loadPlaces();},retrySeconds*1000);
 const list=[],seen=new Set();for(const r of results)if(r.status==='fulfilled'&&Array.isArray(r.value.places))for(const p of r.value.places){const key=p.id||p.name;if(!seen.has(key)){seen.add(key);list.push(p);}}
 if(!list.length&&(results.every(r=>r.status==='rejected')||results.some(r=>r.status==='fulfilled'&&r.value.error)))throw new Error('Unavailable');
 grid.replaceChildren();
 for(const place of list.slice(0,9)){
 const card=make('article','place-card');const link=make('a');link.href=safeUrl(place.maps_url);link.target='_blank';link.rel='noopener noreferrer';
 const copy=make('div','card-copy');copy.append(make('p','mono',`${place.category==='lodging'?'Short stay':place.category||'Place'} / ${place.distance_km!=null?(Number(place.distance_km)<.1?'< 0.1':Number(place.distance_km).toFixed(1))+' KM':'Nearby'}`),make('h3','',place.name),make('p','',place.address||'View on map'),externalArrowLabel('mono','OPEN IN MAPS'));
 if(place.rating!=null)copy.append(make('p','mono',`★ ${Number(place.rating).toFixed(1)} / ${place.user_ratings_total||0} reviews${place.is_open_now===true?' · Open now':place.is_open_now===false?' · Closed now':''}`));
 if(!place.photo_is_placeholder&&place.photo_url){const media=imageBox(place.photo_url,'');media.querySelector('img')?.addEventListener('error',()=>{clearTimeout(photoProviderRetryTimer);photoProviderRetryTimer=setTimeout(()=>{if(!document.hidden)loadPlaces();},30000);});link.append(media);}
 else if(place.map_preview_url){const media=imageBox(place.map_preview_url,`Street map near ${place.name}`,'Map preview unavailable',true);media.classList.add('place-map-preview');media.append(make('span','map-preview-label','Map preview'));link.append(media);}
 link.append(copy);card.append(link);
 if(place.map_preview_url&&(!place.photo_url||place.photo_is_placeholder)){const credit=make('div','place-map-credit');const geo=make('a','','Powered by Geoapify');geo.href='https://www.geoapify.com/';geo.target='_blank';geo.rel='noopener noreferrer';const osm=make('a','','© OpenStreetMap contributors');osm.href='https://www.openstreetmap.org/copyright';osm.target='_blank';osm.rel='noopener noreferrer';credit.append(geo,make('span','',' · '),osm);card.append(credit);}
 for(const credit of place.photo_attributions||[]){
  const creditEl=make('a','photo-credit');
  if(typeof credit==='string'){creditEl.textContent='Photo: '+credit.replace(/<[^>]*>/g,'');const match=credit.match(/href=["']([^"']+)["']/i);creditEl.href=safeUrl(match?match[1]:place.maps_url);}
  else {creditEl.textContent='Photo: '+(credit.displayName||'Google Maps contributor');creditEl.href=safeUrl(credit.uri||place.maps_url);}
  creditEl.target='_blank';creditEl.rel='noopener noreferrer';card.append(creditEl);
 }
 grid.append(card);observer.observe(card);card.classList.add('reveal');

 }
 if(!list.length){const empty=make('div','feed-empty glass');empty.append(make('h3','','No places found nearby.'),make('p','','Try another category or location.'));grid.append(empty);}
 const attribution=document.querySelector('#place-attribution');attribution.hidden=false;
 const providers=results.filter(r=>r.status==='fulfilled').map(r=>r.value.provider);
 if(providers.includes('geoapify')) { const a=make('a','','© Geoapify');a.href='https://www.geoapify.com/';a.rel='noopener';a.target='_blank';const o=make('a','','OpenStreetMap contributors');o.href='https://www.openstreetmap.org/copyright';o.rel='noopener';o.target='_blank';attribution.replaceChildren(a,document.createTextNode(' · '),o,document.createTextNode(' · Community place data. Venue photos may be unavailable.')); } else attribution.textContent=providers.includes('google')?'Google Maps · Venue details and photos supplied by Google Maps.':'© OpenStreetMap contributors · Community place data. Venue photos may be unavailable.';
 placeStatus.textContent=`${list.length} places found.${results.some(r=>r.status==='fulfilled'&&r.value.stale)?' Showing previously retrieved results while discovery recovers.':''}${results.some(r=>r.status==='rejected')?' Some categories are temporarily unavailable.':''} Nearest first within ${radius/1000} km. Distances are straight-line estimates; check opening hours before heading out.`;
 }catch{if(request!==placesRequest)return;placeStatus.textContent=retryAttempted?'Nearby discovery is temporarily unavailable. Try again or choose another city.':'Nearby discovery is taking a moment. Retrying once…';
 if(!grid.querySelector('.place-card')){grid.replaceChildren();const empty=make('div','feed-empty glass');empty.append(make('h3','','Places are taking a moment.'),make('p','','The venue provider could not return results yet.'));const retry=make('button','button glass','Try again');retry.type='button';retry.addEventListener('click',()=>loadPlaces());empty.append(retry);grid.append(empty);}
 if(!retryAttempted)placeRequestRetryTimer=setTimeout(()=>{if(request===placesRequest&&!document.hidden)loadPlaces(true);},3500);
 }
 finally{if(request===placesRequest)grid.setAttribute('aria-busy','false');}
}
const setCityMenu=value=>{const menu=document.querySelector('#explore-city');if(menu)menu.value=value;};
const cities={accra:{label:'Accra',latitude:5.6037,longitude:-.1870},kumasi:{label:'Kumasi',latitude:6.6885,longitude:-1.6244},takoradi:{label:'Takoradi',latitude:4.9016,longitude:-1.7831},'cape-coast':{label:'Cape Coast',latitude:5.1053,longitude:-1.2466}};
 const cityDialog=document.querySelector('#place-city-dialog');
 const cityDialogInput=document.querySelector('#place-city-dialog-input');
 const cityDialogStatus=document.querySelector('#place-city-dialog-status');
 const openCityDialog=message=>{if(!cityDialog?.showModal)return false;if(message)cityDialogStatus.textContent=message;if(!cityDialog.open)cityDialog.showModal();cityDialogInput.focus();return true;};
 async function resolveArea(query,updateEvents=true,feedback=placeStatus){
 placesRequest?.abort();placesRequest=null;
 areaRequest?.abort();areaRequest=new AbortController();const request=areaRequest;
 const say=message=>{placeStatus.textContent=message;if(feedback!==placeStatus)feedback.textContent=message;};
 say('Finding that city…');
 try {const area=await json('/api/discovery-location?q='+encodeURIComponent(query),request.signal);if(request!==areaRequest)return false;rememberArea(query);coords=area;document.querySelector('#place-location').textContent='Explore '+area.label+' · selected area, not GPS';document.querySelectorAll('[data-location-label]').forEach(el=>el.textContent=area.label+' · area');if(updateEvents&&window.TrybeEventLocation){window.TrybeEventLocation.select({lat:area.latitude,lon:area.longitude,radius:75,location_source:'area'},'places');return true;}await loadPlaces();return true;}
 catch{if(request!==areaRequest)return false;say('We couldn’t locate that city. Try adding the country, for example “Ho, Ghana”.');return false;}
}
 document.querySelector('#explore-city')?.addEventListener('change',e=>{manualPlaceChoice=true;areaRequest?.abort();const selected=cities[e.target.value];if(!selected){if(e.target.value==='north-legon')resolveArea('North Legon, Ghana');if(e.target.value==='haatso')resolveArea('Haatso, Ghana');return;}rememberArea(selected.label+', Ghana');coords=selected;document.querySelector('#place-location').textContent='Explore '+selected.label+' · selected area, not GPS';document.querySelectorAll('[data-location-label]').forEach(el=>el.textContent=selected.label+' · city');if(window.TrybeEventLocation){window.TrybeEventLocation.select({country:'GH',city:selected.label},'places');return;}loadPlaces();});
 document.querySelector('#place-area-form').addEventListener('submit',e=>{e.preventDefault();manualPlaceChoice=true;setCityMenu('');resolveArea(document.querySelector('#place-area').value.trim());});
 document.querySelector('#place-radius').addEventListener('change',e=>{radius=Number(e.target.value);loadPlaces();});
 if(discoveryContext.scope==='gps'&&coords){document.querySelector('#place-location').textContent=discoveryContext.coordinate_source==='area'?'Near your selected area':discoveryContext.coordinate_source==='ip_approximate'?'Near '+(selectedCity||'your area')+' · approximate connection area':'Near your device location';loadPlaces();}
 else if(selectedCity&&countryCode==='GH'&&selectedCity==='Accra'){document.querySelector('#place-location').textContent='Explore Accra · selected city, not GPS';loadPlaces();}
 else if(selectedCity){resolveArea(selectedCity+', '+countryName,false);}
 else if(areaPreference&&!discoveryContext.selected){resolveArea(areaPreference,false);}
 else if(!discoveryContext.selected){document.querySelector('#place-location').textContent='Finding your approximate city…';placeStatus.textContent='Checking your approximate city while device location is requested.';const grid=document.querySelector('#places-grid');grid.setAttribute('aria-busy','true');}
 else{document.querySelector('#place-location').textContent='Choose a city to explore';placeStatus.textContent='Search any city or neighbourhood above, or use device location.';const grid=document.querySelector('#places-grid');grid.setAttribute('aria-busy','false');grid.replaceChildren();const empty=make('div','feed-empty glass');empty.append(make('h3','','Where are you heading?'),make('p','','Choose a city to discover real places around it.'));grid.append(empty);}
 document.querySelectorAll('[data-place-city-picker]').forEach(control=>control.addEventListener('click',event=>{event.preventDefault();cityDialogStatus.textContent='';if(openCityDialog())return;document.querySelector('#place-area').scrollIntoView({behavior:paused?'auto':'smooth',block:'center'});document.querySelector('#place-area').focus({preventScroll:true});}));
 cityDialog?.querySelector('[data-place-city-close]')?.addEventListener('click',()=>cityDialog.close());
 cityDialog?.addEventListener('click',event=>{if(event.target===cityDialog)cityDialog.close();});
 document.querySelector('#place-city-dialog-form')?.addEventListener('submit',async event=>{event.preventDefault();const query=cityDialogInput.value.trim();if(!query)return;manualPlaceChoice=true;setCityMenu('');const submit=event.currentTarget.querySelector('[type="submit"]');submit.disabled=true;try{if(await resolveArea(query,true,cityDialogStatus))cityDialog.close();}finally{submit.disabled=false;}});
 async function loadApproximateCity(force=false){
  if(!force&&(coords||manualPlaceChoice||discoveryContext.selected||areaPreference))return false;
  try{const area=await json('/api/get-location');if(manualPlaceChoice||(!force&&(coords||areaRequest||discoveryContext.selected)))return;
   if(force){try{sessionStorage.removeItem('trybe.discovery-area');}catch{}areaPreference='';}
   coords={latitude:area.latitude,longitude:area.longitude};approximateLocation=true;
   if(force&&window.TrybeEventLocation){window.TrybeEventLocation.select({lat:area.latitude,lon:area.longitude,radius:75,location_source:'ip_approximate'},'places');return true;}
   document.querySelector('#place-location').textContent=`Near ${area.city}, ${area.country} · approximate area from your connection`;
   document.querySelectorAll('[data-location-label]').forEach(el=>el.textContent=area.city+' · approximate');
   await loadPlaces();return true;
  }catch{if(manualPlaceChoice||(!force&&(coords||areaRequest)))return false;if(force&&coords){placeStatus.textContent='Device location is unavailable. Your selected city is still shown; choose another city if needed.';return false;}document.querySelector('#place-location').textContent='Choose a city to explore';placeStatus.textContent='We could not estimate your city. Choose a city above or allow device location.';const grid=document.querySelector('#places-grid');grid.setAttribute('aria-busy','false');grid.replaceChildren();const empty=make('div','feed-empty glass');empty.append(make('h3','','Where are you heading?'),make('p','','Choose a city to discover real places around it.'));grid.append(empty);return false;}
 }
 if(!coords&&!selectedCity&&!areaPreference&&!discoveryContext.selected)loadApproximateCity();
 const locationButtons=[...document.querySelectorAll('[data-location]')];
const locate=()=>{
 if(!navigator.geolocation){manualPlaceChoice=false;placeStatus.textContent='Device location is unavailable. Trying your approximate city instead…';loadApproximateCity(true).then(available=>{if(!available)openCityDialog('Device location is unavailable. Enter a city and country to continue.');});document.querySelector('#places').scrollIntoView();return;}
 manualPlaceChoice=false;placeStatus.textContent='Waiting for your location permission…';locationButtons.forEach(x=>x.disabled=true);
 navigator.geolocation.getCurrentPosition(async position=>{
 try{sessionStorage.removeItem('trybe.discovery-area');}catch{}
 coords=position.coords;approximateLocation=false;manualPlaceChoice=true;document.querySelectorAll('[data-location-label]').forEach(el=>el.textContent='Location on');
 document.querySelector('#place-location').textContent=position.coords.accuracy>1500?'Near your approximate device location · select a neighbourhood for better accuracy':'Near your device location · GPS accuracy ±'+Math.round(position.coords.accuracy)+' m';setCityMenu('');
 locationButtons.forEach(x=>x.disabled=false);if(window.TrybeEventLocation){window.TrybeEventLocation.select({lat:position.coords.latitude,lon:position.coords.longitude,radius:75,location_source:'device'},'places');return;}await loadPlaces();
 // Do not guess a city from coordinates; the existing places endpoint supplies nearby addresses.
 if(newsMode==='local')loadNews(newsMode);
 },async error=>{
 locationButtons.forEach(x=>x.disabled=false);
 const reason=error.code===1?'Location permission is off in your browser.':error.code===3?'Device location timed out.':'Device location is unavailable.';
 placeStatus.textContent=approximateLocation?reason+' Showing an approximate city from your connection.':reason+' Trying your approximate city instead…';
 if(!approximateLocation&&!(await loadApproximateCity(true)))openCityDialog(reason+' Enter a city and country to continue.');
 document.querySelector('#places').scrollIntoView({behavior:paused?'auto':'smooth'});
 },{enableHighAccuracy:true,timeout:15000,maximumAge:60000});
};
locationButtons.forEach(b=>b.addEventListener('click',locate));
document.addEventListener('visibilitychange',()=>{if(document.hidden){video.pause();return;}if(!paused&&!reduced.matches){loadHero();video.play().catch(()=>{});}if(coords&&!document.querySelector('#places-grid')?.getAttribute('aria-busy')?.includes('true'))loadPlaces();});
})();
