/* Company Reports: chart tooltips, name search and status filter, sortable headers, the shared note dialog, jump to a note */
(()=>{"use strict";const d=document,$=(s,c=d)=>c.querySelector(s),$$=(s,c=d)=>[...c.querySelectorAll(s)];
let tip;const hide=()=>{if(tip)tip.hidden=true};
const show=e=>{const t=e.target.closest?.("[data-tip]");if(!t){hide();return}
if(!tip){tip=d.createElement("div");tip.className="rp-tip";tip.setAttribute("aria-hidden","true");d.body.append(tip)}
tip.hidden=false;tip.textContent=t.dataset.tip;const w=tip.offsetWidth,x=Math.min(innerWidth-w-8,Math.max(8,e.clientX-w/2)),y=e.clientY-38;tip.style.left=x+"px";tip.style.top=(y<8?e.clientY+18:y)+"px"};
d.addEventListener("pointermove",show);d.addEventListener("pointerdown",show);
d.addEventListener("pointerleave",hide);addEventListener("scroll",hide,{passive:true});
$$("[data-rp-list]").forEach(l=>{const rows=$$("[data-row]",l),q=$("[data-rp-q]",l),chips=$$("[data-rp-h]",l),none=$("[data-rp-none]",l),names=new Map(rows.map(r=>[r,(r.dataset.name||r.cells?.[0]?.textContent||"").toLowerCase()]));
const run=()=>{const s=(q?.value||"").trim().toLowerCase(),h=chips.find(c=>c.getAttribute("aria-pressed")==="true")?.dataset.rpH;let n=0;rows.forEach(r=>{const ok=(!s||names.get(r).includes(s))&&(!h||r.dataset.h===h);r.classList.toggle("hide",!ok);n+=ok});none?.classList.toggle("hide",n>0)};
q?.addEventListener("input",run);chips.forEach(c=>c.addEventListener("click",()=>{const on=c.getAttribute("aria-pressed")!=="true";chips.forEach(o=>o.setAttribute("aria-pressed",String(o===c&&on)));run()}))});
const rank={risk:0,warn:1,ok:2,hold:3,done:4};
$$("[data-rp-table]").forEach(t=>{const b=t.tBodies[0];$$("thead th",t).forEach((th,i)=>{if("nosort"in th.dataset)return;const btn=d.createElement("button");btn.type="button";btn.className="rp-sortb";btn.append(...th.childNodes);th.append(btn);
btn.addEventListener("click",()=>{const val=r=>{const v=r.cells[i]?.dataset.sort??"";return v in rank?rank[v]:v!==""&&!isNaN(v)?+v:v},first=val(b.rows[0]),num=typeof first==="number"&&!(b.rows[0].cells[i].dataset.sort in rank),cur=th.getAttribute("aria-sort"),up=cur?cur==="descending":!num;
$$("th[aria-sort]",t).forEach(o=>o.removeAttribute("aria-sort"));th.setAttribute("aria-sort",up?"ascending":"descending");
[...b.rows].sort((x,y)=>{const p=val(x),s=val(y),c=typeof p==="number"&&typeof s==="number"?p-s:String(p).localeCompare(String(s));return up?c:-c}).forEach(r=>b.append(r))})})});
const dlg=$("#rp-note");
if(dlg){const f=$("form",dlg),set=b=>{const{noteId:id,noteAbout:a="",noteLabel:l}=b.dataset,s=f.about;if(f.user_id.value!==id||s.value!==a){f.reset();$$(".field-error",f).forEach(x=>x.remove());$$("option[data-own]",s).forEach(o=>o.remove());
if(![...s.options].some(o=>o.value===a)){const o=new Option(l||a,a);o.dataset.own="";s.add(o,1)}s.value=a;f.user_id.value=id}};
d.addEventListener("click",e=>{const b=e.target.closest("[data-note-id]");if(b)set(b)},true);
if("reopen"in dlg.dataset)dlg.showModal()}
$(".rp-mn.here")?.scrollIntoView({block:"center"})})();
