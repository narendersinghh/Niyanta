/* Company documents: quick view, print, table of contents, the page around the editor (assets/js/editor.js does the writing), and the queue of Create with Goraiya. */
(()=>{"use strict";const d=document,N=window.Niyanta,$=(s,c=d)=>c.querySelector(s),$$=(s,c=d)=>[...c.querySelectorAll(s)];
/* ---- print ---- */
d.addEventListener("click",e=>{if(e.target.closest("[data-print]"))print()});
if($("[data-print-now]"))addEventListener("load",()=>setTimeout(()=>print(),300));
/* ---- quick view ---- */
const peek=$("#cd-peek");if(peek){const T=$("[data-cd-peek-t]",peek),M=$("[data-cd-peek-m]",peek),B=$("[data-cd-peek-b]",peek),U=$("[data-cd-peek-url]",peek),P=$("[data-cd-peek-pdf]",peek);let turn=0;
d.addEventListener("click",e=>{const b=e.target.closest("[data-cd-peek]");if(!b)return;const me=++turn,row=b.closest(".cd-row");T.textContent=row?$(".cd-name a,.cd-name b",row).textContent:"";M.textContent="Loading…";B.innerHTML="";P.hidden=true;U.href=N.url("hr/documents/"+b.dataset.cdPeek);peek.showModal();
N.req("hr/documents/"+b.dataset.cdPeek+"?peek=1").then(j=>{if(me!==turn)return;T.textContent=j.title;M.textContent=j.meta;B.innerHTML=j.html||'<p class="muted">Nothing written yet.</p>';B.parentNode.scrollTop=0;U.href=j.url;P.hidden=!j.pdf;if(j.pdf)P.href=j.pdf}).catch(x=>{if(me===turn)M.textContent=x.message})})}
/* ---- contact manager or admin ---- */
const ct=$("#cd-contact");if(ct)d.addEventListener("click",e=>{const b=e.target.closest("[data-cd-contact]");if(!b)return;$("form",ct).action=N.url("hr/documents/"+b.dataset.cdContact+"/contact");$("[data-cd-contact-doc]",ct).textContent=b.dataset.title;ct.showModal();$("textarea",ct).focus()});
/* ---- table of contents ---- */
const toc=$("[data-cd-toc]");if(toc){if(innerWidth<=1100)toc.open=false;const L=$$("nav a",toc),H=L.map(a=>d.getElementById(a.hash.slice(1)));let raf=0;
const mark=()=>{raf=0;let k=0;H.forEach((h,i)=>{if(h&&h.getBoundingClientRect().top<130)k=i});L.forEach((a,i)=>a.classList.toggle("on",i===k))};
addEventListener("scroll",()=>{raf=raf||requestAnimationFrame(mark)},{passive:true});mark();toc.addEventListener("click",e=>{if(e.target.closest("nav a")&&innerWidth<=1100)toc.open=false})}
/* ---- editor page ---- */
const box=$("[data-cd-edit]");if(box){const f=$("[data-rte]",box),area=$("[data-rte-area]",box),fld=k=>$('[data-cd="'+k+'"]',box),dlg=$("#cd-publish"),pub=$("[data-cd-pubform]"),markTxt=box.dataset.confirmMark.toLowerCase();let id=+box.dataset.id;
["title","category","description"].forEach(k=>fld(k).addEventListener(k==="category"?"change":"input",()=>f.rte.touch()));
fld("title").addEventListener("keydown",e=>{if(e.key==="Enter"){e.preventDefault();area.focus()}if((e.ctrlKey||e.metaKey)&&e.key.toLowerCase()==="s"){e.preventDefault();f.rte.save(false)}});
f.addEventListener("rte:save",e=>{["title","category","description"].forEach(k=>e.detail[k]=fld(k).value)});
const open=n=>{$$("[data-cd-open]").forEach(x=>x.hidden=!n);$$("[data-cd-open-n]").forEach(x=>x.textContent=n)};
f.addEventListener("rte:saved",e=>{const j=e.detail;if(!id&&j.id){id=j.id;f.dataset.save=j.base+"/draft";f.dataset.upload=j.base+"/images";f.action=N.url(j.base+"/draft");pub.action=N.url(j.base+"/publish");$("[data-rte-close]",f).href=N.url(j.base);history.replaceState(null,"",j.edit)}
$$("[data-cd-link]",box).forEach(a=>{a.href=N.url("hr/documents/"+id+a.dataset.cdLink);a.hidden=a.hasAttribute("data-cd-pdf")&&!j.pdf.ok});pub.elements.rev.value=j.version;
const st=$("[data-cd-state]",box);if(j.changed&&st.textContent==="Published"){st.textContent="Unpublished changes";st.className="pill pill-lemon"}
$("[data-cd-lang]",box).hidden=j.pdf.ok;if(j.pdf.language)$("[data-cd-langname]",box).textContent=j.pdf.language;$("[data-cd-emoji]",box).hidden=!(j.pdf.ok&&j.pdf.dropped.length);$("[data-cd-dropped]",box).textContent=j.pdf.dropped.join(" ");open(j.open)});
/* publish: save first, so what people read is what is on the screen */
$("[data-cd-publish]",box).addEventListener("click",async e=>{const b=e.currentTarget;if(!fld("title").value.trim()){N.toast("Give the document a title first.","error");fld("title").focus();return}if(!area.textContent.trim()&&!$("img,table",area)){N.toast("The document is still empty.","error");area.focus();return}
b.disabled=true;try{for(let i=0;i<3&&f.rte.dirty();i++)await f.rte.save(false)}finally{b.disabled=false}if(!f.rte.dirty()&&id)dlg.showModal()});
const ack=$("[data-cd-ack]"),rs=$("[data-cd-reset]");if(ack&&rs)ack.addEventListener("change",()=>{rs.hidden=!ack.checked;if(!ack.checked)$("input",rs).checked=false});
/* jump through the [to confirm] marks */
let at=-1;$("[data-cd-next]",box).addEventListener("click",()=>{const w=d.createTreeWalker(area,NodeFilter.SHOW_TEXT),hit=[];let n;while(n=w.nextNode()){const t=n.data.toLowerCase();for(let i=t.indexOf(markTxt);i>=0;i=t.indexOf(markTxt,i+1))hit.push([n,i])}open(hit.length);if(!hit.length)return;at=(at+1)%hit.length;const r=d.createRange();r.setStart(hit[at][0],hit[at][1]);r.setEnd(hit[at][0],hit[at][1]+markTxt.length);area.focus({preventScroll:true});const s=getSelection();s.removeAllRanges();s.addRange(r);const y=r.getBoundingClientRect().top;if(y<170||y>innerHeight-120)scrollBy({top:y-innerHeight/3,behavior:"smooth"})});
if(!id)fld("title").focus()}
/* ---- Create with Goraiya ---- */
const jobs=$("[data-cd-jobs]");if(jobs){const list=$("[data-cd-jobs-list]",jobs),sum=$("[data-cd-jobs-sum]",jobs);let s=JSON.parse(jobs.dataset.cdJobs),run=null,t=0,got=Date.now();
const secs=j=>{const n=j.secs+Math.round((Date.now()-got)/1000);return n<60?n+(n===1?" second":" seconds"):Math.floor(n/60)+" min "+n%60+" s"},
line=j=>j.status==="writing"?'Goraiya is writing. This takes a minute or two. <span data-s></span>':j.status==="queued"?"Waiting for its turn":j.status==="failed"?'<span class="err">'+N.esc(j.error||"The document could not be written.")+"</span>":j.published?"Published":"Draft ready. Please review it before publishing.",
act=j=>j.status==="done"?'<a class="btn sm '+(j.published?"ghost":"primary")+'" href="'+N.esc(j.url)+'">'+(j.published?"Open":"Review draft")+"</a>":j.status==="failed"?'<button type="button" class="btn sm soft" data-do="retry">Retry</button>':"",
key=()=>JSON.stringify(s.jobs.map(j=>[j.id,j.status,j.error,j.published])),
draw=()=>{jobs.hidden=!s.jobs.length;const done=s.jobs.filter(j=>j.status==="done").length;sum.textContent=s.open?s.open+" to write"+(done?", "+done+" ready":""):done?done+" ready":"";
if(list.dataset.k!==key()){list.dataset.k=key();list.innerHTML=s.jobs.map(j=>'<div class="cd-job '+j.status+'" data-id="'+j.id+'"><span class="cd-job-ic">'+(j.status==="writing"?"":j.status==="done"?"✓":j.status==="failed"?"!":"…")+'</span><div class="grow"><b>'+N.esc(j.title)+'</b><div class="small muted">'+line(j)+"</div></div>"+act(j)+(j.status!=="writing"?'<button type="button" class="btn sm ghost" data-do="dismiss" aria-label="'+(j.status==="queued"?"Cancel ":"Hide ")+N.esc(j.title)+'">'+(j.status==="queued"?"Cancel":"Hide")+"</button>":"")+"</div>").join("")}
s.jobs.forEach(j=>{const x=$('[data-id="'+j.id+'"] [data-s]',list);if(x)x.textContent=secs(j)})},
take=j=>{s=j;got=Date.now();draw();go()},
/* one document at a time; the answer of "run" may come late or never (slow server), the status poll shows what really happened */
go=()=>{clearTimeout(t);if(!s.open)return;if(!s.writing&&!run){run=N.req("hr/documents/goraiya/run",{body:{go:1}}).catch(()=>{}).then(()=>new Promise(r=>setTimeout(r,2500))).then(()=>{run=null})}t=setTimeout(()=>N.req("hr/documents/goraiya/status").then(take).catch(()=>{t=setTimeout(go,8e3)}),3e3)};
list.addEventListener("click",e=>{const b=e.target.closest("[data-do]");if(!b)return;b.disabled=true;N.req("hr/documents/goraiya/"+b.closest("[data-id]").dataset.id+"/"+b.dataset.do,{body:{go:1}}).then(take).catch(x=>{b.disabled=false;N.toast(x.message,"error")})});
draw();go();setInterval(()=>{if(s.writing)draw()},1e3)}
const tf=$("[data-cd-topics]");if(tf){const go=$("[data-cd-go]",tf),own=$("[name=own]",tf),count=()=>{const n=$$("[name='topics[]']:checked",tf).length+(own.value.trim()?1:0);go.disabled=!n;$("span",go).textContent=n===1?"Write 1 draft":n?"Write "+n+" drafts":"Write drafts"};tf.addEventListener("input",count);tf.addEventListener("submit",()=>{go.disabled=true});count()}
})();
