/* Niyanta core UI: theme, nav, dropdowns, toasts, modals, confirm, ajax helper, notifications, search shortcut, line items */
(()=>{"use strict";const d=document,$=(s,c=d)=>c.querySelector(s),$$=(s,c=d)=>[...c.querySelectorAll(s)];
const meta=n=>($(`meta[name="${n}"]`)||{}).content||"";
const N=window.Niyanta={base:meta("base-url").replace(/\/$/,""),csrf:meta("csrf-token"),url(p){return this.base+"/"+String(p).replace(/^\//,"")},
async req(p,o={}){const h={"X-Requested-With":"XMLHttpRequest","X-CSRF-Token":N.csrf,Accept:"application/json",...(o.headers||{})};let b=o.body;
if(b&&!(b instanceof FormData)&&typeof b==="object"){h["Content-Type"]="application/x-www-form-urlencoded";b=new URLSearchParams({...b,_token:N.csrf})}
else if(b instanceof FormData&&!b.has("_token")){b.append("_token",N.csrf)}
let r;try{r=await fetch(p.startsWith("http")?p:N.url(p),{method:o.method||(b?"POST":"GET"),headers:h,body:b,credentials:"same-origin",signal:o.signal})}catch(e){throw Object.assign(new Error(e.name==="AbortError"?"The request was cancelled.":"Cannot reach the server: "+(navigator.onLine?"the connection failed or was blocked":"this device is offline")+" ("+(e.message||e.name)+")"),{status:0,offline:true,cause:e})}let j={};try{j=await r.json()}catch(e){}
if(!r.ok){throw Object.assign(new Error(j.error||("Request failed: HTTP "+r.status+(r.statusText?" "+r.statusText:"")+(r.status===413?" (the upload is too large)":r.status===419?" (your session expired, reload the page)":r.status>=500?" (server error)":""))),{status:r.status,data:j})}return j},
/* shared GET for polls: callers on one page share the request in flight and an answer younger than age ms */
poll(p,age=15e3){const c=N._pc||(N._pc={}),x=c[p];if(x&&(x.w||Date.now()-x.t<age))return x.w||Promise.resolve(x.j);const e=c[p]={t:0};e.w=N.req(p).then(j=>{e.t=Date.now();e.j=j;e.w=null;return j},er=>{delete c[p];throw er});return e.w},
toast(m,t="ok"){const w=$("[data-toasts]");if(!w)return;const el=d.createElement("div");el.className="toast"+(t==="error"||t==="info"?" "+t:"");el.innerHTML='<span class="t-ic">'+(t==="error"?"!":t==="info"?"i":"✓")+"</span>";el.append(m);w.append(el);setTimeout(()=>el.remove(),4500)},
/* the clipboard API exists on https only: a workspace on plain http copies the old way (inside the open dialog, the rest of the page is inert) */
async copy(t){try{return await navigator.clipboard.writeText(t)}catch(e){const a=d.activeElement,x=d.createElement("textarea");x.value=t;x.style.cssText="position:fixed;top:0;opacity:0";(a?.closest("dialog[open]")||d.body).append(x);x.select();const ok=d.execCommand("copy");x.remove();a?.focus?.();if(!ok)throw e}},
esc(s){return String(s??"").replace(/[&<>"']/g,c=>({"&":"&amp;","<":"&lt;",">":"&gt;",'"':"&quot;","'":"&#39;"}[c]))},
fmtMoney(v){return(Number(v)||0).toLocaleString(undefined,{minimumFractionDigits:2,maximumFractionDigits:2})}};
/* report JavaScript errors to Audit log > Error logs (max 5 per page) */
let errN=0;const report=o=>{if(errN++>4||!navigator.sendBeacon)return;try{navigator.sendBeacon(N.url("errors/client"),new Blob([JSON.stringify({...o,page:location.pathname+location.search})],{type:"application/json"}))}catch(e){}};
addEventListener("error",e=>{if(e.message)report({message:e.message,source:(e.filename||"").replace(location.origin,""),line:e.lineno,column:e.colno,stack:e.error&&e.error.stack})});
addEventListener("unhandledrejection",e=>{const r=e.reason||{};report({message:"Unhandled promise rejection: "+(r.message||String(r)),stack:r.stack})});
/* theme (guests keep their choice in localStorage) */
const html=d.documentElement,guest=html.dataset.guest==="1",applyTheme=p=>{html.dataset.pref=p;html.dataset.theme=p==="system"?(matchMedia("(prefers-color-scheme: dark)").matches?"dark":"light"):p;$$("[data-theme-set]").forEach(b=>b.classList.toggle("on",b.dataset.themeSet===p))};
applyTheme(html.dataset.pref||"system");
matchMedia("(prefers-color-scheme: dark)").addEventListener("change",()=>{if(html.dataset.pref==="system")applyTheme("system")});
d.addEventListener("click",e=>{const t=e.target.closest("[data-theme-set]");if(!t)return;applyTheme(t.dataset.themeSet);try{localStorage.setItem("ny-theme",t.dataset.themeSet)}catch(x){}if(!guest)N.req("account/theme",{body:{theme:t.dataset.themeSet}}).catch(()=>{})});
/* password show/hide */
const sprite=meta("icons");
$$('input[type=password]').forEach(i=>{if(i.closest(".pw-wrap"))return;const w=d.createElement("span");w.className="pw-wrap";i.parentNode.insertBefore(w,i);w.append(i);const b=d.createElement("button");b.type="button";b.className="pw-toggle";b.setAttribute("aria-label","Show password");const ic=n=>`<svg class="ic"><use href="${sprite}#${n}"/></svg>`;b.innerHTML=ic("eye");b.addEventListener("click",()=>{const s=i.type==="password";i.type=s?"text":"password";b.innerHTML=ic(s?"eye-off":"eye");b.setAttribute("aria-label",s?"Hide password":"Show password");i.focus()});w.append(b)});
/* mobile nav */
d.addEventListener("click",e=>{if(e.target.closest("[data-nav-toggle]"))$("#app")?.classList.toggle("nav-open");else if(e.target.closest("[data-nav-close]"))$("#app")?.classList.remove("nav-open")});
/* close dropdowns on outside click / escape; [data-dd-close] items (e.g. the current status) just close the menu; a form sent from a menu closes it and marks it busy until the page reloads */
d.addEventListener("click",e=>{const c=e.target.closest("[data-dd-close]");if(c){e.preventDefault();c.closest("details")?.removeAttribute("open")}});
d.addEventListener("submit",e=>{if(e.defaultPrevented)return;const x=e.target.closest("details.dd");if(x&&x.querySelector(".dd-menu")?.contains(e.target)){x.removeAttribute("open");x.setAttribute("aria-busy","true")}});
addEventListener("pageshow",()=>$$("details.dd[aria-busy]").forEach(x=>x.removeAttribute("aria-busy")));
d.addEventListener("click",e=>{$$("details.dd[open]").forEach(x=>{if(!x.contains(e.target))x.removeAttribute("open")})});
d.addEventListener("keydown",e=>{if(e.key==="Escape")$$("details.dd[open]").forEach(x=>x.removeAttribute("open"));
if(e.key==="/"&&!/INPUT|TEXTAREA|SELECT/.test(d.activeElement?.tagName||"")&&!d.activeElement?.isContentEditable){const s=$("[data-search]");if(s){e.preventDefault();s.focus()}}});
/* dropdowns inside scrolling boxes (tables): float the menu above the page so it is never cut off; opens upward near the bottom of the window */
d.addEventListener("toggle",e=>{const x=e.target;if(!x.matches||!x.matches("details.dd"))return;const m=$(".dd-menu",x);if(!m)return;if(!x.open||!x.closest(".table-wrap,.ts-scroll,.tld-scroll,.crm-prof")){m.classList.remove("dd-float");m.style.cssText="";return}
const r=x.getBoundingClientRect();m.classList.add("dd-float");const h=m.offsetHeight,w=m.offsetWidth,down=r.bottom+8+h<=innerHeight-8;m.style.top=(down?r.bottom+8:Math.max(8,r.top-8-h))+"px";m.style.left=Math.max(8,Math.min(r.right-w,innerWidth-w-8))+"px"},true);
addEventListener("scroll",()=>$$("details.dd[open] .dd-float").forEach(m=>{m.closest("details").open=false}),{passive:true,capture:true});
/* sidebar sections are always listed in full (no collapsing); the sidebar scrolls when it is taller than the window */
/* instant search: grouped results dropdown under the top-bar search (keyboard friendly) */
const sIn=$("[data-search]");if(sIn){const form=sIn.closest("form"),pop=d.createElement("div");pop.className="search-pop hide";pop.setAttribute("role","listbox");form.append(pop);let t,ctl,idx=-1;
const items=()=>$$(".sp-item",pop),mark=i=>{const a=items();idx=Math.max(-1,Math.min(i,a.length-1));a.forEach((x,k)=>x.classList.toggle("on",k===idx));a[idx]?.scrollIntoView({block:"nearest"})};
const close=()=>{pop.classList.add("hide");idx=-1};
const render=j=>{if(!j.groups.length){pop.innerHTML='<div class="sp-empty">No matches for “'+N.esc(j.q)+'”</div>';return}
pop.innerHTML=j.groups.map(g=>'<div class="sp-group" style="--gc:var(--'+N.esc(g.color)+')"><div class="sp-head"><span class="dot"></span>'+N.esc(g.label)+'<span class="n">'+g.count+'</span></div>'+g.items.slice(0,5).map(r=>'<a class="sp-item" role="option" href="'+N.esc(r.url_abs)+'"><span class="sp-ic"><svg class="ic"><use href="'+meta("icons")+'#'+N.esc(r.icon||g.icon)+'"/></svg></span><div><b>'+N.esc(r.title)+'</b>'+(r.meta?'<small>'+N.esc(r.meta)+'</small>':'')+'</div></a>').join("")+'</div>').join("")+'<a class="sp-foot" href="'+N.esc(j.all_url)+'"><span>See all '+j.total+' results</span><span class="kbd">Enter</span></a>'};
sIn.addEventListener("input",()=>{clearTimeout(t);const q=sIn.value.trim();if(q.length<2){close();return}t=setTimeout(async()=>{try{ctl?.abort();ctl=new AbortController();const r=await fetch(N.url("search")+"?q="+encodeURIComponent(q),{headers:{Accept:"application/json","X-Requested-With":"XMLHttpRequest"},signal:ctl.signal,credentials:"same-origin"});const j=await r.json();if(sIn.value.trim()!==q)return;render(j);pop.classList.remove("hide");idx=-1}catch(e){}},220)});
sIn.addEventListener("keydown",e=>{if(pop.classList.contains("hide"))return;if(e.key==="ArrowDown"){e.preventDefault();mark(idx+1)}else if(e.key==="ArrowUp"){e.preventDefault();mark(idx-1)}else if(e.key==="Enter"&&idx>=0){e.preventDefault();items()[idx].click()}else if(e.key==="Escape"){close()}});
sIn.addEventListener("focus",()=>{if(pop.innerHTML&&sIn.value.trim().length>1)pop.classList.remove("hide")});
d.addEventListener("click",e=>{if(!form.contains(e.target))close()})}
/* automatic scheduler: background beacon when the server asks for it */
if(meta("cron-due")&&navigator.sendBeacon){setTimeout(()=>{try{navigator.sendBeacon(N.url("cron/tick"))}catch(e){}},1500)}
/* tables never scroll sideways. A table wider than its box: 1 tightens (.t-tight); 2 hides the columns whose header has .t-opt (.t-fold); 3 shows each row as a labelled card (.t-stack). A step that makes rows much taller is skipped. Tables with their own phone layout stop at step 2. */
const tOwn=".crm-rt,.ta-rtable,.ap-table,.crm-items",tLab=t=>{const h=[],o=[],hr=t.tHead?.rows;let i=0;if(hr?.length)for(const c of hr[hr.length-1].cells){const x=c.querySelector(":scope>.sr:only-child")&&c.childNodes.length<2?"":c.textContent.trim(),op=c.classList.contains("t-opt");for(let k=0;k<(c.colSpan||1);k++){o[i]=op;h[i++]=x}}for(const b of t.tBodies)for(const r of b.rows){if(r.dataset.tl)continue;r.dataset.tl=1;let j=0,m=0;for(const c of r.cells){const x=c.colSpan>1?"":h[j]||"";if(!c.hasAttribute("data-label"))c.setAttribute("data-label",x);if(!x)c.classList.add("t-nl");if(c.colSpan<2&&o[j])c.classList.add("t-off");const k=c.querySelector(":scope>input[type=checkbox]:only-child");if(k&&!x)c.classList.add("t-chk");else if(!k&&!m){m=1;c.classList.add("t-main")}j+=c.colSpan||1}}},tRowH=t=>{const r=t.tBodies[0]?.rows;if(!r?.length)return 0;let s=0;const n=Math.min(r.length,12);for(let i=0;i<n;i++)s+=r[i].offsetHeight;return s/n},tFit=t=>{const w=t.parentElement,cs=getComputedStyle(w),W=w.clientWidth-parseFloat(cs.paddingLeft)-parseFloat(cs.paddingRight),n=t.rows.length;if(W<=0||(t._w===W&&t._n===n))return;t._w=W;t._n=n;const C=t.classList;C.remove("t-tight","t-fold","t-stack");if(t.offsetWidth<=W+1)return;tLab(t);const h0=tRowH(t),ok=()=>t.offsetWidth<=W+1&&tRowH(t)<=h0*1.5+4;C.add("t-tight");if(ok())return;if(t.querySelector("thead .t-opt")){C.add("t-fold");if(ok())return}if(t.matches(tOwn))return;C.remove("t-fold");C.add("t-stack")},tRO=new ResizeObserver(es=>requestAnimationFrame(()=>es.forEach(e=>{const t=e.target.matches("table")?e.target:e.target.querySelector(":scope>table.table");t&&tFit(t)}))),tInit=c=>$$("table.table",c).forEach(t=>{if(t._fit)return;t._fit=1;tRO.observe(t.parentElement);tRO.observe(t);tFit(t)});
tInit(d);new MutationObserver(ms=>{for(const m of ms)for(const n of m.addedNodes)if(n.nodeType===1&&(n.matches("table.table")||n.querySelector("table.table")))tInit(n.parentElement||d)}).observe(d.body,{childList:true,subtree:true});
/* toasts auto-hide */
$$(".toast").forEach(t=>setTimeout(()=>t.remove(),5000));
/* confirm forms & buttons */
/* a form that is on its way cannot be sent twice (double click, Enter twice); scripts that send a form themselves (preventDefault) guard it on their own */
let sent=[];const unlock=f=>{sent=sent.filter(x=>x!==f);delete f._sent;(f._off||[]).forEach(b=>b.disabled=false);f._off=null};addEventListener("pageshow",()=>sent.forEach(unlock));
d.addEventListener("submit",e=>{const f=e.target;if(f._sent){e.preventDefault();e.stopImmediatePropagation();return}if(f.dataset.confirm&&!confirm(f.dataset.confirm)){e.preventDefault();return}
if((e.submitter?.getAttribute("formmethod")||f.getAttribute("method")||"get").toLowerCase()!=="post")return;setTimeout(()=>{if(e.defaultPrevented||f.dataset.noLock!==undefined)return;f._sent=1;sent.push(f);f._off=[...f.elements].filter(b=>b.type==="submit"&&!b.disabled);f._off.forEach(b=>b.disabled=true);setTimeout(()=>unlock(f),8000)},0)},true);
d.addEventListener("click",e=>{const a=e.target.closest("[data-confirm]:not(form)");if(a&&!confirm(a.dataset.confirm)){e.preventDefault();e.stopPropagation()}},true);
/* modals: <button data-modal="id">, <dialog id class="modal"> with [data-close] */
d.addEventListener("click",e=>{const o=e.target.closest("[data-modal]");if(o){e.preventDefault();const m=d.getElementById(o.dataset.modal);if(m){m.showModal();const f=m.querySelector("[autofocus],input:not([type=hidden]),select,textarea");f&&f.focus()}}
const c=e.target.closest("[data-close]");if(c)c.closest("dialog")?.close();
if(e.target.tagName==="DIALOG"&&e.target.classList.contains("modal")){const r=e.target.getBoundingClientRect();if(e.clientX<r.left||e.clientX>r.right||e.clientY<r.top||e.clientY>r.bottom)e.target.close()}});
$$("dialog[data-open]").forEach(m=>m.showModal());
/* auto-submit selects in filter bars */
d.addEventListener("change",e=>{if(e.target.matches("[data-autosubmit]"))e.target.form.requestSubmit()});
/* searchable client, project, task and service dropdowns: the select stays the field (value, label, validation, change event), its list opens with a search box on top. Any other select: data-find */
const SF='select[name=client],select[name=client_id],select[name=project],select[name=project_id],select[name=task_id],select[name=depends_on_id],select[name="service_ids[]"],select[data-find]';let sf=null,sfY=null;
const sfOpts=()=>[...sf.el.options].filter(o=>!o.hidden&&!o.disabled&&o.style.display!=="none"),
sfMark=i=>{sf.at=i;[...sf.ul.children].forEach((x,n)=>{x.classList.toggle("at",n===i);if(n===i&&x.dataset.i)x.scrollIntoView({block:"nearest"})});const x=sf.ul.children[i];x&&x.dataset.i?sf.q.setAttribute("aria-activedescendant",x.id):sf.q.removeAttribute("aria-activedescendant")},
sfDraw=()=>{const w=sf.q.value.trim().toLowerCase().split(/\s+/).filter(Boolean),l=sfOpts().filter(o=>!w.length||(o.value!==""&&w.every(x=>o.text.toLowerCase().includes(x))));
sf.ul.innerHTML=l.map((o,n)=>'<li id="sf-'+n+'" role="option" data-i="'+o.index+'" aria-selected="'+o.selected+'"'+(o.value===""?' class="none"':"")+">"+N.esc(o.text)+"</li>").join("")||'<li class="none empty">Nothing found</li>';sfMark(w.length?0:Math.max(0,l.findIndex(o=>o.selected)))},
sfClose=f=>{if(!sf)return;const{el,box}=sf;sf=null;box.remove();el.classList.remove("sf-on");if(f)el.focus()},
sfPlace=()=>{const r=sf.el.getBoundingClientRect(),v=window.visualViewport,H=v?v.height:innerHeight,W=d.documentElement.clientWidth;if(!r.width||r.bottom<0||r.top>innerHeight)return sfClose();
const w=Math.min(Math.max(r.width,270),W-16),b=H-r.bottom-14,t=r.top-14,dn=b>=260||b>=t;Object.assign(sf.box.style,{width:w+"px",left:Math.max(8,Math.min(r.left,W-w-8))+"px",maxHeight:Math.max(150,Math.min(340,dn?b:t))+"px",top:dn?r.bottom+6+"px":"auto",bottom:dn?"auto":innerHeight-r.top+6+"px"})},
/* userPick: a person chose it (scripts that fill selects send untrusted events too) */
sfPick=i=>{const{el}=sf,same=el.selectedIndex===i;sfClose(1);if(same)return;el.selectedIndex=i;["input","change"].forEach(t=>el.dispatchEvent(Object.assign(new Event(t,{bubbles:true}),{userPick:true})))},
sfOpen=(el,c="")=>{sfClose();const box=d.createElement("div"),n=/assignee_id\]$/.test(el.name)?" people":/task|depends/.test(el.name)?" tasks":/project/.test(el.name)?" projects":/client/.test(el.name)?" clients":/service/.test(el.name)?" services":"";box.className="sf-pop";box.setAttribute("popover","manual");
box.innerHTML='<input type="search" role="combobox" aria-expanded="true" aria-controls="sf-list" aria-autocomplete="list" autocomplete="off" spellcheck="false" placeholder="Search'+n+'…" aria-label="Search'+n+'"><ul id="sf-list" role="listbox"></ul>';
/* inside the open dialog: everything outside a modal dialog is inert */
(el.closest("dialog")||d.body).append(box);sf={el,box,q:$("input",box),ul:$("ul",box)};const{q,ul}=sf;el.classList.add("sf-on");if(box.showPopover)box.showPopover();q.value=c;sfPlace();if(!sf)return;sfDraw();q.focus();
q.addEventListener("input",sfDraw);ul.addEventListener("mousedown",e=>e.preventDefault());ul.addEventListener("click",e=>{const x=e.target.closest("[data-i]");if(x)sfPick(+x.dataset.i)});
q.addEventListener("keydown",e=>{const k=e.key,m=$$("[data-i]",ul).length;if(k==="ArrowDown"||k==="ArrowUp"){e.preventDefault();if(m)sfMark((sf.at+(k==="ArrowDown"?1:-1)+m)%m)}
else if(k==="Enter"){e.preventDefault();const x=ul.children[sf.at];if(x&&x.dataset.i)sfPick(+x.dataset.i)}else if(k==="Escape"){e.preventDefault();e.stopPropagation();sfClose(1)}else if(k==="Tab")sfClose(1)})},
sfHit=e=>{const x=e.target.closest?.(SF);return x&&!x.disabled&&!x.multiple?x:null},sfTap=x=>sf&&sf.el===x?sfClose(1):sfOpen(x);
d.addEventListener("mousedown",e=>{const x=e.button?null:sfHit(e);if(x){e.preventDefault();sfTap(x)}else if(sf&&!sf.box.contains(e.target))sfClose()});
/* touch: a tap opens the list too (a scroll does not) and the phone's own picker stays closed */
d.addEventListener("touchstart",e=>{sfY=sfHit(e)?e.touches[0].clientY:null},{passive:true});
d.addEventListener("touchend",e=>{const x=sfHit(e);if(!x||sfY===null||Math.abs(e.changedTouches[0].clientY-sfY)>10)return;e.preventDefault();sfTap(x)},{passive:false});
d.addEventListener("keydown",e=>{const x=sfHit(e);if(!x||e.ctrlKey||e.metaKey||e.altKey)return;const c=e.key.length===1&&e.key!==" ";if(c||["Enter"," ","ArrowDown","ArrowUp"].includes(e.key)){e.preventDefault();sfOpen(x,c?e.key:"")}});
addEventListener("resize",()=>sf&&sfPlace());d.addEventListener("scroll",e=>{if(sf&&!sf.box.contains(e.target))sfPlace()},true);
/* list search: clearing the box (typing it empty or its clear button) drops the filter at once, no Enter needed */
const sClr=e=>{const t=e.target;if(!t.matches?.('input[type=search][name]:not([data-search]):not([data-filter-list])')||t.value!==""||!t.form||(t.form.method||"get").toLowerCase()!=="get")return;if(new URLSearchParams(location.search).get(t.name))t.form.requestSubmit()};d.addEventListener("input",sClr);d.addEventListener("search",sClr,true);
/* bulk selection: [data-check-all=form id] toggles that form's ids[] boxes; [data-check-count] shows how many are ticked; [data-check-need] buttons need one */
const ck=f=>$$('input[name="ids[]"][form="'+f+'"]'),cku=f=>{const n=ck(f).filter(x=>x.checked).length;$$('[data-check-count="'+f+'"]').forEach(x=>x.textContent=n);$$('[data-check-need="'+f+'"]').forEach(x=>x.disabled=!n);const a=$('[data-check-all="'+f+'"]');if(a){const t=ck(f).length;a.checked=t>0&&n===t;a.indeterminate=n>0&&n<t}};
d.addEventListener("change",e=>{const a=e.target.closest("[data-check-all]");if(a){ck(a.dataset.checkAll).forEach(x=>x.checked=a.checked);cku(a.dataset.checkAll)}else if(e.target.matches('input[name="ids[]"][form]'))cku(e.target.getAttribute("form"))});
$$("[data-check-all]").forEach(a=>cku(a.dataset.checkAll));
/* copy to clipboard */
d.addEventListener("click",e=>{const c=e.target.closest("[data-copy]");if(!c)return;e.preventDefault();N.copy(c.dataset.copy).then(()=>N.toast("Copied to clipboard"),()=>N.toast("The browser did not allow copying.","error"))});
/* notifications dropdown */
const nd=$("[data-notif]");if(nd){const bn=$("[data-notif-n]",nd);let at=Date.now();const load=async()=>{at=Date.now();try{const j=await N.req("notifications/feed"),l=$("[data-notif-list]",nd);
l.innerHTML=j.items.length?j.items.map(n=>`<a class="notif ${n.read_at?"":"unread"}" href="${N.esc(n.url||N.url("notifications"))}" data-nid="${n.id}"><span class="notif-ic">${n.ic}</span><span class="grow"><span class="notif-t">${N.esc(n.title)}</span>${n.body?`<span class="notif-b">${N.esc(n.body)}</span>`:""}<span class="notif-b">${N.esc(n.ago)}</span></span>${n.read_at?"":'<i class="notif-dot" role="img" aria-label="Unread"></i>'}</a>`).join("")+(j.unread?'<button type="button" class="btn sm ghost mt" data-read-all>Mark all as read</button>':""):'<div class="muted small center" style="padding:16px">You are all caught up ✨</div>';
const n=j.unread>99?"99+":j.unread;bn.hidden=!j.unread;bn.textContent=n;bn.parentNode.setAttribute("aria-label","Notifications"+(j.unread?`, ${n} unread`:""))}catch(e){}};
/* back on this tab after a minute or more: the number is refreshed */
d.addEventListener("visibilitychange",()=>{if(!d.hidden&&Date.now()-at>=6e4)load()});
nd.addEventListener("toggle",()=>{if(nd.open)load()});
nd.addEventListener("click",e=>{const a=e.target.closest("[data-nid]");if(a)N.req("notifications/read",{body:{id:a.dataset.nid}}).catch(()=>{});if(e.target.closest("[data-read-all]")){e.preventDefault();N.req("notifications/read",{body:{all:1}}).then(load)}})}
/* tabs: [data-tabs] > [data-tab=id]; panels [data-panel=id] */
$$("[data-tabs]").forEach(t=>{const show=id=>{$$("[data-tab]",t).forEach(b=>b.classList.toggle("active",b.dataset.tab===id));$$("[data-panel]").forEach(p=>{if(p.dataset.group===t.dataset.tabs)p.classList.toggle("hide",p.dataset.panel!==id)});try{history.replaceState(null,"","#"+id)}catch(e){}};
t.addEventListener("click",e=>{const b=e.target.closest("[data-tab]");if(b){e.preventDefault();show(b.dataset.tab)}});const h=location.hash.slice(1);show($(`[data-tab="${h}"]`,t)?h:$("[data-tab]",t)?.dataset.tab)});
/* tab rows wider than the screen: bring the open tab into view */
/* a label without "for" belongs to the one control next to it; cut off text shows in full on hover */
$$(".field>label:not([for])").forEach((l,i)=>{const p=l.parentElement,c=$$("input:not([type=hidden]),select,textarea",p);if(c.length!==1||l.contains(c[0])||c[0].matches("[type=radio],[type=checkbox]"))return;c[0].id=c[0].id||"fl"+i;l.htmlFor=c[0].id});
d.addEventListener("mouseover",e=>{const t=e.target.closest&&e.target.closest(".truncate");if(t&&!t.title&&t.scrollWidth>t.clientWidth)t.title=t.textContent.trim().replace(/\s+/g," ")});
$$('.tabs .active,.set-nav .active').forEach(a=>{const p=a.closest('.tabs-wrap')||a.parentElement;if(p.scrollWidth>p.clientWidth+1){const r=a.getBoundingClientRect(),q=p.getBoundingClientRect();p.scrollLeft+=r.left-q.left-(q.width-r.width)/2}});
/* level columns: no empty space beside cards. Two columns (.g-side, .g-main, ...): the last cards of a longer main column take the full width, or the last side cards move to a shorter main column, or the side cards go in a row below one long card. .masonry: each card goes to the shortest column. A small rest is spread over the cards of the shorter column. Only the placement changes, never the DOM, so forms, focus and tab order stay. */
$$(".g-side,.g-main:not(.mt-cols),.ta-split,.form-split,.tlayout,.masonry").forEach(g=>{const G=18,lim=c=>Math.max(170,90*c.length),mas=g.classList.contains("masonry"),seen=x=>x.getClientRects().length>0,H=x=>x.offsetHeight,sum=l=>l.reduce((a,x)=>a+H(x)+G,l.length?-G:0),kids=e=>[...e.children].filter(x=>!x.matches("dialog,script,style,link,template,noscript,input[type=hidden]"));let plan=null,used=[],w=-1,n=-1,raf=0;const t0=Date.now();
const wrap=c=>!c.matches(".card,.tt-card,.tile,details")&&getComputedStyle(c).backgroundColor==="rgba(0, 0, 0, 0)"&&kids(c).some(x=>x.matches(".card,.tt-card,.dw,details,section,form,.grid"));
const all=()=>mas?kids(g):kids(g).flatMap(c=>wrap(c)?kids(c):[c]);
const ord=l=>l.filter(seen).map((x,i)=>[+getComputedStyle(x).order||0,i,x]).sort((a,b)=>a[0]-b[0]||a[1]-b[1]).map(a=>a[2]);
const clear=()=>{g.classList.remove("flow");g.style.gridTemplateColumns="";$$(".flow-c",g).forEach(c=>c.classList.remove("flow-c"));used.forEach(x=>{x.style.gridColumn=x.style.gridRow=x.style.minHeight=""});used=[]};
/* rows are 2px high: a card starts at a pixel and spans its own height */
const put=(x,c,y)=>{x.style.gridColumn=c;x.style.gridRow=`${Math.round(y/2)+1}/span ${Math.ceil(H(x)/2)}`};
const place=()=>{const{head,cols,tail,tpl}=plan;used.forEach(x=>x.style.minHeight="");let y=0;head.forEach(x=>{put(x,"1/-1",y);y+=H(x)+G});
if(cols.length){const fill=(c,i)=>{let q=y;c.forEach(x=>{put(x,i+1,q);q+=H(x)+G});return q},b=cols.map(fill),m=Math.max(...b);cols.forEach((c,i)=>{const r=m-b[i];let e=c.filter(x=>x.matches(".card,.tt-card,.tile,.dw,.grid"));const gr=e.filter(x=>x.matches("[data-grow]"));const ng=e.filter(x=>!x.matches(".crm-bal,.tile"));if(gr.length)e=gr;else if(ng.length)e=ng;if(!e.length)e=c.slice(-1);if(r>1&&g.dataset.fill!=="no"&&(tpl||r<=lim(c)*1.5)){e.forEach(x=>x.style.minHeight=H(x)+r/e.length+"px");fill(c,i)}});y=m}
/* two cards without content share the last row */
const no=x=>x&&!tpl&&!mas&&x.matches(".dw")&&$(".empty",x);for(let i=0;i<tail.length;i++){const x=tail[i],z=tail[i+1];if(no(x)&&no(z)){x.style.gridColumn=1;z.style.gridColumn=2;const h=Math.max(H(x),H(z));x.style.minHeight=z.style.minHeight=h+"px";put(x,1,y);put(z,2,y);y+=h+G;i++}else{put(x,"1/-1",y);y+=H(x)+G}}};
const apply=()=>{if(!mas)kids(g).filter(wrap).forEach(c=>c.classList.add("flow-c"));g.classList.add("flow");const{head,cols,tail,tpl}=plan;if(tpl)g.style.gridTemplateColumns=`repeat(${tpl},minmax(0,1fr))`;used=[...head,...cols.flat(),...tail];head.concat(tail).forEach(x=>x.style.gridColumn="1/-1");cols.forEach((c,i)=>c.forEach(x=>x.style.gridColumn=i+1));place()};
const masonry=(l,k)=>{const head=[];while(l.length&&l[0].offsetWidth>g.clientWidth*.9)head.push(l.shift());const go=t=>{const c=[...Array(k)].map(()=>[]),b=Array(k).fill(0);l.slice(0,l.length-t).forEach(x=>{const i=b.indexOf(Math.min(...b));c[i].push(x);b[i]+=H(x)+G});return{c,d:Math.max(...b)-Math.min(...b)}};let r=go(0),t=0;for(let i=1;i<l.length;i++){const q=go(i);if(r.d>170&&q.d<r.d-40){r=q;t=i}}return{head,cols:l.length?r.c:[],tail:t?l.slice(-t):[]}};
const below=(M,S)=>{const k=Math.min(S.length,3),c=[...Array(k)].map(()=>[]);S.forEach((x,i)=>c[i%k].push(x));return{head:M,cols:c,tail:[],tpl:k}};
const choose=()=>{const cs=getComputedStyle(g),k=cs.display==="grid"?cs.gridTemplateColumns.split(" ").length:1;if(k<2||H(g)>16000)return null;if(mas){const l=ord(kids(g));return l.length>1?masonry(l,k):null}
const c=kids(g).filter(seen);if(k!==2||c.length!==2)return null;const[M,S]=c.map(x=>ord(wrap(x)?kids(x):[x]));if(!M.length||!S.length)return null;const m=sum(M),s=sum(S);let d=Math.abs(m-s),at;if(d<=24)return null;
if(m>s){at=M.length;for(let i=1;i<M.length;i++){const e=Math.abs(sum(M.slice(0,i))-s);if(e<d){d=e;at=i}}return d<=lim(sum(M.slice(0,at))<s?M.slice(0,at):S)?{head:[],cols:[M.slice(0,at),S],tail:M.slice(at)}:below(M,S)}
at=S.length;for(let i=S.length-1;i>0;i--){const e=Math.abs(m+G+sum(S.slice(i))-sum(S.slice(0,i)));if(e<d){d=e;at=i}}return d<=lim(M.concat(S.slice(at)))?{head:[],cols:[M.concat(S.slice(at)),S.slice(0,at)],tail:[]}:below(M,S)};
/* chosen on load and when the width or the visible cards change; while somebody types only the positions follow */
const run=()=>{if(!seen(g)){if(plan){clear();plan=null;w=-1}return}const v=all().filter(seen).length;if(g.clientWidth!==w||v!==n||Date.now()-t0<1500){clear();w=g.clientWidth;n=v;g.style.alignItems="start";plan=choose();g.style.alignItems="";if(plan)apply()}else if(plan)place()};
run();const ro=new ResizeObserver(()=>{cancelAnimationFrame(raf);raf=requestAnimationFrame(run)});ro.observe(g);all().forEach(x=>ro.observe(x));addEventListener("beforeprint",clear);addEventListener("afterprint",()=>{w=-1;run()})});
/* line items calculator: table[data-line-items] with template row; inputs name="items[i][field]" */
$$("[data-line-items]").forEach(tb=>{const body=$("tbody",tb),tpl=$("template",tb.parentElement)||$("template",tb),form=tb.closest("form");let idx=body.children.length;
const calc=()=>{let sub=0,tax=0;$$("tr",body).forEach(r=>{const q=+($("[data-f=quantity]",r)?.value||0),p=+($("[data-f=unit_price]",r)?.value||0),t=+($("[data-f=tax_rate]",r)?.value||0),a=Math.round(q*p*100+1e-6)/100;sub+=a;tax+=a*t/100;const o=$("[data-f=amount]",r);if(o)o.textContent=N.fmtMoney(a)});
const disc=Math.min(Math.max(0,+(form.querySelector("[name=discount]")?.value||0)),sub+tax),set=(k,v)=>{const el=form.querySelector(`[data-total=${k}]`);if(el)el.textContent=N.fmtMoney(v)};set("subtotal",sub);set("tax",tax);set("discount",disc);set("total",Math.max(0,sub+tax-disc))};
const add=()=>{const h=tpl.innerHTML.replace(/__i__/g,idx++);body.insertAdjacentHTML("beforeend",h);calc()};
form.addEventListener("input",calc);form.addEventListener("click",e=>{if(e.target.closest("[data-add-line]")){e.preventDefault();add()}const rm=e.target.closest("[data-remove-line]");if(rm){e.preventDefault();if(body.children.length>1){rm.closest("tr").remove();calc()}}});
if(!body.children.length)add();calc()});
/* simple fetch-forms: form[data-ajax] posts and shows toast, optional data-reload */
d.addEventListener("submit",async e=>{const f=e.target;if(e.defaultPrevented||!f.matches("form[data-ajax]"))return;e.preventDefault();const b=e.submitter;if(b)b.disabled=true;try{const j=await N.req(f.action,{body:new FormData(f)});N.toast(j.message||"Saved",j.already?"info":"ok");if(f.dataset.reload!==undefined)location.reload();f.dispatchEvent(new CustomEvent("ajax:done",{detail:j,bubbles:true}))}catch(err){N.toast(err.message,"error")}finally{if(b)b.disabled=false}});
})();
