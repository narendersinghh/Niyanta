/* Niyanta admin: live appearance preview, email provider presets, unsaved-changes bar, typed confirmations */
(()=>{"use strict";const d=document,$=(s,c=d)=>c.querySelector(s),$$=(s,c=d)=>[...c.querySelectorAll(s)];
const box=$("[data-preview-box]"),setVar=el=>{if(!box||!el.dataset.var)return;box.style.setProperty(el.dataset.var,el.value+(el.dataset.unit||""))};
const fonts={};const loadFont=f=>{if(!f||f==="System"||fonts[f])return;fonts[f]=1;const l=d.createElement("link");l.rel="stylesheet";l.href="https://fonts.googleapis.com/css2?family="+encodeURIComponent(f).replace(/%20/g,"+")+":wght@400;600;700;800&display=swap";d.head.append(l)};
const pvState=t=>{const p=$("[data-pv-state]");if(p)p.textContent=t};
const sync=el=>{if(el.type==="color"){const w=el.closest(".color-field"),h=w&&w.querySelector("[data-hex]");if(h)h.textContent=el.value;if(w)w.classList.toggle("is-default",el.value.toLowerCase()===(el.dataset.default||""));setVar(el)}
else if(el.type==="range"){const o=el.parentElement.querySelector("output");if(o)o.textContent=el.value+(el.dataset.unit||"");setVar(el)}
const p=el.dataset.preview;if(p&&box){if(p==="font"){loadFont(el.value);box.style.setProperty("--font",(el.value==="System"?"system-ui":"'"+el.value.replace(/[^\w ]/g,"")+"'")+",system-ui,sans-serif")}else{const t=$(`[data-pv="${p}"]`,box);if(t)t.textContent=el.value}}};
/* unsaved changes indicator on the sticky save bar */
const dirty=f=>{if(!f||!f.matches("[data-dirty-watch]"))return;const b=$(".save-bar",f);if(!b||b.classList.contains("dirty"))return;b.classList.add("dirty");const t=$("[data-dirty-text]",b);if(t)t.textContent="Unsaved changes";pvState("Unsaved")};
d.addEventListener("input",e=>{if(e.target.matches("input,select,textarea")){sync(e.target);dirty(e.target.form)}});
d.addEventListener("change",e=>{const el=e.target;if(el.matches("select[data-preview]"))sync(el);if(el.matches("input,select,textarea"))dirty(el.form);
if(el.matches("[data-logo-input]")&&box&&el.files&&el.files[0]){const i=$("[data-pv-logo]",box);if(i){const img=d.createElement("img");img.alt="";img.src=URL.createObjectURL(el.files[0]);i.replaceChildren(img)}}
if(el.matches("[data-provider]"))provider(el.value,true)});
d.addEventListener("click",e=>{const r=e.target.closest("[data-reset-colors]");if(!r)return;e.preventDefault();let v={};try{v=JSON.parse(r.dataset.resetColors)}catch(x){}
Object.entries(v).forEach(([k,val])=>{const el=d.getElementById("f-"+k.replace(/\./g,"-"));if(el){el.value=val;sync(el);dirty(el.form)}})});
/* email provider presets: fill host/port/encryption, username hint, show matching instructions, hide SMTP for PHP mail() */
const pg=$("[data-presets]");let presets={};try{presets=pg?JSON.parse(pg.dataset.presets):{}}catch(x){}
const provider=(key,fill)=>{const p=presets[key];if(!p)return;$$("[data-prov-help]").forEach(h=>h.classList.toggle("hide",h.dataset.provHelp!==key));
$$("[data-show-when=smtp]").forEach(s=>s.classList.toggle("hide",key==="mail"));
const set=(id,v)=>{const el=d.getElementById(id);if(el&&v!==null&&v!==undefined&&v!=="")el.value=v};
if(fill){set("f-email-smtp_host",p.host);set("f-email-smtp_port",p.port||"");set("f-email-smtp_encryption",p.enc);const u=d.getElementById("f-email-smtp_username");if(u){if(p.user)u.value=p.user;else if(u.value==="apikey")u.value=""}}
const u=$("[data-smtp-user]");if(u)u.placeholder=p.uh||"";$$("[data-cred-hint]").forEach(h=>{h.textContent=p[h.dataset.credHint]||""})};
const cur=$("[data-provider]:checked");if(cur)provider(cur.value,false);
/* dependent settings fields: [data-when="s[key]"] shows while that toggle is on, or with data-when-value while that field has the value; a field inside a hidden one stays hidden */
const whenSync=()=>{for(let i=0;i<3;i++)$$("[data-when]").forEach(w=>{const f=w.closest("form"),els=f?[...f.elements].filter(x=>x.name===w.dataset.when):[];const el=els.find(x=>x.type!=="hidden")||els[0];if(!el)return;const host=el.closest("[data-when]"),v=el.type==="checkbox"?(el.checked?"1":""):el.value;
w.classList.toggle("hide",!!(host&&host.classList.contains("hide"))||("whenValue" in w.dataset?v!==w.dataset.whenValue:v!=="1"))})};
if($("[data-when]")){d.addEventListener("change",e=>{if(e.target.matches("input,select"))whenSync()});whenSync()}
/* settings search: every option of every page, all words must match; names first, then words in the help text; the page name counts only when nothing else fits */
const sf=$("[data-set-find]");if(sf){const hits=$("[data-set-hits]"),all=$("[data-set-all]"),none=$("[data-set-none]"),rows=$$("[data-k]",hits);
const run=()=>{const w=sf.value.trim().toLowerCase().split(/\s+/).filter(Boolean);let n=0,only=0;hits.hidden=!w.length;all.hidden=!!w.length;if(!w.length)return;
rows.map(r=>{const k=r.dataset.k,l=$("b",r).textContent.toLowerCase(),p=k+" "+$("small",r).textContent.toLowerCase(),h=t=>w.every(x=>t.includes(x));return[r,h(l)?0:h(k)?1:h(p)?2:3]}).sort((a,b)=>a[1]-b[1]).forEach(([r,s])=>{r.hidden=s===3||n>=12||(s===2&&n>0&&!only);if(s===2&&!n)only=1;if(!r.hidden)n++;hits.insertBefore(r,none)});none.hidden=n>0};
sf.addEventListener("input",run);sf.addEventListener("keydown",e=>{if(e.key==="Enter"){const r=$("[data-k]:not([hidden])",hits);if(r&&sf.value.trim()){e.preventDefault();r.click()}}});run()}
/* a link from the search opens and marks its option; a wrong value inside a closed "Advanced" card opens the card */
const mark=()=>{const el=location.hash.startsWith("#f-")&&d.getElementById(location.hash.slice(1)),f=el&&el.closest(".field");if(!f)return;const t=f.closest("details");if(t)t.open=true;f.classList.add("found");f.scrollIntoView({block:"center"});setTimeout(()=>f.classList.remove("found"),3500)};
addEventListener("hashchange",mark);mark();d.addEventListener("invalid",e=>{const t=e.target.closest("details:not([open])");if(t)t.open=true},true);
/* typed confirmation: form[data-typed="WORD"] enables its submit button only when [data-typed-input] equals WORD */
$$("form[data-typed]").forEach(f=>{const i=$("[data-typed-input]",f),b=$("[type=submit]",f);if(!i||!b)return;const chk=()=>{b.disabled=i.value.trim()!==f.dataset.typed};i.addEventListener("input",chk);chk();
f.addEventListener("submit",ev=>{if(i.value.trim()!==f.dataset.typed){ev.preventDefault();return}f.dataset.noLock="1";b.disabled=true;b.innerHTML='<span class="spinner"></span> Working… keep this tab open'})});
/* long-running posts (demo import, cleanup): show progress on the button */
d.addEventListener("submit",e=>{const f=e.target;if(e.defaultPrevented||!f.matches("[data-busy]"))return;const b=$("[type=submit]",f);if(b){f.dataset.noLock="1";setTimeout(()=>{b.disabled=true;b.innerHTML='<span class="spinner"></span> '+f.dataset.busy},0)}});
if(box)$$("select[data-preview=font]").forEach(el=>loadFont(el.value));
/* users: delete dialog gets the row's URL and name */
const df=$("[data-del-form]");
if(df)d.addEventListener("click",e=>{const b=e.target.closest("[data-del-url]");if(!b)return;df.action=b.dataset.delUrl;df.reset();const n=$("[data-del-target]",df);if(n)n.textContent=b.dataset.delName;const dd=b.closest("details");if(dd)dd.open=false},true);
/* feature on/off switches (Settings › Features and each feature's settings header): confirm, revert when cancelled */
d.addEventListener("change",e=>{const c=e.target;if(!c.matches("[data-feature-switch]"))return;const m=c.checked?c.dataset.confirmOn:c.dataset.confirmOff;if(m&&!confirm(m)){c.checked=!c.checked;return}c.form.requestSubmit()});
})();
(()=>{const pre=document.querySelector("[data-update-poll]");if(!pre)return;const url=pre.dataset.updatePoll;let fails=0;const esc=t=>t.replace(/[&<>]/g,c=>({"&":"&amp;","<":"&lt;",">":"&gt;"}[c]));
const tick=()=>fetch(url,{headers:{Accept:"application/json"},credentials:"same-origin"}).then(r=>{if(!r.ok)throw 0;return r.json()}).then(j=>{fails=0;pre.innerHTML=j.log.trimEnd().split("\n").map(l=>'<span class="'+(/FAILED/.test(l)?"err":/successfully|verified/.test(l)?"ok":"")+'">'+esc(l)+"</span>").join("\n");pre.scrollTop=pre.scrollHeight;if(j.status!=="running"){location.reload();return}setTimeout(tick,2000)}).catch(()=>{fails++;setTimeout(tick,Math.min(15000,2000*fails))});
setTimeout(tick,1500)})();
/* user form: roles as chips, "+" adds one */
(()=>{const b=document.querySelector("[data-roles]");if(!b)return;const q=(s)=>b.querySelector(s),draw=()=>{const l=[...b.querySelectorAll(".rf-chip")];q(".rf-none").hidden=!!q(".rf-fix")||l.some(c=>!c.hidden);q(".rf-add").hidden=l.every(c=>!c.hidden)};
const set=(id,on)=>{const c=q('[data-role="'+id+'"]');c.hidden=!on;q('[data-role="'+id+'"] input').disabled=!on;q('[data-role-on="'+id+'"]').hidden=on;if(on)q(".rf-add").before(c);draw()};
b.addEventListener("click",e=>{const a=e.target.closest("[data-role-on]"),x=e.target.closest("[data-role-off]");if(a){set(a.dataset.roleOn,true);const m=q(".rf-add");m.open=false;q("summary").focus()}else if(x){set(x.closest(".rf-chip").dataset.role,false);q("summary").focus()}});draw()})();
