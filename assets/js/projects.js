/* Projects bundle: Kanban drag & drop + inline quick add, quick done toggles, collapsible groups, member filter, file labels, work report prefill */
(()=>{"use strict";const d=document,$=(s,c=d)=>c.querySelector(s),$$=(s,c=d)=>[...c.querySelectorAll(s)],N=window.Niyanta;
/* Kanban: HTML5 DnD; the server validates permission + dependencies and we revert on error */
const board=$("[data-board]");
if(board){let drag=null,origin=null,next=null;
const counts=()=>$$(".kcol",board).forEach(c=>{const n=$$(".kcard",c).length,el=$("[data-count]",c),e=$(".kempty",c),w=$("[data-wip]",c);if(el)el.textContent=n;if(e)e.classList.toggle("hide",n>0);if(w){$("[data-wip-n]",w).textContent=n;w.classList.toggle("over",n>+w.dataset.wip)}});
const after=(col,y)=>$$(".kcard:not(.dragging)",col).find(c=>{const r=c.getBoundingClientRect();return y<r.top+r.height/2})||null;
board.addEventListener("dragstart",e=>{const c=e.target.closest(".kcard[draggable=true]");if(!c){e.preventDefault();return}drag=c;origin=c.parentElement;next=c.nextElementSibling;c.classList.add("dragging");e.dataTransfer.effectAllowed="move";e.dataTransfer.setData("text/plain",c.dataset.id)});
/* let go outside a column (or Escape): the card goes back where it was */
const home=(c,o,s)=>{o.insertBefore(c,s&&s.parentElement===o?s:$(".kempty",o))};
board.addEventListener("dragend",()=>{if(drag){drag.classList.remove("dragging");home(drag,origin,next);drag=null}$$(".kcol.over",board).forEach(c=>c.classList.remove("over"))});
board.addEventListener("dragover",e=>{const col=e.target.closest(".kcol");if(!col||!drag)return;e.preventDefault();e.dataTransfer.dropEffect="move";$$(".kcol.over",board).forEach(c=>c!==col&&c.classList.remove("over"));col.classList.add("over");const drop=$(".kdrop",col),ref=after(drop,e.clientY);drop.insertBefore(drag,ref||$(".kempty",drop))});
board.addEventListener("drop",async e=>{const col=e.target.closest(".kcol");if(!col||!drag)return;e.preventDefault();col.classList.remove("over");const card=drag,from=origin,sib=next;drag=null;card.classList.remove("dragging");counts();
if(from===card.parentElement&&sib===card.nextElementSibling)return;
const status=col.dataset.status,order=$$(".kcard",col).map(c=>c.dataset.id).join(",");card.classList.add("saving");
try{const j=await N.req("tasks/"+card.dataset.id+"/move",{body:{status,order}});N.toast(j.message||"Saved")}
catch(err){home(card,from,sib);counts();N.toast(err.message,"error")}
finally{card.classList.remove("saving")}});
/* inline quick add at the bottom of a column */
board.addEventListener("click",e=>{const o=e.target.closest("[data-kadd-open]"),c=e.target.closest("[data-kadd-close]");if(o){const k=o.closest("[data-kadd]");$$("[data-kadd].open",board).forEach(x=>x!==k&&x.classList.remove("open"));k.classList.add("open");$("textarea",k).focus()}if(c){const k=c.closest("[data-kadd]");k.classList.remove("open");$("textarea",k).value=""}});
board.addEventListener("keydown",e=>{const t=e.target.closest("[data-kadd-form] textarea");if(!t)return;if(e.key==="Enter"&&!e.shiftKey){e.preventDefault();t.form.requestSubmit()}if(e.key==="Escape"){t.value="";t.closest("[data-kadd]").classList.remove("open")}});
board.addEventListener("submit",async e=>{const f=e.target.closest("[data-kadd-form]");if(!f)return;e.preventDefault();const t=$("textarea",f),title=t.value.trim();if(!title||f.dataset.busy)return;f.dataset.busy="1";
try{const j=await N.req("projects/"+board.dataset.project+"/tasks",{body:{title,status:f.dataset.status,priority:"medium",billable:board.dataset.billable}});const drop=$(".kdrop",f.closest(".kcol")),w=d.createElement("div");w.innerHTML=j.html.trim();const card=w.firstElementChild;card.classList.add("is-new");drop.insertBefore(card,$(".kempty",drop));t.value="";counts();N.toast(j.message||"Task added")}
catch(err){N.toast(err.message,"error")}finally{delete f.dataset.busy;t.focus()}});
counts()}
/* "Add task" buttons preset the status of the new-task modal */
d.addEventListener("click",e=>{const b=e.target.closest('[data-modal="task-new"][data-status]');if(!b)return;const s=$("#task-new [data-task-status]");if(s)s.value=b.dataset.status});
/* quick done toggle (My Tasks, widgets): AJAX status change, form fallback without JS */
d.addEventListener("submit",async e=>{const f=e.target.closest("form[data-quick-done]");if(!f)return;e.preventDefault();const row=f.closest("[data-task-row]"),b=$("button",f),inp=$("[name=status]",f),to=inp.value,prev=f.dataset.prev||"todo";b.disabled=true;
try{await N.req(f.dataset.quickDone,{body:{status:to}});const done=to==="done";row.classList.toggle("is-done",done);b.classList.toggle("on",done);b.setAttribute("aria-pressed",done);b.setAttribute("aria-label",done?"Mark as not done":"Mark as done");f.dataset.prev=done?prev:to;inp.value=done?prev:"done";
const g=row.closest("[data-group]");if(g){const n=$$("[data-task-row]:not(.is-done)",g).length,c=$("[data-group-count]",g);if(c)c.textContent=n}N.toast(done?"Marked as done":"Reopened")}
catch(err){N.toast(err.message,"error")}finally{b.disabled=false}});
/* collapsible task groups remember their state */
$$("details[data-group]").forEach(x=>{const k="ny-tg-"+x.dataset.group;try{const v=localStorage.getItem(k);if(v==="0")x.open=false;if(v==="1")x.open=true}catch(e){}x.addEventListener("toggle",()=>{try{localStorage.setItem(k,x.open?"1":"0")}catch(e){}})});
/* filter a list of people by name */
d.addEventListener("input",e=>{const i=e.target.closest("[data-filter-list]");if(!i)return;const q=i.value.trim().toLowerCase();$$("[data-name]",$(i.dataset.filterList)).forEach(x=>x.classList.toggle("hide",q!==""&&!x.dataset.name.includes(q)))});
/* show the chosen file name in drop zones */
d.addEventListener("change",e=>{const i=e.target.closest("[data-file-label]");if(!i||!i.files.length)return;const z=i.closest(".dropzone"),t=$("[data-file-name]",z)||$(".b",z);if(t)t.textContent=i.files[0].name;z.classList.add("has-file")});
/* work report: period label + hours prefill from time entries (only when time tracking is on) */
const rf=$("[data-report-form]");
if(rf){const h=$("[data-hours]",rf),hint=$("[data-hours-hint]",rf),pl=$("[data-period-label]",rf),dl=$("[data-date-label]",rf),date=$("[name=period_start]",rf),time=rf.dataset.time==="1";let touched=rf.dataset.reportForm==="edit"&&h.value!=="";
h.addEventListener("input",()=>{touched=true});
const sync=async()=>{const type=($("[name=type]:checked",rf)||{}).value||"daily";if(dl)dl.textContent=type==="weekly"?"Week of":"Date";if(!date.value)return;
try{const j=await N.req("work-reports/hours?type="+encodeURIComponent(type)+"&start="+encodeURIComponent(date.value));if(pl)pl.textContent=j.label;if(time&&hint)hint.textContent=j.hours?j.hours+"h logged in time entries for this period.":"No time entries logged for this period.";if(time&&!touched&&j.hours)h.value=j.hours}catch(err){}};
rf.addEventListener("change",e=>{if(e.target.name==="type"||e.target===date)sync()});sync()}
/* day update: Goraiya words the prepared text once the page is open. What the person typed is never replaced without a click, and one button goes back and forth between both texts */
const du=$("[data-day]"),bar=du&&$("[data-du-ai]",du);
if(bar){const F=["did","stuck","next"],say=$("[data-du-say]",bar),un=$("[data-du-undo]",bar),re=$("[data-du-again]",bar),now=()=>F.map(n=>du.elements[n].value),put=v=>F.forEach((n,i)=>{du.elements[n].value=v[i]});let typed=false,other=null,ai=false;
const swap=()=>{const v=now();put(other);other=v;ai=!ai;show()},show=()=>{say.textContent=ai?"Goraiya worded this from your day.":"Goraiya has a text for you.";un.textContent=ai?"Undo":"Use Goraiya's text";un.classList.remove("hide")},
ask=async again=>{typed=false;say.textContent="Goraiya is wording it for you…";un.classList.add("hide");re.classList.add("hide");bar.classList.add("busy");
try{const j=await N.req("work-reports/day/text",{body:{date:du.elements.date.value,again:again?"1":""}});if(!j.ok)throw 0;other=F.map(n=>j[n]||"");ai=false;if(typed)show();else swap();re.lastChild.textContent=" Write again"}
catch(err){if(again)say.textContent="Goraiya cannot do this right now. Your text stays as it is.";else bar.classList.add("hide")}finally{re.classList.remove("hide");bar.classList.remove("busy")}};
du.addEventListener("input",e=>{if(F.includes(e.target.name))typed=true});un.addEventListener("click",swap);re.addEventListener("click",()=>ask(true));if(bar.dataset.plain){other=JSON.parse(bar.dataset.plain);ai=true;show()}if(du.dataset.day==="auto")ask(false)}
})();
/* New project (dialog and full form): the name follows "<Client> – <Service>" until edited by hand; in the full form an empty description and a new project's colour come from the service, the ready tasks of the chosen services are counted; the dialog warns when the pair already has an open project and hands its values to "More options"; [data-modal=pj-new][data-service] preselects a service */
(()=>{"use strict";const d=document,f=d.querySelector("[data-pj-form]"),q=(s,c=d)=>c.querySelector(s);if(!f)return;const nm=q("#p-name",f),cl=q("#p-client",f),sv=q("#p-service",f),ds=q("#p-desc",f),dup=q("[data-pj-dup]",f),more=q("[data-pj-more]",f),pairs=new Set(JSON.parse(f.dataset.pairs||"[]")),opt=s=>s?s.selectedOptions?s.selectedOptions[0]:s:null,
gen=()=>{const s=opt(sv),c=opt(cl);return s&&s.value?(c&&c.value?c.dataset.name+" – ":"")+s.dataset.name:""},warn=()=>{if(dup)dup.classList.toggle("hide",!(sv.value&&cl&&pairs.has(cl.value+":"+sv.value)))};
if(more)more.addEventListener("click",()=>{const u=new URL(more.href);[["client_id",cl],["service_id",sv],["name",nm]].forEach(([k,x])=>x&&x.value.trim()?u.searchParams.set(k,x.value.trim()):u.searchParams.delete(k));more.href=u});
const rd=JSON.parse(f.dataset.ready||"{}"),rl=q("[data-pj-ready]",f),pl=(n,w)=>n+" "+w+(n==1?"":"s"),ready=()=>{if(!rl)return;let n=0,t=0;new Set([sv&&sv.value,...[...f.querySelectorAll('[type=checkbox][name="service_ids[]"]:checked')].map(x=>x.value)]).forEach(i=>{const r=rd[i];if(r){n+=r[0];t=Math.max(t,r[1])}});const st=f.elements.status;if(st&&["completed","inactive"].includes(st.value))n=0;rl.classList.toggle("hide",!n);if(n)q("[data-pj-ready-text]",rl).textContent=pl(n,"ready task")+", about "+pl(t,"working day")};
if(!sv)return;ready();f.addEventListener("change",ready);let last=gen();if(f.dataset.pjForm==="quick"&&last&&!nm.value)nm.value=last;warn();
f.addEventListener("change",e=>{if(e.target!==sv&&e.target!==cl)return;warn();const g=gen(),v=nm.value.trim();if(!v||(last&&(v===last||v.startsWith(last+" ("))))nm.value=g;last=g;const o=opt(sv);if(e.target!==sv||!o||!o.value)return;if(ds&&!ds.value.trim()&&o.dataset.desc)ds.value=o.dataset.desc;const r=q('[name=color][value="'+o.dataset.color+'"]',f);if(r&&f.dataset.pjForm==="new")r.checked=true});
d.addEventListener("click",e=>{const b=e.target.closest("[data-modal=pj-new][data-service]");if(b&&sv.value!==b.dataset.service){sv.value=b.dataset.service;sv.dispatchEvent(new Event("change",{bubbles:true}))}},true)})();
/* morning summary: ask the person of a task, or change its date or person, without leaving the page (links to the task without JavaScript) */
(()=>{"use strict";const d=document,N=window.Niyanta,q=(s,c=d)=>c.querySelector(s);if(!q("#mo-plan"))return;let row=null,req=0;
const open=(id,a,url)=>{const m=q(id),f=q("form",m);row=a.closest("[data-mo-row]");f.reset();f.action=url;q("[data-mo-err]",m).hidden=true;q("[data-mo-task]",m).textContent=q(".mo-t a",row).textContent;m.showModal();return f};
d.addEventListener("click",async e=>{const a=e.target.closest("[data-mo-ask],[data-mo-plan]");if(!a||e.ctrlKey||e.metaKey||e.shiftKey)return;e.preventDefault();const x=a.dataset;
if(x.moAsk){const f=open("#mo-ask",a,N.url("tasks/"+x.moAsk+"/comments"));q("[data-mo-title]").textContent=a.title;q("textarea",f).focus();return}
const f=open("#mo-plan",a,N.url("tasks/"+x.moPlan+"/plan")),s=q("select",f),b=q(".btn.primary",f),me=++req;f.elements.due_date.value=x.due;s.innerHTML='<option value="">Nobody</option>';s.disabled=b.disabled=true;
try{const j=await N.req("projects/"+x.project+"/task-form");if(me!==req)return;let has=x.uid==="0";j.team.forEach(([i,n])=>{const o=new Option(n,i,false,String(i)===x.uid);if(o.selected)has=true;s.add(o)});if(!has){const o=new Option(x.who||"Same person",x.uid,false,true);s.add(o)}s.disabled=b.disabled=false}
catch(err){if(me===req){N.toast(err.message,"error");q("#mo-plan").close()}}});
d.addEventListener("submit",async e=>{const f=e.target.closest("[data-mo-form]");if(!f)return;e.preventDefault();const b=q(".btn.primary",f),r=row;b.disabled=true;
try{const j=await N.req(f.action,{body:new FormData(f)});f.closest("dialog").close();N.toast(j.message||"Saved");if(j.text){const p=q("[data-mo-pill]",r),t=q("[data-mo-plan]",r);q("[data-mo-meta]",r).textContent=j.text;q(".mo-note",r)?.remove();r.classList.add("is-changed");if(p&&!j.late){p.className="pill pill-mint";p.textContent="Changed"}t.dataset.due=f.elements.due_date.value;t.dataset.uid=f.elements.assignee_id.value||"0"}}
catch(err){const m=q("[data-mo-err]",f);m.textContent=err.message;m.hidden=false}finally{b.disabled=false}})})();
/* Ready task list of a service: rows that are added, moved (drag or buttons), removed, copied from a project or suggested; the plan ("Day 1-3") follows ReadyTasks::plan(). Nothing is saved before Save */
(()=>{"use strict";const d=document,N=window.Niyanta,f=d.querySelector("[data-rt]");if(!f)return;const $=(s,c=f)=>c.querySelector(s),L=$("[data-rt-list]"),T=$("[data-rt-tpl]"),sum=$("[data-rt-sum]"),add=$("[data-rt-add]"),rows=()=>[...L.children],F=(r,k)=>$('[name$="['+k+']"]',r),pl=(n,w)=>n+" "+w+(n==1?"":"s");let no=L.children.length,drag=null;
const text=r=>{const t=F(r,"description"),v=t.value.trim();$("[data-rt-text]",r).textContent=v&&t.hidden?v.replace(/\s+/g," "):t.hidden?"Add details":"Hide details";$("[data-rt-more]",r).setAttribute("aria-expanded",!t.hidden)},
calc=()=>{let s=1,e=0,n=0;const l=rows();l.forEach((r,i)=>{$("[data-rt-n]",r).textContent=i+1;$("[data-rt-up]",r).disabled=!i;$("[data-rt-down]",r).disabled=i===l.length-1;const x=$("[data-rt-day]",r);if(!F(r,"title").value.trim()){x.textContent="";return}if(n&&F(r,"after").checked)s=e+1;const t=s+Math.min(Math.max(parseInt(F(r,"days").value,10)||1,1),60)-1;e=Math.max(e,t);n++;x.textContent="Day "+s+(t>s?"-"+t:"")});sum.textContent=n?pl(n,"task")+", about "+pl(e,"working day"):"No tasks yet";add.disabled=l.length>=+f.dataset.max},
make=v=>{const w=d.createElement("ol");w.innerHTML=T.innerHTML.replaceAll("tasks[__]","tasks["+no+++"]");const r=w.firstElementChild;if(v){["title","description","days"].forEach(k=>F(r,k).value=v[k]??"");F(r,"hours").value=v.hours??"";F(r,"after").checked=v.after;const p=F(r,"assignee_id");p.value=v.assignee_id||"";if(p.selectedIndex<0)p.value=""}text(r);return r},
fill=l=>{L.replaceChildren(...l.map(make));calc();N.toast(pl(l.length,"task")+" filled in. Press Save list to keep them.")},used=()=>rows().some(r=>F(r,"title").value.trim()),
more=(at)=>{if(rows().length>=+f.dataset.max)return;const r=make();at?at.after(r):L.append(r);calc();F(r,"title").focus()};
add.addEventListener("click",()=>more());f.addEventListener("input",calc);f.addEventListener("change",calc);
f.addEventListener("keydown",e=>{if(e.key==="Enter"&&!e.isComposing&&e.target.matches("[data-rt-row] input:not([type=checkbox])")){e.preventDefault();if(e.target.name.endsWith("[title]")&&e.target.value.trim())more(e.target.closest("[data-rt-row]"))}});
L.addEventListener("click",e=>{const b=e.target.closest("button"),r=b&&b.closest("[data-rt-row]");if(!r)return;const h=k=>b.hasAttribute("data-rt-"+k);
if(h("up")&&r.previousElementSibling)r.previousElementSibling.before(r);else if(h("down")&&r.nextElementSibling)r.nextElementSibling.after(r);else if(h("del")){const n=r.nextElementSibling||r.previousElementSibling;r.remove();if(n)F(n,"title").focus();else L.append(make())}
else if(h("more")){const t=F(r,"description");t.hidden=!t.hidden;text(r);if(!t.hidden)t.focus();return}else return;calc();if(h("up")||h("down")){b.disabled?$(h("up")?"[data-rt-down]":"[data-rt-up]",r).focus():b.focus();r.scrollIntoView({block:"nearest"})}});
/* drag by the handle */
L.addEventListener("mousedown",e=>{const g=e.target.closest("[data-rt-grip]");if(g)g.closest("[data-rt-row]").draggable=true});d.addEventListener("mouseup",()=>rows().forEach(r=>r.draggable=false));
L.addEventListener("dragstart",e=>{const r=e.target.closest?.("[data-rt-row]");if(!r||!r.draggable){if(!r)e.preventDefault();return}drag=r;e.dataTransfer.effectAllowed="move";e.dataTransfer.setData("text/plain","");r.classList.add("dragging")});
L.addEventListener("dragover",e=>{if(!drag)return;e.preventDefault();const o=rows().find(r=>{const b=r.getBoundingClientRect();return r!==drag&&e.clientY<b.top+b.height/2})||null;if(o!==drag.nextElementSibling)L.insertBefore(drag,o)});
L.addEventListener("drop",e=>e.preventDefault());L.addEventListener("dragend",()=>{if(!drag)return;drag.classList.remove("dragging");drag.draggable=false;drag=null;calc()});
const cp=d.querySelector("[data-rt-copy]");if(cp)cp.addEventListener("submit",async e=>{e.preventDefault();const b=$("button.primary",cp);b.disabled=true;try{const j=await N.req(cp.dataset.rtCopy+"?project="+encodeURIComponent(cp.elements.project.value));fill(j.rows);cp.closest("dialog").close()}catch(x){N.toast(x.message,"error")}finally{b.disabled=false}});
const sg=d.querySelector("[data-rt-suggest]");if(sg)sg.addEventListener("click",async()=>{if(used()&&!confirm("Replace the tasks in the form with a new suggestion?"))return;const s=$("span",sg),t=s.textContent;sg.disabled=true;s.textContent="Goraiya is thinking…";try{fill((await N.req(sg.dataset.rtSuggest,{body:{}})).rows)}catch(x){N.toast(x.message,"error")}finally{sg.disabled=false;s.textContent=t}});
rows().forEach(text);calc()})();
