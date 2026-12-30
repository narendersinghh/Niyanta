/* Goraiya AI assistant drawer: open/close (Esc, focus return), conversations (DB, last one kept per tab), safe markdown-lite rendering, settings page helpers */
(()=>{"use strict";const d=document,N=window.Niyanta,$=(s,c=d)=>c.querySelector(s),$$=(s,c=d)=>[...c.querySelectorAll(s)];if(!N)return;
const sprite=($('meta[name="icons"]')||{}).content||"",ic=n=>`<svg class="ic sm"><use href="${sprite}#${n}"/></svg>`;
const ss={get(k){try{return sessionStorage.getItem(k)}catch(e){return null}},set(k,v){try{v==null?sessionStorage.removeItem(k):sessionStorage.setItem(k,v)}catch(e){}}};

/* ---------- markdown-lite: escape first, then allow a small safe subset ---------- */
const safeUrl=u=>{u=u.replace(/&amp;/g,"&");try{const x=new URL(u,location.href);if(x.origin!==location.origin)return null;let p=x.pathname+x.search+x.hash;if(N.base&&p.startsWith(N.base+"/"))p=p.slice(N.base.length);return/^\/(?!\/)/.test(p)?p:null}catch(e){return null}};
const inline=s=>{const code=[];s=s.replace(/`([^`\n]+)`/g,(m,c)=>{code.push(c);return"\u0000"+(code.length-1)+"\u0000"});
s=s.replace(/\[([^\]\n]{1,200})\]\(([^)\s]{1,300})\)/g,(m,t,u)=>{const p=safeUrl(u);return p?`<a href="${N.esc(N.url(p))}">${t}</a>`:t});
s=s.replace(/\*\*([^*\n]+)\*\*/g,"<b>$1</b>").replace(/(^|[\s(])\*([^*\s][^*\n]*?)\*(?=[\s).,;:!?]|$)/g,"$1<i>$2</i>").replace(/(^|[\s(])_([^_\s][^_\n]*?)_(?=[\s).,;:!?]|$)/g,"$1<i>$2</i>");
return s.replace(/\u0000(\d+)\u0000/g,(m,i)=>"<code>"+code[+i]+"</code>")};
const cells=l=>l.trim().replace(/^\||\|$/g,"").split("|").map(c=>c.trim());
const md=src=>{const L=N.esc(String(src||"").replace(/\r/g,"")).split("\n"),o=[];let i=0,para=[];const flush=()=>{if(para.length){o.push("<p>"+para.map(inline).join("<br>")+"</p>");para=[]}};
while(i<L.length){const l=L[i],t=l.trim();
if(/^```/.test(t)){flush();const b=[];i++;while(i<L.length&&!/^```/.test(L[i].trim()))b.push(L[i++]);i++;o.push("<pre><code>"+b.join("\n")+"</code></pre>");continue}
if(t.startsWith("|")&&i+1<L.length&&/^\|?\s*:?-{2,}/.test(L[i+1].trim())){flush();const h=cells(t);i+=2;const rows=[];while(i<L.length&&L[i].trim().startsWith("|"))rows.push(cells(L[i++]));
o.push('<div class="ai-tw"><table><thead><tr>'+h.map(c=>"<th>"+inline(c)+"</th>").join("")+"</tr></thead><tbody>"+rows.map(r=>"<tr>"+h.map((x,k)=>"<td>"+inline(r[k]||"")+"</td>").join("")+"</tr>").join("")+"</tbody></table></div>");continue}
let m;if((m=t.match(/^(#{1,6})\s+(.*)$/))){flush();o.push((m[1].length<=3?"<h4>":"<h5>")+inline(m[2])+(m[1].length<=3?"</h4>":"</h5>"));i++;continue}
if(/^(-{3,}|\*{3,})$/.test(t)){flush();o.push("<hr>");i++;continue}
if(/^[-*•]\s+/.test(t)||/^\d+[.)]\s+/.test(t)){flush();const ol=/^\d/.test(t),it=[];while(i<L.length&&(ol?/^\s*\d+[.)]\s+/:/^\s*[-*•]\s+/).test(L[i])){it.push(L[i].trim().replace(ol?/^\d+[.)]\s+/:/^[-*•]\s+/,""));i++}
o.push((ol?"<ol>":"<ul>")+it.map(x=>"<li>"+inline(x)+"</li>").join("")+(ol?"</ol>":"</ul>"));continue}
if(t===""){flush();i++;continue}para.push(t);i++}flush();return o.join("")};
N.md=md;

/* ---------- drawer ---------- */
const dr=$("[data-ai]"),root=d.documentElement;
if(!dr)root.classList.remove("ai-on","ai-now");
if(dr){/* someone else signed in on this tab: start clean */
if(ss.get("ny-ai-u")!==dr.dataset.u){["open","conv","wait","draft"].forEach(k=>ss.set("ny-ai-"+k,null));ss.set("ny-ai-u",dr.dataset.u);root.classList.remove("ai-on","ai-now")}
const msgs=$("[data-ai-msgs]",dr),scroll=$("[data-ai-scroll]",dr),welcome=$("[data-ai-welcome]",dr),typing=$("[data-ai-typing]",dr),form=$("[data-ai-form]",dr),input=$("[data-ai-input]",dr),send=$("[data-ai-send]",dr),scrim=$("[data-ai-scrim]"),menu=$("[data-ai-hist-menu]",dr),histBtn=$("[data-ai-hist]",dr),ready=dr.dataset.ready==="1";
let conv=+ss.get("ny-ai-conv")||null,loaded=null,busy=false,opener=null,tt,turn=0;
const say=ready&&N.dictate?N.dictate(input,$(".ai-input",dr)):null;
const launchers=()=>$$("[data-ai-open]");
const chips=$("[data-ai-chips]",dr);if(chips){try{JSON.parse(dr.dataset.suggest||"[]").forEach(s=>{const b=d.createElement("button");b.type="button";b.className="ai-chip";b.textContent=s;b.addEventListener("click",()=>ask(s));chips.append(b)})}catch(e){}}
const bottom=()=>{scroll.scrollTop=msgs.childElementCount?scroll.scrollHeight:0};
const empty=()=>{welcome.hidden=!!msgs.children.length};
/* ---------- cards of prepared changes: nothing is saved until the person presses the button ---------- */
const mk=(t,c,x)=>{const e=d.createElement(t);if(c)e.className=c;if(x!=null)e.textContent=x;return e},icn=(n,c="sm")=>{const s=mk("span");s.innerHTML='<svg class="ic '+c+'" aria-hidden="true"><use href="'+sprite+"#"+n+'"/></svg>';return s.firstChild},
YES=/^(yes|yes please|yep|ok|okay|confirm|do it|go ahead|sure|haan|ha|ho|हाँ|हां|हो|जी)[\s.!।]*$/i,NO=/^(no|no thanks|nope|cancel|nahi|नहीं|नाही)[\s.!।]*$/i,
here=()=>{let p=location.pathname;if(N.base&&p.startsWith(N.base))p=p.slice(N.base.length);return p.replace(/\/+$/,"")||"/"},
/* does the page behind the chat show such records? */
lists=u=>{const g=p=>{const s=p.split(/[/?#]/)[1]||"";return s==="tasks"?"projects":s},p=here();return p==="/"||g(p)===g(u)},
cards=(list,after)=>{const box=mk("div","ai-cards"),all=mk("button","btn primary ai-all"),G={busy:false},open=()=>items.filter(i=>i.a.state==="pending");let items=[];all.type="button";
const sum=()=>{const n=open().length;all.hidden=n<2&&!G.busy;if(!G.busy)all.textContent="Confirm all "+n;all.disabled=G.busy},
/* only the lower part of a card changes with its state */
foot=(I,err)=>{const a=I.a,s=a.state,f=I.ft,had=I.el.contains(d.activeElement);I.el.className="ai-card is-"+s;f.textContent="";
const line=(i,c,x)=>{const p=mk("p","ai-card-s "+c);p.append(icn(i),mk("span","",x));f.append(p)},row=mk("div","ai-card-b"),bt=(x,c,fn)=>{const b=mk("button","btn sm "+c,x);b.type="button";b.addEventListener("click",fn);row.append(b);return b};let main=null;
if(s==="pending"||s==="failed"){const m=err||a.note||(s==="failed"?a.result||"That did not work.":"");if(m)line("alert",err||s==="failed"?"bad":"note",m);if(!a.final){main=bt(s==="failed"?"Try again":a.button||"Confirm","primary",()=>{if(!G.busy)go(I,true)});bt("Cancel","ghost",()=>{if(!G.busy)go(I,false)})}}
else if(s==="executed"){line("check","ok",a.result||"Done.");if(a.url){if(a.url.split("#")[0]!==here()+location.search){main=mk("a","btn sm soft","Open");main.href=N.url(a.url);row.append(main)}if(lists(a.url)){const b=bt("Refresh page","ghost",()=>location.reload());main=main||b}}}
else line(s==="approved"?"clock":"x","",s==="approved"?"This was started. Check it in Niyanta before you try again.":s==="expired"?a.result||"Not confirmed in time.":a.result||"Cancelled");
if(row.firstChild)f.append(row);if(had){const nx=open()[0];(main||(nx&&nx.ft.querySelector(".btn"))||input).focus({preventScroll:true})}},
go=async(I,yes)=>{if(I.run)return false;I.run=true;const b=[...I.ft.querySelectorAll(".btn")];b.forEach(x=>x.setAttribute("aria-disabled","true"));I.el.setAttribute("aria-busy","true");const m=b[yes?0:1];if(m)m.textContent="Working…";let e="";
try{const j=await N.req("ai/actions/"+I.a.id+"/"+(yes?"confirm":"cancel"),{body:{}});I.a=j.action;if(I.a.changed)fill(I)}catch(x){e=x.message||"That did not work. Please try again."}
I.run=false;I.el.removeAttribute("aria-busy");foot(I,e);sum();return!e&&I.a.state===(yes?"executed":"rejected")};
const fill=I=>{const dl=I.dl;dl.textContent="";(I.a.lines||[]).forEach(([k,o,n])=>{const r=mk("div"),v=mk("dd"),x=mk("div","ai-v");n=String(n==null?"":n);if(o!=null){x.append(mk("span","ai-sr","was "),mk("s","",o),icn("arrow-right"),mk("span","ai-sr"," now "),mk("b","",n))}else if(n.includes("\n"))n.split("\n").forEach(l=>x.append(mk("div","",l||"\u00a0")));else x.textContent=n;v.append(x);
if(n.length>300||n.split("\n").length>6){const m=mk("button","ai-more","Show all");m.type="button";m.setAttribute("aria-expanded","false");x.classList.add("cut");m.addEventListener("click",()=>{const cut=x.classList.toggle("cut");m.textContent=cut?"Show all":"Show less";m.setAttribute("aria-expanded",String(!cut))});v.append(m)}
r.append(mk("dt","",k),v);dl.append(r)})};
items=list.map(a=>{const el=mk("section","ai-card"),h=mk("div","ai-card-h"),ch=mk("span","ai-card-ic"),t=mk("div","ai-card-t"),dl=mk("dl"),I={a,el,dl,ft:mk("div","ai-card-f")};
ch.append(icn(a.icon||"edit"));t.append(mk("b","",a.head));if(a.subject)t.append(mk("span","",a.subject));h.append(ch,t);el.setAttribute("aria-label",a.head+(a.subject?": "+a.subject:""));
fill(I);
el.append(h,dl,I.ft);foot(I);box.append(el);return I});
G.pending=open;G.run=async yes=>{if(G.busy)return;G.busy=true;const l=open(),had=box.contains(d.activeElement);sum();for(let i=0;i<l.length;i++){all.textContent="Working… "+(i+1)+" of "+l.length;l[i].el.scrollIntoView({block:"nearest"});if(!await go(l[i],yes))break}
G.busy=false;sum();if(had&&!box.contains(d.activeElement)){const nx=open()[0];((nx&&nx.ft.querySelector(".btn"))||input).focus({preventScroll:true})}};
all.addEventListener("click",()=>G.run(true));sum();box.append(all);after.after(box);return G};
const bubble=(m)=>{const w=d.createElement("div");w.className="ai-msg "+m.role;
if(m.role==="user"){w.innerHTML='<div class="ai-bubble"></div>';$(".ai-bubble",w).textContent=m.content}
else{w.innerHTML='<span class="ai-ava sm"><img src="'+N.esc(N.url("assets/img/logo.svg"))+'" alt=""></span><div class="ai-col"><div class="ai-bubble md">'+(m.role==="error"?'<span class="ai-err">'+ic("alert")+N.esc(m.content)+"</span>":md(m.content))+"</div>"+
(m.role==="assistant"?'<div class="ai-meta">'+(m.tools&&m.tools.length?'<span class="ai-used" title="Data Goraiya looked up">'+ic("database")+N.esc(m.tools.join(" · "))+"</span>":"")+'<button type="button" class="ai-copy" title="Copy answer" aria-label="Copy answer">'+ic("copy")+"</button></div>":"")+"</div>";
if(m.actions&&m.actions.length)w.group=cards(m.actions,$(".ai-bubble",w));
const cp=$(".ai-copy",w);if(cp)cp.addEventListener("click",()=>{N.copy(m.content).then(()=>N.toast("Copied"),()=>N.toast("The browser did not allow copying.","error"))})}
msgs.append(w);empty();return w};
const reset=()=>{msgs.innerHTML="";loaded=null;empty()};
const setConv=id=>{conv=id||null;ss.set("ny-ai-conv",conv)};
const load=async id=>{if(!id||loaded===id)return;try{const j=await N.req("ai/conversations/"+id);if(conv!==id||busy)return;msgs.innerHTML="";j.messages.forEach(bubble);loaded=id;empty();
if(j.pending)wait(id);else{keep(null);if(j.failed)sorry(j.failed,(j.messages.filter(m=>m.role==="user").pop()||{}).content)}bottom()}catch(e){if(e.status===404&&conv===id){keep(null);setConv(null);reset()}}};
/* ---------- the answer is written on the server: it arrives here whatever page is open by then ---------- */
const shown=()=>dr.classList.contains("open"),news=on=>launchers().forEach(b=>{b.classList.toggle("has-new",on);b.title=on?"Goraiya has answered":"Ask Goraiya, your AI assistant"}),
keep=o=>ss.set("ny-ai-wait",o&&JSON.stringify(o)),kept=()=>{try{return JSON.parse(ss.get("ny-ai-wait"))}catch(e){return null}},
sorry=(m,text)=>{bubble({role:"error",content:m||"Something went wrong. Please try again."});if(text&&!input.value){input.value=text;draft();grow()}},
/* a new chat, another chat: the old answer goes into its own chat, not here */
leave=()=>{turn++;keep(null);busyOn(false)},
wait=async id=>{const t=++turn,end=Date.now()+11e4;busyOn(true);let j=null,ms=700;while(t===turn&&Date.now()<end){await new Promise(r=>setTimeout(r,ms));if(t!==turn)return;ms=Math.min(ms+200,2e3);try{j=await N.req("ai/conversations/"+id+"/answer");if(!j.pending)break}catch(e){j=null;if(e.status&&e.status<500&&e.status!==429){j={failed:e.status===404?"This chat was deleted.":e.message};break}}}
if(t!==turn)return;const q=(kept()||{}).q;busyOn(false);keep(null);if(loaded===id){if(j&&j.message)bubble(j.message);else sorry(j&&j.failed||"The answer took too long. Please ask again.",q);bottom()}
if(!shown())news(true);else if(d.activeElement===d.body)input.focus()};
const busyOn=on=>{busy=on;typing.hidden=!on;send.disabled=on||!ready;dr.classList.toggle("is-busy",on);clearTimeout(tt);if(on){const t=$("[data-ai-typing-text]",dr);t.textContent="Looking it up…";tt=setTimeout(()=>t.textContent="Still working on it…",9000)}if(on)bottom()};
const draft=()=>ss.set("ny-ai-draft",input.value);
const ask=async text=>{text=String(text||"").trim();if(!text||busy||!ready)return;if(say)say.stop(true);
/* a short yes or no while changes wait answers the cards */
const last=msgs.lastElementChild,g=last&&last.group;if(g&&g.pending().length&&(YES.test(text)||NO.test(text))){input.value="";grow();return g.run(YES.test(text))}
bubble({role:"user",content:text});input.value="";draft();grow();busyOn(true);const t=++turn,key=Math.random().toString(36).slice(2,10).padEnd(8,"0")+Date.now().toString(36).slice(-8);keep({k:key,q:text});
try{const j=await N.req("ai/chat",{body:{message:text,conversation_id:conv||"",key}});if(t!==turn)return;setConv(j.conversation.id);loaded=j.conversation.id;if(j.pending)return wait(conv);bubble(j.message);if(!shown())news(true)}
catch(e){if(t!==turn||bye)return;const c=e.data&&e.data.conversation;if(c){setConv(c.id);loaded=c.id}sorry(e.message,text)}
keep(null);busyOn(false);bottom();if(shown())input.focus()};
let bye=false;addEventListener("pagehide",()=>{bye=true});addEventListener("pageshow",()=>{bye=false});
const grow=()=>{input.style.height="36px";input.style.height=Math.min(input.scrollHeight,160)+"px"};
/* again = it was open on the page before: there at once, without taking the cursor */
const open=again=>{if(!dr.hidden&&shown())return;news(false);opener=again?null:d.activeElement;dr.hidden=false;scrim&&(scrim.hidden=false);const on=()=>{dr.classList.add("open");scrim&&scrim.classList.add("open")};if(again){root.classList.add("ai-now");on();setTimeout(()=>root.classList.remove("ai-now"),60)}else requestAnimationFrame(on);d.documentElement.classList.add("ai-on");
launchers().forEach(b=>b.setAttribute("aria-expanded","true"));ss.set("ny-ai-open","1");if(conv)load(conv);if(!again)setTimeout(()=>(ready?input:$("[data-ai-close]",dr)).focus(),60);bottom()};
const close=()=>{if(say)say.stop(true);dr.classList.remove("open");scrim&&scrim.classList.remove("open");d.documentElement.classList.remove("ai-on");launchers().forEach(b=>b.setAttribute("aria-expanded","false"));ss.set("ny-ai-open",null);hideMenu();
setTimeout(()=>{if(!dr.classList.contains("open")){dr.hidden=true;scrim&&(scrim.hidden=true)}},260);(opener&&opener!==d.body&&d.contains(opener)?opener:launchers()[0])?.focus()};
const hideMenu=()=>{menu.hidden=true;histBtn.setAttribute("aria-expanded","false")};
const showMenu=async()=>{menu.hidden=false;histBtn.setAttribute("aria-expanded","true");const l=$("[data-ai-hist-list]",menu);l.innerHTML='<div class="ai-hist-empty">Loading…</div>';
try{const j=await N.req("ai/conversations");l.innerHTML=j.items.length?"":'<div class="ai-hist-empty">No chats yet.</div>';
j.items.forEach(c=>{const r=d.createElement("div");r.className="ai-hist-item"+(c.id===conv?" on":"");r.innerHTML='<button type="button" class="ai-hist-open"><b></b><small></small></button><button type="button" class="ai-hist-del" title="Delete chat" aria-label="Delete chat">'+ic("trash")+"</button>";
$("b",r).textContent=c.title;$("small",r).textContent=c.ago;$(".ai-hist-open",r).addEventListener("click",()=>{hideMenu();leave();setConv(c.id);loaded=null;load(c.id);input.focus()});
$(".ai-hist-del",r).addEventListener("click",async e=>{e.stopPropagation();if(!confirm("Delete this chat?"))return;try{await N.req("ai/conversations/"+c.id+"/delete",{body:{}});r.remove();if(c.id===conv){leave();setConv(null);reset()}}catch(x){N.toast(x.message,"error")}});l.append(r)})}
catch(e){l.innerHTML='<div class="ai-hist-empty">'+N.esc(e.message)+"</div>"}};
d.addEventListener("click",e=>{if(e.target.closest("[data-ai-open]")){e.preventDefault();dr.classList.contains("open")?close():open()}
if(e.target.closest("[data-ai-close]")||e.target.closest("[data-ai-scrim]"))close();
if(e.target.closest("[data-ai-new]")){leave();setConv(null);reset();hideMenu();input.focus()}
if(e.target.closest("[data-ai-hist]")){menu.hidden?showMenu():hideMenu()}else if(!e.target.closest("[data-ai-hist-menu]"))hideMenu()});
d.addEventListener("keydown",e=>{if(e.key==="Escape"&&dr.classList.contains("open")){if(!menu.hidden){hideMenu();histBtn.focus()}else close()}
if(e.key==="Tab"&&dr.classList.contains("open")&&innerWidth<=700){const f=$$('button:not([disabled]),textarea:not([disabled]),a[href]',dr).filter(x=>x.offsetParent);if(!f.length)return;const a=f[0],z=f[f.length-1];
if(e.shiftKey&&d.activeElement===a){e.preventDefault();z.focus()}else if(!e.shiftKey&&d.activeElement===z){e.preventDefault();a.focus()}}});
/* Enter or Send while it records: write the words down first, they can be read before they are sent */
const sendIt=e=>{e.preventDefault();if(!(say&&say.hold()))ask(input.value)};form.addEventListener("submit",sendIt);
input.addEventListener("keydown",e=>{if(e.key==="Enter"&&!e.shiftKey&&!e.isComposing)sendIt(e)});
input.addEventListener("input",()=>{grow();draft()});
/* deep link: ?ai=open[&c=id] */
const q=new URLSearchParams(location.search);if(q.get("ai")==="open"){const c=+q.get("c");if(c){setConv(c);loaded=null}q.delete("ai");q.delete("c");history.replaceState(null,"",location.pathname+(q.toString()?"?"+q:"")+location.hash);open()}
/* on a phone it covers the page: back after a reload, not after following a link */
else if(ss.get("ny-ai-open")==="1"&&(innerWidth>700||(performance.getEntriesByType("navigation")[0]||{}).type==="reload"))open(true);else root.classList.remove("ai-on","ai-now");
if(ready&&!input.value){input.value=ss.get("ny-ai-draft")||"";if(!dr.hidden)grow()}
/* a question of the page before: its answer is on the way, or the page was left before the question arrived */
const w=kept();if(w&&ready)(async()=>{let id=0;for(let i=0;i<4&&!id;i++){if(i)await new Promise(r=>setTimeout(r,600));try{id=(await N.req("ai/asked?key="+encodeURIComponent(w.k||""))).id}catch(e){}}
if(busy||turn)return;if(!id){keep(null);if(!input.value){input.value=w.q;draft();grow()}return}
if(id!==conv)setConv(id);loaded=null;if(shown())load(id);else wait(id)})();
empty()}

/* ---------- settings page: presets fill the model form; test connection ---------- */
const mf=$("[data-ai-model-form]");if(mf){const f=n=>mf.elements[n],dl=$("#ai-model-list"),pre=$$("[data-preset]",mf);
const apply=(p,keep)=>{pre.forEach(x=>x.classList.toggle("on",x===p));const v=p.dataset;f("preset").value=v.preset;$("[data-custom-only]",mf).hidden=v.preset!=="custom";$("[data-key-row]",mf).hidden=v.provider==="mock";
dl.innerHTML="";JSON.parse(v.models||"[]").forEach(m=>{const o=d.createElement("option");o.value=m;dl.append(o)});$("[data-preset-hint]",mf).textContent=v.hint||"";
if(!keep){f("base_url").value=v.url||"";f("model").value=JSON.parse(v.models||"[]")[0]||"";if(!f("label").dataset.touched)f("label").value=v.name||"";f("base_url").placeholder=v.url||"https://example.com/v1"}
f("api_key").placeholder=f("api_key").dataset.saved==="1"?"•••• saved, leave blank to keep":(v.needsKey==="1"?"Paste your API key":"Optional")};
pre.forEach(p=>p.addEventListener("click",()=>apply(p,false)));f("label").addEventListener("input",()=>{f("label").dataset.touched="1"});
const dlg=mf.closest("dialog"),title=$("[data-model-title]",dlg);
const fill=(m)=>{mf.reset();f("label").dataset.touched=m?"1":"";mf.action=N.url(m?"ai/models/"+m.id:"ai/models");title.textContent=m?"Edit model":"Add a model";f("api_key").dataset.saved=m&&m.has_key?"1":"";$("[data-clear-key]",mf).hidden=!(m&&m.has_key);
const p=pre.find(x=>x.dataset.preset===(m?m.preset:"openai"))||pre[0];apply(p,!!m);if(m){f("label").value=m.label;f("base_url").value=m.base_url||"";f("model").value=m.model;f("max_tokens").value=m.max_tokens||"";f("temperature").value=m.temperature??"";f("provider").value=m.provider==="mock"?"openai_compatible":m.provider;f("inactive").checked=!+m.active;f("is_default").checked=!!+m.is_default}};
d.addEventListener("click",e=>{const a=e.target.closest("[data-model-add]"),ed=e.target.closest("[data-model-edit]");if(a){fill(null);dlg.showModal();f("label").focus()}if(ed){fill(JSON.parse(ed.dataset.modelEdit));dlg.showModal();f("label").focus()}});
if(dlg.hasAttribute("data-open")){const p=pre.find(x=>x.dataset.preset===f("preset").value)||pre[0];apply(p,true)}}
$$("[data-model-test]").forEach(b=>b.addEventListener("click",async()=>{const out=$("[data-test-out='"+b.dataset.modelTest+"']");b.disabled=true;out.className="ai-test small muted";out.textContent="Testing…";
try{const j=await N.req("ai/models/"+b.dataset.modelTest+"/test",{body:{}});out.className="ai-test small ok";out.textContent=j.message}catch(e){out.className="ai-test small bad";out.textContent=e.message}finally{b.disabled=false}}));
})();
