(() => {
 const reduce=matchMedia('(prefers-reduced-motion: reduce)');
 const root=document.documentElement;
 const regions=[...new Set(document.querySelectorAll('.lunar-page > section,.lunar-page > div:not(.lunar-atmosphere),.lunar-standalone > div:not(.lunar-shell-band),.login-story,.login-panel,.workspace-stat,.page-card,.entry-pass,.store-product'))];
 let observer=null,pending=false;
 function update(){pending=false;const y=window.scrollY;root.style.setProperty('--night-blur',y>60?'26px':'18px');const phone=innerWidth<=600;document.body.style.setProperty('--app-glass-blur',reduce.matches?(phone?'16px':'18px'):(y>80?(phone?'20px':'26px'):(phone?'16px':'18px')));if(reduce.matches){document.querySelectorAll('.lunar-atmosphere,.login-story').forEach(el=>el.style.removeProperty('--lunar-travel'));document.querySelectorAll('.lunar-shell-band').forEach(el=>{el.style.removeProperty('--lunar-contract');el.style.removeProperty('--lunar-turn');});return;}
  document.querySelectorAll('.lunar-atmosphere,.login-story').forEach(el=>{const rect=el.getBoundingClientRect();const travel=Math.max(-120,Math.min(120,-rect.top*.09));el.style.setProperty('--lunar-travel',travel+'px');});
  document.querySelectorAll('.lunar-shell-band').forEach(el=>{const r=el.getBoundingClientRect();const p=Math.max(0,Math.min(1,-r.top/180));el.style.setProperty('--lunar-contract',String(1-p*.3));el.style.setProperty('--lunar-turn',(p*50)+'deg');});
 }
 function configure(){observer?.disconnect();regions.forEach(e=>e.classList.remove('lunar-enter'));if(!reduce.matches&&'IntersectionObserver' in window){observer=new IntersectionObserver(entries=>entries.forEach(e=>{if(e.isIntersecting){e.target.classList.add('lunar-enter');observer.unobserve(e.target);}}),{threshold:.03});regions.forEach(e=>observer.observe(e));}update();}
 addEventListener('scroll',()=>{if(!pending){pending=true;requestAnimationFrame(update);}},{passive:true});reduce.addEventListener('change',configure);configure();
})();

// App-owned modal dialogs. Native browser alert/confirm are never overridden.
(() => {
 const approved = new WeakSet();
 let busy=false;
 function show(message, confirmation=true) {
  if (busy) return Promise.resolve(false);
  busy=true;
  return new Promise(resolve => {
   const previous=document.activeElement, dialog=document.createElement('dialog');
   dialog.className='trybe-confirm lunar-panel';
   dialog.setAttribute('aria-labelledby','trybe-confirm-title');
   dialog.setAttribute('aria-describedby','trybe-confirm-message');
   dialog.innerHTML='<h2 id="trybe-confirm-title"></h2><p id="trybe-confirm-message"></p><div class="trybe-confirm-actions"><button type="button" class="glass-btn-secondary" data-cancel></button><button type="button" class="glass-btn-primary" data-continue>Continue</button></div>';
   dialog.querySelector('h2').textContent=confirmation?'Please confirm':'9YT !TRYBE';
   dialog.querySelector('p').textContent=String(message);
   const cancel=dialog.querySelector('[data-cancel]'),next=dialog.querySelector('[data-continue]');
   cancel.textContent=confirmation?'Cancel':'Close'; next.hidden=!confirmation;
   let settled=false;
   function close(result){if(settled)return;settled=true;dialog.close();dialog.remove();busy=false;previous?.focus();resolve(result);}
   cancel.addEventListener('click',()=>close(false));next.addEventListener('click',()=>close(true));
   dialog.addEventListener('cancel',event=>{event.preventDefault();close(false);});
   dialog.addEventListener('click',event=>{if(event.target!==dialog)return;const r=dialog.getBoundingClientRect();if(event.clientX<r.left||event.clientX>r.right||event.clientY<r.top||event.clientY>r.bottom)close(false);});
   document.body.append(dialog);dialog.showModal();cancel.focus();
  });
 }
 window.TrybeUI={
  confirm:message=>show(message,true),alert:message=>show(message,false),
  confirmForm(form,event,message){
   if(approved.has(form)){approved.delete(form);return true;}
   const submitter=event.submitter;show(message).then(ok=>{if(!ok||!form.isConnected)return;approved.add(form);try{form.requestSubmit(submitter?.isConnected?submitter:undefined);}finally{approved.delete(form);}});return false;
  },
  confirmSubmit(trigger,event,message){
   show(message).then(ok=>{if(!ok||!trigger.isConnected)return;if(trigger.form)trigger.form.requestSubmit(trigger);else if(trigger instanceof HTMLAnchorElement)location.assign(trigger.href);});return false;
  }
 };
})();
