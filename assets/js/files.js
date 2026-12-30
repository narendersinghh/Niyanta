/* Files: viewer for photos, videos and sound (a[data-view]), and uploads one after the other with progress and retry. Works without app.js (client's private page). */
(()=>{"use strict";const d=document,el=(t,c,x)=>{const e=d.createElement(t);if(c)e.className=c;if(x!==undefined)e.textContent=x;return e};
const size=b=>b>=1073741824?(b/1073741824).toFixed(1)+" GB":b>=1048576?(b/1048576).toFixed(1).replace(".0","")+" MB":Math.max(b?1:0,Math.round(b/1024))+" KB";
/* ---- viewer ---- */
let dlg,list=[],at=0;
const btn=(c,t,l)=>{const b=el("button",c,t);b.type="button";b.setAttribute("aria-label",l);return b};
const build=()=>{dlg=el("dialog","fv");const i=el("div","fv-in"),h=el("div","fv-h"),b=el("div","fv-b"),a=el("a","","Download"),x=btn("","✕","Close"),p=btn("fv-n p","‹","Previous"),n=btn("fv-n n","›","Next");
h.append(el("b"),a,x);i.append(h,b);dlg.append(i,p,n);d.body.append(dlg);x.onclick=()=>dlg.close();p.onclick=()=>show(at-1);n.onclick=()=>show(at+1);
dlg.addEventListener("close",()=>b.replaceChildren());b.addEventListener("click",e=>{if(e.target===b)dlg.close()});
dlg.addEventListener("keydown",e=>{if(e.target.matches("video,audio"))return;if(e.key==="ArrowLeft")show(at-1);if(e.key==="ArrowRight")show(at+1)});
let sx=null;b.addEventListener("touchstart",e=>{sx=e.touches.length===1&&!e.target.matches("video,audio")?e.touches[0].clientX:null},{passive:true});b.addEventListener("touchend",e=>{if(sx===null)return;const m=e.changedTouches[0].clientX-sx;if(Math.abs(m)>60)show(at+(m<0?1:-1))})};
const show=i=>{if(!list.length)return;at=(i+list.length)%list.length;const s=list[at],k=s.dataset.view,b=dlg.querySelector(".fv-b"),m=el(k==="image"?"img":k);
m.onerror=()=>b.replaceChildren(el("p","fv-m",k==="image"?"This picture could not be shown.":"Your browser cannot play this file. Download it to open it on your device."));
if(k==="image")m.alt=s.dataset.name;else{m.controls=true;m.autoplay=true;m.playsInline=true}m.src=s.href;b.replaceChildren(m);
dlg.querySelector(".fv-h b").textContent=s.dataset.name;dlg.querySelector(".fv-h a").href=s.dataset.get;dlg.querySelectorAll(".fv-n").forEach(x=>x.hidden=list.length<2)};
d.addEventListener("click",e=>{const a=e.target.closest("a[data-view]");if(!a||e.ctrlKey||e.metaKey||e.shiftKey||e.button)return;e.preventDefault();if(!dlg)build();list=[...d.querySelectorAll("a[data-view]")].filter(x=>x.offsetParent);dlg.showModal();show(Math.max(0,list.indexOf(a)))});
/* ---- uploads: up(form) keeps the chosen files of a form; run(url,data) sends the waiting ones one after the other and says how many failed ---- */
const send=(url,data,on)=>new Promise((ok,no)=>{const x=new XMLHttpRequest();x.open("POST",url);x.setRequestHeader("Accept","application/json");x.setRequestHeader("X-Requested-With","XMLHttpRequest");
x.upload.onprogress=e=>{if(e.lengthComputable&&on)on(e.loaded/e.total)};x.onerror=()=>no(new Error("No connection. Check the internet and try again."));
x.onload=()=>{let j=null;try{j=JSON.parse(x.responseText)}catch(e){}if(x.status>=200&&x.status<300&&j)return ok(j);const f=j&&j.errors&&Object.values(j.errors)[0];const er=new Error(x.status===413?"This file is too large.":(f||j&&(j.error||j.message)||"This did not work. Please try again."));er.status=x.status;no(er)};x.send(data)});
const up=f=>{const inp=f.querySelector("input[type=file]"),ul=f.querySelector("[data-up-list]"),zone=inp.closest(".dropzone")||f,max=+f.dataset.max||0,ext=(f.dataset.ext||"").split(","),U={items:[],busy:false,onchange:null};
const draw=i=>{const w=i.row;w.className="up-item "+(i.st||"");w.querySelector(".up-s").textContent=i.st==="bad"?i.msg:i.st==="ok"?"Uploaded · "+size(i.file.size):i.st==="go"?(i.p>=1?"Saving…":Math.round(i.p*100)+"% of "+size(i.file.size)):size(i.file.size);
const p=w.querySelector(".progress");p.hidden=i.st!=="go";p.firstChild.style.width=Math.round((i.p||0)*100)+"%";w.querySelector(".up-r").hidden=!(i.st==="bad"&&i.again&&!U.busy);w.querySelector(".up-x").hidden=i.st==="ok"||i.st==="go"};
const upd=()=>{ul.hidden=!U.items.length;inp.required=inp.dataset.need!==undefined&&!U.items.length;if(U.onchange)U.onchange()};
U.add=files=>{for(const x of files){if(U.items.some(i=>i.file.name===x.name&&i.file.size===x.size&&i.file.lastModified===x.lastModified))continue;const i={file:x,st:"",p:0},w=el("div"),s=el("span","up-s"),a=el("span","up-a"),r=el("button","btn sm soft up-r","Try again"),c=btn("up-x","×","Remove "+x.name),p=el("span","progress");
r.type="button";p.append(el("span"));w.append(el("b","",x.name),s,a,p);a.append(r,c);w.firstChild.title=x.name;i.row=w;c.onclick=()=>{U.items=U.items.filter(y=>y!==i);w.remove();upd()};r.onclick=()=>{i.st="";draw(i);f.requestSubmit()};
const e=(x.name.split(".").pop()||"").toLowerCase();if(ext[0]&&!ext.includes(e)){i.st="bad";i.msg="This kind of file is not accepted."}else if(max&&x.size>max){i.st="bad";i.msg="Too large: "+size(x.size)+". The limit is "+size(max)+"."}else if(!x.size){i.st="bad";i.msg="This file is empty."}
U.items.push(i);ul.append(w);draw(i)}upd()};
U.wait=()=>U.items.filter(i=>i.st===""||i.st==="bad"&&i.again);
U.run=async(url,data)=>{U.busy=true;for(const i of U.wait()){i.st="go";i.p=0;draw(i);i.row.scrollIntoView({block:"nearest"});const b=new FormData();Object.entries(data).forEach(([k,v])=>b.append(k,v));b.append("file",i.file);
try{await send(url,b,p=>{i.p=p;draw(i)});i.st="ok"}catch(e){i.st="bad";i.msg=e.message;i.again=e.status!==422&&e.status!==413;if(e.status===404||e.status===403){U.busy=false;draw(i);throw e}}draw(i)}
U.busy=false;U.items.forEach(draw);return U.items.filter(i=>i.st==="bad").length};
inp.addEventListener("change",()=>{U.add(inp.files);inp.value=""});if(inp.required)inp.dataset.need="";
["dragenter","dragover"].forEach(t=>zone.addEventListener(t,e=>{e.preventDefault();zone.classList.add("over")}));["dragleave","drop"].forEach(t=>zone.addEventListener(t,e=>{e.preventDefault();zone.classList.remove("over")}));
zone.addEventListener("drop",e=>{if(!U.busy)U.add([...e.dataTransfer.files].filter(x=>x.size||x.type))});
addEventListener("beforeunload",e=>{if(U.busy)e.preventDefault()});return U};
window.NyFiles={up,send,size};
/* project page: upload dialog. Everything arrived = reload; something failed = the dialog stays with "Try again" */
d.querySelectorAll("form[data-uploads]").forEach(f=>{const U=up(f),b=f.querySelector(".form-actions .btn.primary");let some=false;
f.addEventListener("submit",async e=>{e.preventDefault();e.stopImmediatePropagation();if(U.busy||!U.wait().length)return;b.disabled=true;let bad=1;
try{const n=f.elements.folder_id;bad=await U.run(f.action,{_token:f.elements._token.value,folder_id:n?n.value:0})}catch(x){window.Niyanta&&Niyanta.toast(x.message,"error")}
b.disabled=false;some=some||U.items.some(i=>i.st==="ok");if(!bad)location.reload()},true);
const m=f.closest("dialog");if(m)m.addEventListener("close",()=>{if(some&&!U.busy)location.reload()})});
/* bar for the selected files */
d.querySelectorAll("[data-pick-bar]").forEach(b=>{const s=()=>{b.hidden=!d.querySelector('input[name="ids[]"][form="'+b.id+'"]:checked')};d.addEventListener("change",s);s()})})();
