/* Meetings: live countdown and Join highlight (10 minutes before the start until the end), options of the New meeting dialog. */
(()=>{const d=document,$$=(s,r=d)=>[...r.querySelectorAll(s)];
const tick=()=>{const n=Date.now()/1e3;
$$("[data-mp-at]").forEach(x=>{const at=+x.dataset.mpAt,end=+x.dataset.mpEnd,live=n>=at-600&&n<end;
if(!x.hasAttribute("data-mp-rel")){x.classList.toggle("live",live);return}
const m=Math.ceil((at-n)/60),h=x.closest(".mp-hero");if(h)h.classList.toggle("live",live);
if(m<=0)x.textContent=n<end?"Now":"Ended";else if(m<60)x.textContent="in "+m+" min";else if(m<360)x.textContent="in "+Math.floor(m/60)+" h"+(m%60?" "+m%60+" min":"")})};
if(d.querySelector("[data-mp-at]")){tick();setInterval(tick,15e3);d.addEventListener("visibilitychange",()=>{if(!d.hidden)tick()})}
$$("[data-mt-plan]").forEach(f=>{const q=s=>f.querySelector(s),g=q("[data-mp-google]"),sub=q("[data-mp-invites]"),note=q("[data-mp-internal]"),c=q("[data-mt-client]"),l=q("[name=join_url]"),ph=l?l.placeholder:"";
/* Google options only count while the meeting goes to the calendar */
if(g){const go=()=>{if(sub){sub.classList.toggle("off",!g.checked);$$("input",sub).forEach(i=>{i.disabled=!g.checked})}if(l)l.placeholder=g.checked?"A Google Meet link is added when you save":ph};g.addEventListener("change",go);go()}
/* neither client nor project: internal meeting */
if(note&&c&&c.tagName==="SELECT"){const inner=()=>{const p=q("[name=project_id]");note.hidden=!!(c.value||(p&&p.value))};f.addEventListener("change",()=>setTimeout(inner,0));inner()}})})();
