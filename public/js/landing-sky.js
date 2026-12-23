(() => {
 const canvas=document.getElementById('night-sky-canvas');if(!canvas)return;const ctx=canvas.getContext('2d');if(!ctx)return;
 const reduced=matchMedia('(prefers-reduced-motion: reduce)');let width=0,height=0,frame=0,last=0,elapsed=0,meteorAt=0,meteors=[];
 let seed=912;const random=()=>{seed=(seed*16807)%2147483647;return(seed-1)/2147483646;};
 const stars=Array.from({length:innerWidth<640?110:165},()=>({x:random(),y:random(),r:.4+random()*1.25,phase:random()*Math.PI*2,depth:.05+random()*.2,blur:random()>.78,bright:random()>.85}));
 const paused=()=>reduced.matches||document.documentElement.classList.contains('paused')||document.documentElement.classList.contains('reduced')||document.hidden;
 function draw(time){ctx.clearRect(0,0,width,height);const scroll=paused()?0:window.scrollY;
  for(const s of stars){const x=s.x*width,y=((s.y*height-scroll*s.depth)%height+height)%height;const alpha=paused()?.5:.18+(.5+.5*Math.sin(time*.65+s.phase))*(s.bright?.65:.35);ctx.globalAlpha=alpha;ctx.fillStyle=document.documentElement.classList.contains('dark')?'#e8e7f0':'#393b50';ctx.shadowColor=ctx.fillStyle;ctx.shadowBlur=s.blur?7:(s.bright?5:0);ctx.beginPath();ctx.arc(x,y,s.r,0,Math.PI*2);ctx.fill();if(s.bright&&!s.blur){ctx.globalAlpha=alpha*.5;ctx.fillRect(x-.35,y-4,.7,8);ctx.fillRect(x-4,y-.35,8,.7);}}
  ctx.shadowBlur=0;ctx.globalAlpha=1;
  if(!paused()&&time>meteorAt){
   const count=random()>.65?2:1;
   for(let i=0;i<count;i++){
    const direction=random()>.3?1:-1;
    meteors.push({start:time+i*.25,x:width*(direction>0?.05+random()*.55:.45+random()*.5),y:height*(.04+random()*.48),vx:direction*(230+random()*150),vy:100+random()*100,life:1.1+random()*.5,tail:100+random()*75});
   }
   meteors=meteors.slice(-(width<640?2:4));
   meteorAt=time+2.2+random()*2.8;
  }
  if(!paused()){
   meteors=meteors.filter(m=>time-m.start<m.life);
   const dark=document.documentElement.classList.contains('dark');
   for(const m of meteors){
    const age=time-m.start;if(age<0)continue;
    const alpha=Math.sin(age/m.life*Math.PI)*.8;
    const x=m.x+age*m.vx,y=m.y+age*m.vy,speed=Math.hypot(m.vx,m.vy);
    const tx=x-m.vx/speed*m.tail,ty=y-m.vy/speed*m.tail;
    const rgb=dark?'255,255,255':'40,42,60';
    const g=ctx.createLinearGradient(tx,ty,x,y);g.addColorStop(0,`rgba(${rgb},0)`);g.addColorStop(1,`rgba(${rgb},${alpha})`);
    ctx.strokeStyle=g;ctx.lineWidth=1.1;ctx.beginPath();ctx.moveTo(tx,ty);ctx.lineTo(x,y);ctx.stroke();
    ctx.fillStyle=`rgba(${rgb},${alpha})`;ctx.shadowColor=ctx.fillStyle;ctx.shadowBlur=6;ctx.beginPath();ctx.arc(x,y,1.1,0,Math.PI*2);ctx.fill();ctx.shadowBlur=0;
   }
  }
 }
 function tick(now){frame=0;if(paused())return;if(now-last<40){frame=requestAnimationFrame(tick);return;}elapsed+=Math.min(.08,(now-last)/1000||0);last=now;draw(elapsed);document.documentElement.style.setProperty('--sky-drift',(-window.scrollY*.025%80)+'px');frame=requestAnimationFrame(tick);}
 function sync(){if(frame)cancelAnimationFrame(frame);frame=0;meteors=[];last=performance.now();if(paused())draw(0);else frame=requestAnimationFrame(tick);}
 function resize(){width=innerWidth;height=innerHeight;const dpr=Math.min(devicePixelRatio||1,1.5);canvas.width=width*dpr;canvas.height=height*dpr;ctx.setTransform(dpr,0,0,dpr,0,0);draw(elapsed);}
 addEventListener('resize',resize,{passive:true});document.addEventListener('visibilitychange',sync);reduced.addEventListener('change',sync);new MutationObserver(sync).observe(document.documentElement,{attributes:true,attributeFilter:['class']});meteorAt=1.5;resize();sync();
})();
