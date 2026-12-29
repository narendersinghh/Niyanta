/* Notes page: list, editor (js/editor.js in host mode), autosave with a safety copy in this browser, conflicts, folders, sharing, reminders, history. */
(()=>{"use strict";const d=document,R=d.querySelector("[data-notes]");if(!R)return;
const N=window.Niyanta,$=(s,c=R)=>c.querySelector(s),$$=(s,c=R)=>[...c.querySelectorAll(s)],F=$("[data-rte-host]"),E=F.rte,esc=N.esc,sprite=d.querySelector('meta[name="icons"]').content,ic=n=>'<svg class="ic sm" aria-hidden="true"><use href="'+sprite+"#"+n+'"/></svg>',
T=$("[data-nt-title]"),L=$("[data-nt-list]"),stat=$("[data-nt-status]"),bar=$(".rte-bar"),uid=R.dataset.uid,rnd=()=>Math.random().toString(36).slice(2,10)+Date.now().toString(36),J=(s,x)=>{try{return JSON.parse(s)||x}catch(e){return x}},say=(m,t)=>N.toast(m,t),oops=e=>say(e.message||"That did not work.","error"),
dlg=id=>d.getElementById("nt-"+id),show=id=>{const x=dlg(id);if(!x.open)x.showModal();return x},form=(id)=>$("form",dlg(id));
let folders=J(R.dataset.folders,[]),loose=+R.dataset.loose,view=R.dataset.view,folder=+R.dataset.folder,q="",cur=null,opening=0,listing=0,range=null,people=null,links=null,who=null,clash=null;
/* ---- safety copy: every change stays in this browser until the server confirms it. One copy per note and page, so two tabs never overwrite each other's ---- */
const tab=rnd(),pre="ny-note-"+uid+"-",all=new Set(),K=n=>pre+(n.id||"new-"+n.key)+"~"+tab,forget=k=>{try{localStorage.removeItem(k)}catch(e){}},drop=n=>forget(K(n)),write=(k,o)=>{try{localStorage.setItem(k,JSON.stringify(o));return true}catch(e){return false}},
keep=(n,last="",left=0)=>n.safe=write(K(n),{id:n.id||0,key:n.key||"",rev:n.rev||0,t:n.t,h:n.h,c:n.color||"",f:n.folders[0]||0,prev:n.prev,last,tab,left,at:Date.now()});
/* an open page holds a lock, so a copy whose page closed or crashed can be told apart from one still being worked on; null = this browser cannot tell */
try{navigator.locks.request("ny-nt-"+tab,()=>new Promise(()=>{})).catch(()=>{})}catch(e){}
const alive=()=>navigator.locks?navigator.locks.query().then(r=>new Set(r.held.map(l=>l.name)),()=>null):Promise.resolve(null),
/* copies nobody works on any more, oldest first (id: only of this note) */
copies=(live,id)=>{let ks=[];try{ks=Object.keys(localStorage)}catch(e){}return ks.filter(k=>k.startsWith(id?pre+id+"~":pre)).map(k=>{let l=null;try{l=JSON.parse(localStorage.getItem(k))}catch(e){}return l&&{...l,k}}).filter(l=>l&&l.tab!==tab&&(l.left||(live?!live.has("ny-nt-"+l.tab):Date.now()-l.at>3e4))).sort((a,b)=>a.at-b.at)},
status=(m,c="")=>{stat.textContent=m;stat.className="rte-status nt-status"+(c?" "+c:"")},
blank=n=>!n.t.trim()&&!/<(img|hr|table)\b/.test(n.h)&&!n.h.replace(/<[^>]*>/g,"").replace(/&nbsp;|\s/g,""),
capture=()=>{if(cur&&cur.edit){cur.t=T.value;cur.h=E.get()}},clear=n=>{n.dirty=false;all.delete(n);drop(n)};
/* ---- autosave ---- */
const queue=(n,ms=900)=>{clearTimeout(n.timer);n.since=n.since||Date.now();n.timer=setTimeout(()=>push(n),Math.max(0,Math.min(ms,5e3-(Date.now()-n.since))))},
push=(n,force)=>{clearTimeout(n.timer);if(n.busy)return n.busy.then(()=>n.dirty||force&&!n.id?push(n,force):0);if(n===cur)capture();if(n.stop||n.clash||!n.dirty&&!(force&&!n.id))return Promise.resolve();
if(!n.id&&!force&&blank(n)){clear(n);if(n===cur)status("");return Promise.resolve()}
n.since=0;const v=n.v,tok=rnd().slice(0,20);n.tok=tok;if(n===cur)status("Saving…","busy");
const go=n.id?N.req("notes/"+n.id,{body:{uid,title:n.t,body:n.h,rev:n.rev,tok,prev:n.prev.join(","),snap:n.snap?1:0}}):N.req("notes",{body:{uid,title:n.t,body:n.h,ckey:n.key,color:n.color||"",folder:n.folders[0]||0}});
return n.busy=go.then(j=>{n.busy=null;n.tok="";n.tries=0;n.stop=false;n.prev=[];n.snap=0;let again=n.v!==v;
if(!n.id){const c=n.color||"",g=n.folders[0]||0;drop(n);take(n,j.note);n.rev=1;again=again||j.existing;place(j.note,j.row);if(c!==(j.note.color||"")&&!j.existing)meta(n,"color",{value:c}).catch(()=>{});if(g!==(j.note.folders[0]||0)&&!j.existing)file(n,g,1).catch(()=>{});tally();if(n===cur){F.dataset.upload="notes/"+n.id+"/files";history.replaceState({n:n.id},"",N.url("notes/"+n.id));paint();mark()}}
else{n.rev=j.rev;touch(n.id,j)}
if(again){n.dirty=true;all.add(n);keep(n);queue(n)}else{clear(n);if(n===cur)status("Saved","ok")}}).catch(e=>{n.busy=null;n.tok="";fail(n,e,tok)})},
fail=(n,e,tok)=>{const s=e.status;all.add(n);
if(s===409&&e.data&&e.data.theirs){n.clash=e.data.theirs;keep(n);if(n===cur)ask(n);else say("“"+(n.t||"A note")+"” was changed in two places. Open it to choose a version.","info");return}
if(!s||s>=500||s===429){n.prev=[...n.prev,tok].slice(-8);n.tries=(n.tries||0)+1;keep(n);tell(n);n.since=0;clearTimeout(n.timer);n.timer=setTimeout(()=>push(n),Math.min(6e4,4e3*2**Math.min(n.tries-1,4)));return}
keep(n);n.why=e.message||"";n.stop=s===401||s===419?"login":s===403||s===404?"gone":"bad";tell(n);if(n.stop==="gone"&&n!==cur)rescue(n).catch(oops)},
/* why the open note is not on the server yet */
tell=n=>{if(n!==cur)return;if(n.clash)status("Two versions: click to choose","error");else if(n.stop)status(n.stop==="login"?"Signed out: kept on this computer. Click to sign in.":n.stop==="gone"?"You cannot change this note any more. Click to keep your text as a new note.":"Not saved: "+n.why,"error");
else if(n.tries)status(n.safe?(navigator.onLine?"Not saved yet: kept on this computer":"Offline: kept on this computer"):"Not saved yet, keep this page open","dirty")},
/* the note is gone or no longer mine to change: my text becomes a note of its own */
rescue=n=>{n.rk=n.rk||rnd().slice(0,20);return N.req("notes",{body:{uid,title:n.t,body:n.h,ckey:n.rk}}).then(j=>{const here=n===cur;clear(n);n.stop="done";if(!fits(n))row(n.id)?.remove();place(j.note,j.row);if(here){begin(j.note);history.replaceState({n:j.note.id},"",N.url("notes/"+j.note.id))}say("Your text is now a new note of your own.","info")})},
edit=()=>{if(!cur||!cur.edit)return;const n=cur;n.dirty=true;n.v++;all.add(n);clearTimeout(n.kt);n.kt=setTimeout(()=>{if(n===cur&&n.dirty){capture();if(!blank(n)||n.id)keep(n)}},250);if(n.stop==="bad")n.stop=false;if(n.stop||n.clash)return;if(!n.busy&&!n.tries)status("Saving…","busy");queue(n)},
/* before an action on the server's copy: everything typed must be there first */
settle=async n=>{for(let i=0;i<4&&n.dirty&&!n.clash&&!n.stop&&!(i&&n.tries);i++)await push(n);if(n.dirty){if(n===cur&&n.clash)ask(n);throw new Error("The last changes of this note are not saved yet. Try again when they are.")}return n};
/* ---- list rows ---- */
const row=id=>$('[data-nt-row="'+id+'"]',L),fits=n=>(!folder||(folder<0?!n.folders.length:n.folders.includes(folder)))&&(view==="trash"?n.state==="trash":view==="archived"?n.mine&&n.state==="archived":view==="with_me"?!n.mine:view==="by_me"?n.mine&&n.state!=="trash"&&n.shares.length>0:n.mine?n.state==="active"&&(view!=="pinned"||n.pinned):view!=="pinned"||n.pinned),
none=()=>{const e=!L.children.length,x=$("[data-nt-empty]");x.hidden=!e;$("[data-nt-empty-trash]").hidden=view!=="trash"||e;if(!e)return;const m=q?["Nothing found","Try another word."]:folder>0?["This folder is empty","Write a new note or add existing ones."]:folder?["Every note is in a folder",""]:{all:["No notes yet","Your first note is one click away."],pinned:["Nothing pinned","Pin the notes you need every day."],with_me:["Nothing shared with you","Notes from your team show up here."],by_me:["You have not shared a note","Open a note and choose Share."],archived:["The archive is empty","Archive notes you are done with but want to keep."],trash:["The trash is empty","Deleted notes stay here for 30 days."]}[view];x.innerHTML="<b>"+m[0]+"</b><span>"+m[1]+"</span>"+(folder>0&&!q?'<span class="nt-ea"><button type="button" class="btn sm primary" data-nt-new>'+ic("plus")+' New note</button><button type="button" class="btn sm soft" data-nt-fill>'+ic("folder")+" Add notes</button></span>":"")},
up=el=>{const a=el.hasAttribute("data-pinned")?L.firstElementChild:$$(".nt-row:not([data-pinned])",L).find(x=>x!==el)||null;if(a!==el)L.insertBefore(el,a)},
place=(n,h)=>{const o=row(n.id);if(!h||!fits(n)){if(o)o.remove();none();return}const t=d.createElement("template");t.innerHTML=h.trim();const el=t.content.firstElementChild;if(o)o.replaceWith(el);else L.append(el);if(!o||o.hasAttribute("data-pinned")!==el.hasAttribute("data-pinned"))up(el);mark();none()},
touch=(id,j)=>{const r=row(id);if(!r)return;$("[data-h]",r).textContent=j.heading;$("[data-x]",r).textContent=j.excerpt;$("[data-t]",r).textContent=j.ago;const c=$("[data-ck]",r);c.textContent=j.checks;c.hidden=!j.checks;if(!q)up(r)},
mark=()=>$$(".nt-row",L).forEach(r=>{const on=!!cur&&+r.dataset.ntRow===cur.id;r.classList.toggle("on",on);on?r.setAttribute("aria-current","true"):r.removeAttribute("aria-current")}),
badge=n=>{const b=$("[data-nt-unread]");b.textContent=n;b.hidden=!n},
load=more=>{const t=++listing,p=new URLSearchParams({view,offset:more?L.children.length:0});if(folder)p.set("folder",folder);if(q)p.set("q",q);L.setAttribute("aria-busy","true");return N.req("notes?"+p).then(j=>{if(t!==listing)return;if(more){const x=d.createElement("template");x.innerHTML=j.html;[...x.content.children].forEach(r=>row(r.dataset.ntRow)||L.append(r))}else{L.innerHTML=j.html;$(".nt-side").scrollTop=0}$("[data-nt-more]").hidden=!j.more;badge(j.unread);mark();none()}).catch(oops).finally(()=>{if(t===listing)L.removeAttribute("aria-busy")})},
here=()=>N.url("notes")+(folder?"?folder="+folder:view==="all"?"":"?view="+view),
/* one place at a time: a tab or a folder */
go=(v,f)=>{view=v;folder=f;$$("[data-nt-view]").forEach(b=>{const on=!f&&b.dataset.ntView===v;b.classList.toggle("active",on);b.setAttribute("aria-pressed",on)});strip();load();if(!cur)history.replaceState(null,"",here())},
setView=v=>go(v,0),
fo=id=>folders.find(f=>f.id===id),fi=(f,o)=>'<span class="nt-fi c-'+esc(f?f.color:"gray")+'">'+ic(o?"folder-open":"folder")+"</span>",amount=n=>n+(n===1?" note":" notes"),
/* folder cards above the notes and the name of the open folder on top of the list */
strip=()=>{const c=(id,f,name,n)=>'<button type="button" class="nt-fc'+(id===folder?" on":"")+'" data-nt-folder="'+id+'" aria-pressed="'+(id===folder)+'" title="'+esc(name)+'">'+fi(f,id===folder)+'<span class="nt-fn"><b>'+esc(name)+"</b><small>"+amount(n)+"</small></span></button>",b=$("[data-nt-fl]");
b.innerHTML=folders.map(f=>c(f.id,f,f.name,f.n)).join("")+(folders.length&&(loose||folder<0)?c(-1,null,"No folder",loose):"")||'<p class="nt-fhint">Keep notes together in folders, for example “Ideas” or “Calls”.</p>';fold();
const h=$("[data-nt-fhead]"),f=fo(folder);h.hidden=!folder;R.classList.toggle("in",!!folder);if(folder)h.innerHTML=fi(f,1)+'<b class="truncate">'+esc(f?f.name:"No folder")+"</b>"+(f?'<button type="button" class="btn icon sm ghost" data-nt-fill title="Add notes to this folder" aria-label="Add notes to this folder">'+ic("plus")+'</button><button type="button" class="btn icon sm ghost" data-nt-editfolder title="Rename, change colour or delete" aria-label="Edit this folder">'+ic("edit")+"</button>":"")+'<button type="button" class="btn icon sm ghost" data-nt-view="all" title="Close this folder" aria-label="Close this folder">'+ic("x")+"</button>";
$("[data-nt-q]").placeholder=f?"Search in “"+f.name+"”":"Search your notes"},
/* more folders than fit in two lines: the rest behind a button */
fold=()=>{const b=$("[data-nt-fl]"),a=$("[data-nt-allfolders]"),on=a.getAttribute("aria-expanded")==="true";b.classList.remove("all");const more=b.scrollHeight>b.clientHeight+4;b.classList.toggle("all",on);a.hidden=!more;a.textContent=on?"Show fewer":"Show all "+folders.length},
shelf=j=>{folders=j.folders;loose=j.loose;if(folder>0&&!fo(folder))go("all",0);else strip();if(cur)paint()};
let tt;const tally=()=>{clearTimeout(tt);tt=setTimeout(()=>N.req("notes/options?what=folders").then(shelf).catch(()=>{}),250)};
/* ---- the open note ---- */
const take=(n,j)=>{const{title,html,rev,tok,toks,...m}=j;return Object.assign(n,m)},
grow=()=>{T.style.height="auto";T.style.height=T.scrollHeight+"px"},
chip=(c,h,act,t)=>'<button type="button" class="nt-tag c-'+c+'" data-nt-act="'+act+'" title="'+esc(t)+'">'+h+"</button>",
paint=()=>{const n=cur;if(!n)return;const own=n.mine,tr=n.state==="trash";F.dataset.c=n.color||"";F.classList.toggle("guest",!own);F.classList.toggle("trashed",tr);bar.hidden=!n.edit;E.area.contentEditable=n.edit?"true":"false";T.readOnly=!n.edit;$("[data-nt-trashed]").hidden=!tr;$(".nt-menu").hidden=tr;
$("[data-nt-left]").textContent="In the trash. Deleted for good in "+n.left+" days.";const p=$("[data-nt-act=pin]");p.hidden=tr;p.setAttribute("aria-pressed",!!n.pinned);p.title=n.pinned?"Unpin":"Pin to the top";p.setAttribute("aria-label",p.title);$("[data-nt-act=share]").hidden=tr;const fl=n.folders.map(fo).filter(Boolean),fm=$(".nt-fmenu");fm.hidden=tr;$("[data-nt-fname]").textContent=fl.length?fl[0].name+(fl.length>1?" +"+(fl.length-1):""):"Folder";fm.firstElementChild.className="btn sm soft"+(fl.length?" nt-fs c-"+fl[0].color:"");
$("[data-nt-fpick]").innerHTML=folders.map(f=>'<button type="button" data-nt-file="'+f.id+'" aria-pressed="'+n.folders.includes(f.id)+'">'+fi(f)+'<span class="grow truncate">'+esc(f.name)+"</span>"+(n.folders.includes(f.id)?ic("check"):"")+"</button>").join("")+(folders.length?"<hr>":"")+(fl.length?'<button type="button" data-nt-file="0">'+ic("x")+" Take out of the folder</button>":"")+'<button type="button" data-nt-newfolder="note">'+ic("plus")+" New folder</button>";
$("[data-nt-share-label]").textContent=n.shares.length?"Shared with "+n.shares.length:"Share";$("[data-nt-dup]").textContent=own?"Duplicate":"Make my own copy";$("[data-nt-arch]").textContent=n.state==="archived"?"Move out of archive":"Archive";$$("[data-nt-color]").forEach(b=>b.setAttribute("aria-pressed",b.dataset.ntColor===(n.color||"")));
let h="";if(n.owner)h+='<span class="nt-owner">'+n.owner.av+"<span><b>"+esc(n.owner.name)+"</b> shared this with you · "+(n.edit?"you can edit":"view only")+(n.owner.message?'<q>'+esc(n.owner.message)+"</q>":"")+"</span></span>";
for(const[w,i]of[["project","kanban"],["client","briefcase"]])if(n[w])h+='<a class="nt-tag c-gray" href="'+esc(n[w].url)+'" title="Open the '+w+'">'+ic(i)+'<span class="truncate">'+esc(n[w].name)+"</span></a>";
if(n.remind)h+=chip("sky",ic("clock")+esc(n.remind.label),"remind","Change the reminder");$("[data-nt-chips]").innerHTML=h},
idle=n=>{if(n.dirty)return tell(n);status(n.id?(n.by?"Edited by "+n.by+" ":"Edited ")+n.ago:"");stat.title=n.id?"Last edited "+n.edited+", created "+n.created:""},
fill=(n,j,top)=>{n.rev=j.rev;n.t=j.title;n.h=j.html;if(n!==cur)return;T.value=n.t;E.set(n.h);grow();if(top)$("[data-nt-scroll]").scrollTop=0},
pane=on=>{F.hidden=!on;$("[data-nt-none]").hidden=on;R.classList.toggle("open",on);if(!on){cur=null;mark()}},
/* leaving a note: send what is pending; a new note that ended up empty is dropped */
leave=()=>{if(!cur)return;capture();const n=cur;cur=null;clearTimeout(n.kt);if(n.dirty&&(n.id||!blank(n)))keep(n);if(n.dirty&&!blank(n)&&(n.tries||!navigator.onLine))say("Not sent yet. The note is kept on this computer and saved as soon as you are online.","info");const p=push(n);if(n.id&&n.mine&&n.edit&&blank(n))p.then(()=>n.dirty||cur&&cur.id===n.id?0:N.req("notes/"+n.id+"/state",{body:{do:"discard"}}).then(j=>{if(j.gone){row(n.id)?.remove();none();if(j.message)say(j.message,"info")}})).catch(()=>{})},
/* put note n on the screen */
enter=n=>{cur=n;F.dataset.upload=n.id?"notes/"+n.id+"/files":"";pane(true);T.value=n.t;E.set(n.h);grow();$("[data-nt-scroll]").scrollTop=0;paint();idle(n);mark();range=null;if(n.clash)ask(n)},
begin=(j,live)=>{const n=take({key:"",prev:[],v:0,t:j.title,h:j.html,rev:j.rev,dirty:false},j);enter(n);if(n.id&&live!==undefined)adopt(n,j,live);return n},
/* text that an earlier page could not send: added when the note did not change since, otherwise both versions are offered */
adopt=(n,j,live)=>{for(const l of copies(live,n.id)){if(l.t===j.title&&l.h===j.html||l.last&&j.toks&&j.toks.includes(l.last)){forget(l.k);continue}
n.t=l.t;n.h=l.h;n.prev=l.prev||[];n.dirty=true;n.v++;all.add(n);T.value=n.t;E.set(n.h);grow();
if(n.edit&&(l.rev===j.rev||j.tok&&n.prev.includes(j.tok))){if(keep(n))forget(l.k);say("Changes kept on this computer were added.","info");push(n).then(()=>rest(n))}
else{n.rev=l.rev;n.clash={title:j.title,html:j.html,rev:j.rev,by:n.by||"Saved version",ago:n.ago||"just now",ro:!n.edit};if(keep(n))forget(l.k);ask(n)}return}},
rest=n=>alive().then(live=>{if(n===cur&&!n.dirty&&!n.busy&&!n.clash)adopt(n,{title:n.t,html:n.h,rev:n.rev,tok:""},live)}),
open=(id,o={})=>{if(cur&&cur.id===id){pane(true);return Promise.resolve()}const t=++opening;leave();const r=row(id),old=[...all].find(n=>n.id===id);$$(".nt-row.on",L).forEach(x=>x.classList.remove("on"));if(r)r.classList.add("on");
/* still unsent text of this note in memory: finish that first, or go on with it */
return(old?push(old):Promise.resolve()).then(()=>old&&old.dirty?0:Promise.all([N.req("notes/"+id),alive()])).then(x=>{if(t!==opening)return;if(x)begin(x[0].note,x[1]);else enter(old);if(!o.back)history.pushState({n:id},"",N.url("notes/"+id));const m=x&&r&&$("[data-mark]",r);if(m){if(m.textContent==="New"){const b=$("[data-nt-unread]");badge(Math.max(0,(+b.textContent||0)-1))}m.remove();r.classList.remove("unread")}}).catch(e=>{if(t!==opening)return;pane(false);oops(e);if(e.status===404&&r){r.remove();none()}})},
fresh=()=>{opening++;leave();begin({id:0,title:"",html:"",rev:0,color:"",state:"active",pinned:false,mine:true,edit:true,folders:folder>0?[folder]:[],project:null,client:null,remind:null,owner:null,shares:[],by:"",ago:"",edited:"",created:"",left:null}).key=rnd().slice(0,20);history.pushState({n:0},"",N.url("notes"));T.focus()},
close=back=>{opening++;leave();pane(false);if(!back)history.pushState(null,"",here())},
/* settings of a note need it on the server: a new one is saved first */
ready=async()=>{const n=cur;if(!n)throw new Error("Open a note first.");if(!n.id){capture();if(blank(n))throw new Error("Write something first.");n.dirty=true}await push(n);if(!n.id)throw new Error("This works as soon as the note is saved.");return n},
got=(n,j)=>{if(j.note){if(n.rev!==undefined)take(n,j.note);place(j.note,j.row);if(n===cur)paint()}if(j.message)say(j.message,j.already?"info":"ok")},
meta=(n,field,o)=>N.req("notes/"+n.id+"/meta",{body:{field,...o}}).then(j=>got(n,j)),
/* put a note (the open one, or a row of the list) into a folder, 0 = out of it; a new note takes its folder along with the first save */
file=async(n,f,quiet)=>{if(!n.id&&n.busy)await n.busy;if(!n.id){n.folders=f?[f]:[];paint();return}await meta(n,"folder",{value:f});tally();if(!quiet)say(f?"Moved to “"+(fo(f)||{}).name+"”.":"Taken out of the folder.")};
/* ---- two versions ---- */
const ask=n=>{clash=n;const c=n.clash,h=(t,b)=>(t?"<h2>"+esc(t)+"</h2>":"")+(b||'<p class="muted">Empty</p>');$("[data-nt-mine]").innerHTML=h(n.t,E.clean(n.h));$("[data-nt-theirs]").innerHTML=h(c.title,E.clean(c.html));$("[data-nt-by]").textContent=c.by+", "+c.ago;$("[data-nt-pick=mine]").hidden=!!c.ro;tell(n);show("clash")},
pick=w=>{const n=clash,c=n&&n.clash;if(!c)return;if(n===cur)capture();const done=()=>{n.clash=null;n.stop=false;n.prev=[];dlg("clash").close()},other=()=>{done();clear(n);fill(n,{title:c.title,html:c.html,rev:c.rev});if(n===cur)status("Saved","ok");rest(n)};
if(w==="mine"){done();n.rev=c.rev;n.snap=1;n.dirty=true;all.add(n);push(n).then(()=>rest(n))}else if(w==="theirs")other();else N.req("notes/"+n.id+"/duplicate",{body:{mine:1,title:n.t,body:n.h}}).then(j=>{other();place(j.note,j.row);say("Your version is now its own note: “"+(j.note.title||"copy")+"”.")}).catch(oops)};
/* where the cursor is, counted in characters; caret(n) puts it back after the text was replaced */
const caret=o=>{const s=getSelection(),r=d.createRange();if(o===undefined){if(d.activeElement!==E.area||!s.rangeCount||!E.area.contains(s.anchorNode))return-1;r.selectNodeContents(E.area);r.setEnd(s.anchorNode,s.anchorOffset);return r.toString().length}if(o<0)return;const w=d.createTreeWalker(E.area,4);let t,l=null;while((t=w.nextNode())){l=t;if(o<=t.length)break;o-=t.length}if(l){r.setStart(l,Math.min(o,l.length));r.collapse(true);s.removeAllRanges();s.addRange(r)}};
/* a shared note, or a tab that was in the background: show newer text while nothing is unsaved here */
let looked=0;const look=()=>{const n=cur;if(!n||!n.id||n.dirty||n.busy||n.clash||d.hidden||Date.now()-looked<5e3)return;looked=Date.now();N.req("notes/"+n.id+"?since="+n.rev).then(j=>{if(n!==cur)return;if(j.same){if(j.edit!==n.edit)N.req("notes/"+n.id).then(x=>{if(n===cur&&!n.dirty){take(n,x.note);fill(n,x.note);paint()}});return}if(n.dirty||n.busy||j.note.rev<=n.rev)return;const s=$("[data-nt-scroll]").scrollTop,at=caret();take(n,j.note);fill(n,j.note);caret(at);paint();idle(n);$("[data-nt-scroll]").scrollTop=s;if(j.note.by)say("Updated by "+j.note.by,"info")}).catch(e=>{if(n===cur&&e.status===404){say(e.message,"info");row(n.id)?.remove();none();close()}})};
setInterval(()=>{if(cur&&(!cur.mine||cur.shares.length))look()},3e4);addEventListener("focus",look);
/* ---- text helpers ---- */
const text=el=>{let o="";const w=(n,ind)=>{for(const c of n.childNodes){if(c.nodeType===3){o+=c.data;continue}if(c.nodeType!==1)continue;const g=c.tagName;if(g==="BR"){o+="\n";continue}if(g==="IMG"){o+="["+(c.alt||"image")+"]";continue}if(g==="HR"){nl();o+="---\n";continue}
if(g==="UL"||g==="OL"){nl();[...c.children].forEach((li,i)=>{nl();o+=ind+(g==="OL"?i+1+". ":c.hasAttribute("data-checklist")?(li.dataset.checked==="true"?"[x] ":"[ ] "):"- ");w(li,ind+"  ")});nl();continue}
const b=/^(P|H\d|PRE|BLOCKQUOTE|DIV|TR|TABLE)$/.test(g);if(b)nl();w(c,ind);if(g==="TD"||g==="TH")o+="\t";if(b)nl()}},nl=()=>{if(o&&!o.endsWith("\n"))o+="\n"};w(el,"");return o.trim()},
whole=()=>(T.value.trim()?T.value.trim()+"\n\n":"")+text(E.area),
line=()=>{if(range&&E.area.contains(range.commonAncestorContainer)){const s=range.toString().trim();if(s)return s;let n=range.startContainer;n=n.nodeType===3?n.parentNode:n;const b=n.closest("li,p,h2,h3,h4,td,blockquote");if(b&&E.area.contains(b)){const c=b.cloneNode(true);c.querySelectorAll("ul,ol").forEach(x=>x.remove());if(c.textContent.trim())return c.textContent.trim()}}return T.value.trim()||text(E.area).split("\n")[0]||""},
stamp=t=>{const p=x=>String(x).padStart(2,"0");return t.getFullYear()+"-"+p(t.getMonth()+1)+"-"+p(t.getDate())+"T"+p(t.getHours())+":"+p(t.getMinutes())};
/* reminders use the company's clock: this computer may be in another time zone */
const skew=Math.round((new Date(R.dataset.now)-Date.now())/9e5)*9e5;
/* ---- dialogs ---- */
let sheetOf=null,sheetFor=null,fillable=[];
const draw={access(){const n=cur,b=$("[data-nt-access]");b.innerHTML=n.shares.length?"<h4>Who has it</h4>"+n.shares.map(s=>'<div class="nt-acc" data-p="'+s.id+'">'+s.av+'<span class="grow"><b class="truncate">'+esc(s.name)+'</b><small>'+esc(s.off?"Account switched off":s.seen)+'</small></span><select aria-label="Permission of '+esc(s.name)+'"><option value="0">Can view</option><option value="1"'+(s.edit?" selected":"")+'>Can edit</option></select><button type="button" class="btn icon sm ghost" data-nt-stop title="Stop sharing" aria-label="Stop sharing with '+esc(s.name)+'">'+ic("x")+"</button></div>").join(""):""},
people(){const b=$("[data-nt-people]"),on=new Set($$("input:checked",b).map(x=>x.value)),w=$("[data-nt-pq]").value.trim().toLowerCase(),has=new Set(cur.shares.map(s=>s.id));const l=people.filter(p=>!has.has(p.id));b.innerHTML=l.map(p=>'<label class="nt-person"'+(w&&!(p.name+" "+p.sub).toLowerCase().includes(w)?" hidden":"")+'><input type="checkbox" value="'+p.id+'"'+(on.has(String(p.id))?" checked":"")+">"+p.av+'<span class="grow"><b class="truncate">'+esc(p.name)+"</b>"+(p.sub?"<small>"+esc(p.sub)+"</small>":"")+"</span></label>").join("")||'<p class="small muted">'+(people.length?"Everyone already has this note.":"There is nobody to share with yet.")+"</p>";draw.go()},
go(){const n=$$("[data-nt-people] input:checked").length,b=$("[data-nt-share-go]");b.disabled=!n;$("span",b).textContent=n>1?"Share with "+n:"Share"},
fill(){const b=$("[data-nt-filllist]"),on=new Set($$("input:checked",b).map(x=>x.value)),w=$("[data-nt-fq]").value.trim().toLowerCase();b.innerHTML=fillable.map(([id,t,f])=>'<label class="nt-person"'+(w&&!(t+" "+f).toLowerCase().includes(w)?" hidden":"")+'><input type="checkbox" value="'+id+'"'+(on.has(String(id))?" checked":"")+'><span class="grow"><b class="truncate">'+esc(t)+"</b>"+(f?"<small>Now in "+esc(f)+"</small>":"")+"</span></label>").join("")||'<p class="small muted">All your notes are already in this folder.</p>';draw.fillgo()},
fillgo(){const n=$$("[data-nt-filllist] input:checked").length,b=$("[data-nt-fillgo]");b.disabled=!n;$("span",b).textContent=n?"Add "+amount(n):"Add"}},
/* new folder (into: the note that goes in it) or an existing one */
sheet=(f,into)=>{sheetOf=f;sheetFor=into||null;const m=form("folder");m.reset();$("h3",dlg("folder")).textContent=f?"Edit folder":"New folder";$("[data-nt-fsave]").textContent=f?"Save":"Create folder";$("[data-nt-delfolder]").hidden=!f;m.elements.name.value=f?f.name:"";const cs=[...m.elements.color];(cs.find(c=>f?c.value===f.color:!folders.some(x=>x.color===c.value))||cs[folders.length%cs.length]).checked=true;show("folder");m.elements.name.focus()},
act={back(){close()},
async pin(){const n=await ready();await meta(n,"pin",{value:n.pinned?0:1})},
async share(){const n=await ready();show("share");$("[data-nt-pq]").value="";form("share").message.value="";draw.access();if(!people)people=(await N.req("notes/options?what=people")).people;$$("[data-nt-people] input").forEach(x=>x.checked=false);if(n===cur)draw.people()},
async remind(){const n=await ready(),t=new Date(Date.now()+skew),at=(days,h)=>{const x=new Date(t);x.setDate(x.getDate()+days);x.setHours(h,0,0,0);return x},o=[];if(t.getHours()<16)o.push(["Today 17:00",at(0,17)]);o.push(["In 1 hour",new Date(+t+36e5)],["Tomorrow 9:00",at(1,9)],["Next Monday 9:00",at((8-t.getDay())%7||7,9)]);$("[data-nt-quick]").innerHTML=o.map(([l,x])=>'<button type="button" class="chip" data-at="'+stamp(x)+'">'+l+"</button>").join("");const i=dlg("remind").querySelector("[name=value]");i.min=stamp(t);i.value=n.remind?n.remind.at:"";$("[data-nt-noremind]").hidden=!n.remind;show("remind")},
async link(){const n=await ready();if(!links)links=await N.req("notes/options?what=links");const f=form("link");for(const w of["project","client"]){const s=f[w+"_id"],l=links[w+"s"];s.innerHTML='<option value="">None</option>'+l.map(([i,t])=>'<option value="'+i+'">'+esc(t)+"</option>").join("");s.value=n[w]?n[w].id:"";s.closest(".field").hidden=!l.length}show("link")},
async task(){const s=line();const n=await ready();if(!who)who=(await N.req("notes/options?what=assignees")).assignees;if(n!==cur)return;const f=form("task");f.title.value=s.replace(/\s+/g," ").slice(0,255);f.due_date.value="";f.assignee_id.innerHTML=who.map(([i,t])=>'<option value="'+i+'">'+esc(t)+"</option>").join("");f.assignee_id.closest(".field").hidden=who.length<2;show("task");f.title.focus()},
async duplicate(){const n=await settle(await ready()),j=await N.req("notes/"+n.id+"/duplicate",{body:{x:1}});if(!fits(j.note))setView("all");else place(j.note,j.row);tally();say(j.message);open(j.note.id)},
async history(){const n=await ready(),b=$("[data-nt-vers]");b.innerHTML="";$("[data-nt-vdoc]").innerHTML="";$("[data-nt-vrestore]").hidden=true;show("hist");const j=await N.req("notes/"+n.id+"/versions");b.innerHTML=j.items.map(v=>'<button type="button" data-v="'+v.id+'"><b>'+esc(v.at)+"</b><small>"+esc(v.by)+" · "+esc(v.ago)+"</small></button>").join("")||'<p class="small muted">No older versions yet. They appear here as you keep working on the note.</p>';b.querySelector("button")?.click()},
copy(){navigator.clipboard.writeText(whole()).then(()=>say("Copied as text."),()=>say("The browser did not allow copying.","error"))},
txt(){const a=d.createElement("a");a.href=URL.createObjectURL(new Blob([whole().replace(/\n/g,"\r\n")],{type:"text/plain;charset=utf-8"}));a.download=((T.value.trim()||text(E.area).split("\n")[0]||"Note").replace(/[\\/:*?"<>|]+/g," ").trim().slice(0,60)||"Note")+".txt";a.click();setTimeout(()=>URL.revokeObjectURL(a.href),4e3)},
print(){print()},
archive:()=>move(cur&&cur.state==="archived"?"restore":"archive"),trash:()=>move("trash"),restore:()=>move("restore"),
async purge(){if(cur&&confirm("Delete this note for good? This cannot be undone."))await move("purge")},
async leave(){const n=cur;if(!n||!confirm("Remove this note from your list? "+n.owner.name+" keeps it."))return;if(n.stop!=="gone")await settle(n);const j=await N.req("notes/"+n.id+"/leave",{body:{x:1}});clear(n);row(n.id)?.remove();none();n.stop="done";close();say(j.message);tally()}},
move=async w=>{const n=cur;if(!n)return;if(!n.id){if(n.busy)await n.busy}if(!n.id){clear(n);n.stop="done";close();return}if(n.edit)await settle(n);const j=await N.req("notes/"+n.id+"/state",{body:{do:w}});if(j.gone){clear(n);row(n.id)?.remove();none();n.stop="done";close();say(j.message);return}got(n,j);tally();if(w==="restore"){if(n===cur)idle(n)}else{n.edit=false;close()}},
run=(k,b)=>Promise.resolve().then(()=>act[k](b)).catch(oops);
/* ---- events ---- */
F.addEventListener("rte:change",edit);F.addEventListener("rte:save",()=>{if(!cur)return;if(cur.stop==="bad")cur.stop=false;push(cur);if(!cur.dirty)status("Saved","ok");else tell(cur)});F.addEventListener("rte:status",e=>status(e.detail.text,e.detail.kind));F.addEventListener("submit",e=>e.preventDefault());
E.ready=()=>{const n=cur;if(!n)return Promise.reject(new Error("Open a note first."));return n.id?0:push(n,true).then(()=>{if(!n.id)throw new Error("Images can be added when you are online.")})};
T.addEventListener("input",()=>{if(/\n/.test(T.value))T.value=T.value.replace(/\s*\n\s*/g," ");grow();edit()});T.addEventListener("keydown",e=>{if((e.ctrlKey||e.metaKey)&&e.key.toLowerCase()==="s"){e.preventDefault();F.dispatchEvent(new CustomEvent("rte:save"))}else if(e.key==="Enter"&&!e.isComposing||e.key==="ArrowDown"&&T.selectionStart===T.value.length){e.preventDefault();const r=d.createRange(),s=getSelection();E.area.focus();r.selectNodeContents(E.area.firstChild||E.area);r.collapse(true);s.removeAllRanges();s.addRange(r)}});
d.addEventListener("selectionchange",()=>{const s=getSelection();if(s.rangeCount&&E.area.contains(s.getRangeAt(0).commonAncestorContainer))range=s.getRangeAt(0).cloneRange()});
/* ticking a box on a phone must not open the keyboard */
E.area.addEventListener("mousedown",e=>{const li=e.target.closest("ul[data-checklist]>li");if(li&&e.clientX-li.getBoundingClientRect().left<=26)e.preventDefault()});
/* "# ", "- ", "1. ", "[] ", "> " at the start of a line */
E.area.addEventListener("beforeinput",e=>{if(e.inputType!=="insertText"||e.data!==" ")return;const s=getSelection(),b=E.up("p,div");if(!b||b===E.area||!s.isCollapsed||E.up("li,td,th,blockquote"))return;const r=d.createRange();r.setStart(b,0);r.setEnd(s.anchorNode,s.anchorOffset);const c={"#":"block:h2","##":"block:h3","-":"ul","*":"ul","1.":"ol","[]":"check","[ ]":"check",">":"quote"}[r.toString()];if(!c)return;e.preventDefault();s.removeAllRanges();s.addRange(r);d.execCommand("delete");E.run(c)});
stat.addEventListener("click",()=>{if(!cur)return;if(cur.clash)ask(cur);else if(cur.stop==="login"){capture();keep(cur);location.reload()}else if(cur.stop==="gone"){capture();rescue(cur).catch(oops)}else if(cur.dirty){if(cur.stop)cur.stop=false;push(cur)}});
R.addEventListener("click",e=>{const x=s=>e.target.closest(s);let b;
if((b=x("[data-nt-row]"))){if(e.ctrlKey||e.metaKey||e.shiftKey)return;e.preventDefault();open(+b.dataset.ntRow)}
else if(x("[data-nt-new]"))fresh();else if(x("[data-nt-back]"))close();else if((b=x("[data-nt-view]")))setView(b.dataset.ntView);
else if((b=x("[data-nt-act]"))){b.closest("details")?.removeAttribute("open");run(b.dataset.ntAct,b)}
else if((b=x("[data-nt-color]"))){const n=cur;b.closest("details").removeAttribute("open");n.color=b.dataset.ntColor;paint();if(n.id)meta(n,"color",{value:n.color}).catch(oops)}
else if((b=x("[data-nt-folder]"))){const f=+b.dataset.ntFolder;go("all",f===folder?0:f)}
else if((b=x("[data-nt-newfolder]")))sheet(null,b.dataset.ntNewfolder?cur:null);else if(x("[data-nt-editfolder]"))sheet(fo(folder));
else if((b=x("[data-nt-file]"))){b.closest("details").removeAttribute("open");file(cur,+b.dataset.ntFile).catch(oops)}
else if((b=x("[data-nt-allfolders]"))){b.setAttribute("aria-expanded",b.getAttribute("aria-expanded")!=="true");fold()}
else if(x("[data-nt-fill]"))N.req("notes/options?what=fill&folder="+folder).then(j=>{fillable=j.notes;$("[data-nt-fq]").value="";$("[data-nt-filllist]").innerHTML="";draw.fill();show("fill")}).catch(oops);
else if(x("[data-nt-delfolder]")){const f=sheetOf;if(confirm("Delete the folder “"+f.name+"”? "+(f.n?"Its notes stay, without a folder.":"It is empty.")))N.req("notes/folders/"+f.id+"/delete",{body:{x:1}}).then(j=>{dlg("folder").close();if(cur)cur.folders=cur.folders.filter(i=>i!==f.id);const at=folder;shelf(j);if(at!==f.id)load();say("Folder deleted.")}).catch(oops)}
else if(x("[data-nt-more]"))load(true);
else if(x("[data-nt-empty-trash]")){if(confirm("Delete every note in the trash for good?"))N.req("notes/trash/empty",{body:{x:1}}).then(j=>{if(cur&&cur.state==="trash")close();say(j.message);load()}).catch(oops)}
else if((b=x("[data-at]")))dlg("remind").querySelector("[name=value]").value=b.dataset.at;
else if(x("[data-nt-noremind]"))meta(cur,"remind",{value:""}).then(()=>{dlg("remind").close();say("Reminder removed.")}).catch(oops);
else if((b=x("[data-nt-stop]"))){const id=+b.closest("[data-p]").dataset.p,n=cur;N.req("notes/"+n.id+"/share/"+id,{body:{remove:1}}).then(j=>shared(n,j)).catch(oops)}
else if((b=x("[data-v]"))){$$("[data-v]").forEach(o=>o.classList.toggle("on",o===b));N.req("notes/"+cur.id+"/versions/"+b.dataset.v).then(j=>{if(!b.classList.contains("on"))return;$("[data-nt-vdoc]").innerHTML=(j.title?"<h2>"+esc(j.title)+"</h2>":"")+(E.clean(j.html)||'<p class="muted">Empty</p>');const r=$("[data-nt-vrestore]");r.hidden=!cur.edit;r.dataset.id=b.dataset.v}).catch(oops)}
else if((b=x("[data-nt-vrestore]"))){const n=cur;settle(n).then(()=>N.req("notes/"+n.id+"/versions/"+b.dataset.id+"/restore",{body:{x:1}})).then(j=>{dlg("hist").close();got(n,j);fill(n,j.note,true);status("Saved","ok")}).catch(oops)}
else if((b=x("[data-nt-pick]")))pick(b.dataset.ntPick)});
const shared=(n,j)=>{n.shares=j.shares;if(n===cur){paint();draw.access();if(people)draw.people()}say(j.message);load()};
R.addEventListener("change",e=>{const t=e.target;let b;if(t.closest("[data-nt-people]"))draw.go();else if(t.closest("[data-nt-filllist]"))draw.fillgo();
else if((b=t.closest("[data-p]"))){const n=cur;N.req("notes/"+n.id+"/share/"+b.dataset.p,{body:{can_edit:t.value}}).then(j=>{n.shares=j.shares;say(j.message)}).catch(oops)}});
R.addEventListener("submit",e=>{const f=e.target.closest("[data-nt-form]");if(!f)return;e.preventDefault();const k=f.dataset.ntForm,n=cur,ok=()=>f.closest("dialog").close(),end=()=>{const b=f.querySelector(".btn.primary,.btn.soft");if(b)setTimeout(()=>{b.disabled=false;if(k==="share")draw.go()},0)};
const p=k==="share"?N.req("notes/"+n.id+"/share",{body:{user_ids:$$("[data-nt-people] input:checked").map(x=>x.value).join(","),can_edit:f.can_edit.value,message:f.message.value}}).then(j=>{ok();shared(n,j)}):
k==="folder"?(f=>N.req("notes/folders"+(sheetOf?"/"+sheetOf.id:""),{body:{name:f.name.value,color:f.color.value}}).then(j=>{ok();const into=sheetFor,was=sheetOf;folders=j.folders;loose=j.loose;if(was){strip();if(cur)paint();load()}else if(into&&into===cur){strip();return file(into,j.id)}else go("all",j.id)}))(f.elements):
k==="fill"?N.req("notes/folders/"+folder+"/notes",{body:{note_ids:$$("[data-nt-filllist] input:checked").map(x=>x.value).join(",")}}).then(j=>{ok();say(j.message);if(cur&&cur.id&&!cur.folders.includes(folder)&&$('[data-nt-filllist] input[value="'+cur.id+'"]:checked'))cur.folders=[folder];shelf(j);load()}):
k==="remind"?meta(n,"remind",{value:f.value.value}).then(()=>{ok();say("You will be reminded "+n.remind.label+".")}):
k==="link"?meta(n,"link",{project_id:f.project_id.value,client_id:f.client_id.value}).then(ok):
N.req("notes/"+n.id+"/task",{body:{title:f.title.value,due_date:f.due_date.value,assignee_id:f.assignee_id.value}}).then(j=>{ok();say(j.message)});
p.catch(oops).finally(end)});
$("[data-nt-fq]").addEventListener("input",()=>draw.fill());$("[data-nt-fq]").addEventListener("keydown",e=>{if(e.key==="Enter")e.preventDefault()});
/* drag a note from the list onto a folder */
let drag=0;const over=b=>$$(".nt-fc.drop").forEach(x=>x!==b&&x.classList.remove("drop"));
L.addEventListener("dragstart",e=>{const r=e.target.closest?.("[data-nt-row]");if(!r||view==="trash")return;drag=+r.dataset.ntRow;e.dataTransfer.clearData();e.dataTransfer.setData("application/x-niyanta-note",drag);e.dataTransfer.effectAllowed="move";setTimeout(()=>R.classList.add("dragging"),0)});
d.addEventListener("dragend",()=>{drag=0;over();R.classList.remove("dragging")});
R.addEventListener("dragover",e=>{const b=drag&&e.target.closest("[data-nt-folder]");over(b);if(b){e.preventDefault();e.dataTransfer.dropEffect="move";b.classList.add("drop")}});
R.addEventListener("drop",e=>{const b=drag&&e.target.closest("[data-nt-folder]");if(!b)return;e.preventDefault();const id=drag;file(cur&&cur.id===id?cur:{id},Math.max(0,+b.dataset.ntFolder)).catch(oops)});
let rt;addEventListener("resize",()=>{clearTimeout(rt);rt=setTimeout(fold,120)});
let qt;$("[data-nt-q]").addEventListener("input",e=>{clearTimeout(qt);qt=setTimeout(()=>{const v=e.target.value.trim();if(v===q)return;q=v;load()},220)});$("[data-nt-pq]").addEventListener("input",()=>people&&draw.people());$("[data-nt-pq]").addEventListener("keydown",e=>{if(e.key==="Enter")e.preventDefault()});
d.addEventListener("keydown",e=>{if(e.altKey&&!e.ctrlKey&&!e.metaKey&&e.code==="KeyN"){e.preventDefault();if(!d.querySelector("dialog[open]"))fresh()}});
d.addEventListener("click",e=>{const a=e.target.closest(".nt-quick");if(a&&!e.ctrlKey&&!e.metaKey){e.preventDefault();fresh()}});
addEventListener("popstate",()=>{const m=location.pathname.match(/\/notes\/(\d+)$/);if(m)open(+m[1],{back:true});else if(cur&&!(history.state&&history.state.n===0&&!cur.id)){close(true);history.replaceState(null,"",here())}});
/* leaving the page: the copy in this browser is written first, then the last change is sent without waiting for an answer */
const unsent=()=>{if(cur)capture();return[...all].filter(n=>n.dirty&&(n.id||!blank(n)))},
bye=()=>unsent().forEach(n=>{if(n.tok&&!n.prev.includes(n.tok))n.prev=[...n.prev,n.tok];if(n.stop||n.clash)return keep(n,"",1);const tok=rnd().slice(0,20),b=new FormData(),o={_token:N.csrf,uid,title:n.t,body:n.h,tok,bye:1,...(n.id?{rev:n.rev,prev:n.prev.join(",")}:{ckey:n.key,color:n.color||"",folder:n.folders[0]||0})};if(n.id)n.prev=[...n.prev,tok].slice(-8);keep(n,tok,1);for(const k in o)b.append(k,o[k]);try{navigator.sendBeacon(N.url(n.id?"notes/"+n.id:"notes"),b)}catch(e){}});
/* browsers report "hidden" after pagehide as well: by then everything is done */
let left=false;addEventListener("pagehide",()=>{left=true;bye()});d.addEventListener("visibilitychange",()=>{if(!d.hidden)return look();if(left)return;unsent().forEach(n=>{keep(n);push(n)})});
/* back from the browser's page cache: the page is alive again */
addEventListener("pageshow",e=>{if(!e.persisted)return;left=false;all.forEach(n=>{if(n.dirty){keep(n);push(n)}});looked=0;look()});
/* only ask when leaving could really cost something: no copy possible, no connection, or too long for the last-moment save */
addEventListener("beforeunload",e=>{if(!unsent().filter(n=>{const k=keep(n);if(n.stop||n.clash)return!k;if(k&&!n.tries&&n.h.length<3e4)return false;push(n);return true}).length)return;e.preventDefault();e.returnValue=""});
/* copies left from an earlier visit (offline, closed too early): send them now, a changed note asks when it is opened */
let flushing=false;const flush=async()=>{if(flushing)return;flushing=true;try{const live=await alive(),save=(l,id,rev,tok)=>N.req("notes/"+id,{body:{uid,title:l.t,body:l.h,rev,tok,last:l.last||"",prev:(l.prev||[]).join(",")}}),make=(l,ckey)=>N.req("notes",{body:{uid,title:l.t,body:l.h,ckey,color:l.c||"",folder:l.f||0}});
for(const l of copies(live)){const{k,...c}=l,tok=rnd().slice(0,20);if(l.id&&cur&&cur.id===l.id){rest(cur);continue}if(l.id&&[...all].some(n=>n.id===l.id))continue;
try{if(l.id){write(k,{...c,prev:[...(l.prev||[]),tok].slice(-8)});const j=await save(l,l.id,l.rev,tok);forget(k);touch(l.id,j)}
else{const j=await make(l,l.key),id=j.note.id;if(j.existing&&!j.note.toks.includes(l.last)){try{await save(l,id,1,tok)}catch(e){if(e.status===409&&write(pre+id+"~"+l.tab,{...c,id,rev:1}))forget(k);throw e}forget(k);load()}else{forget(k);row(id)||place(j.note,j.row)}}}
catch(e){if(e.status===409)say("A note has changes kept on this computer. Open “"+(l.t||"Untitled note")+"” to choose a version.","info");
else if(l.id&&(e.status===403||e.status===404)){const key=l.key||tok;write(k,{...c,key});const j=await make(l,key);forget(k);place(j.note,j.row);say("A note you changed is no longer available. Your text is now a new note.","info")}
else if(!e.status||e.status===401||e.status===419)break}}
if(!live)setTimeout(flush,31e3)}catch(e){}finally{flushing=false}};
addEventListener("online",()=>{all.forEach(n=>{n.tries=0;push(n)});flush()});
/* printing: the title as a real heading */
const ph=d.createElement("h1");ph.className="nt-ph";T.before(ph);addEventListener("beforeprint",()=>{ph.textContent=T.value});
dlg("clash").addEventListener("cancel",e=>e.preventDefault());
strip();none();const o=J(R.dataset.open,null);R.dataset.open="";if(o){alive().then(live=>{if(!cur)begin(o,live)});history.replaceState({n:o.id},"",location.pathname)}else if(/[?&]new=1/.test(location.search)){fresh();history.replaceState({n:0},"",N.url("notes"))}
setTimeout(flush,1500)})();
