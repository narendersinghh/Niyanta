/* Client's private page: start the request, send the files one after the other (progress, try again), then hand it over. Without this script the form posts everything at once. */
(()=>{"use strict";const f=document.querySelector("form[data-portal]");if(!f||!window.NyFiles)return;const N=NyFiles,U=N.up(f),base=f.dataset.portal,b=f.querySelector(".cp-send"),t=b.querySelector("span"),er=f.querySelector("[data-portal-error]"),p=f.elements.project_id,d=f.elements.folder_id;let id=0,skip=false;
const fd=o=>{const x=new FormData();Object.entries(o).forEach(([k,v])=>x.append(k,v));return x},say=m=>{er.textContent=m||"";er.hidden=!m;if(m)er.scrollIntoView({block:"nearest"})},text=()=>f.elements.text.value.trim();
const lost=()=>U.items.filter(i=>i.st==="bad"&&i.again),dead=()=>U.items.filter(i=>i.st==="bad"&&!i.again),ok=()=>U.items.some(i=>i.st==="ok");
const label=()=>{t.textContent=lost().length?"Try again":skip&&dead().length?"Send without them":"Send"};
const folders=()=>{if(!d)return;const w=f.querySelector("[data-folder-field]");let n=0;d.querySelectorAll("optgroup").forEach(g=>{const on=!!p&&g.dataset.project===p.value;g.hidden=g.disabled=!on;if(on)n++});w.hidden=!n;const o=d.selectedOptions[0];if(!o||o.parentNode.disabled)d.value="0"};
if(p)p.addEventListener("change",folders);folders();U.onchange=()=>{if(!dead().length)skip=false;if(!b.disabled){label();if(!U.items.some(i=>i.st==="bad"))say("")}};f.elements.text.addEventListener("input",()=>{if(!U.items.some(i=>i.st==="bad"))say("")});
/* what stops the request from going out now, or "" */
const stop=()=>{const l=lost().length,x=dead().length;if(l)return(l===1?"One file did not arrive.":l+" files did not arrive.")+" Try again, or remove "+(l===1?"it.":"them.");
if(!text()&&!U.wait().length&&!ok())return x?"These files cannot be sent. Remove them or choose others.":"Write what you need or add a file.";
if(x&&!skip){skip=true;return(x===1?"One file cannot be sent.":x+" files cannot be sent.")+" Send without "+(x===1?"it, or remove it.":"them, or remove them.")}return""};
f.addEventListener("submit",async e=>{e.preventDefault();if(b.disabled)return;let m=U.wait().length?"":stop();if(!m&&dead().length&&!skip)m=stop();if(m){label();return say(m)}
say("");b.disabled=true;t.textContent="Sending…";
try{if(!id){id=(await N.send(base+"/requests",fd({text:text(),project_id:p?p.value:0,folder_id:d?d.value:0,files:U.wait().length}))).id;if(p)p.disabled=true;if(d)d.disabled=true}
await U.run(base+"/requests/"+id+"/files",{});m=stop();if(m){b.disabled=false;label();return say(m)}
await N.send(base+"/requests/"+id+"/send",fd({text:text()}));location.replace(base+"?sent=1")}
catch(x){b.disabled=false;label();say(x.status===404?"This page is not available any more. Please ask for a new link.":x.message)}});
const s=document.getElementById("sent");if(s){s.scrollIntoView({block:"center"});history.replaceState(null,"",base)}})();
