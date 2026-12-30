/* Dictation for Goraiya: N.dictate(textarea,box) puts a microphone button behind the textarea and a line below box while it listens; the words appear at the cursor and can be edited before sending.
   The browser does the listening (Chrome, Edge, Safari). Where it cannot (Brave, Chromium, Firefox…), tape() records and Niyanta has it written down by the AI provider named in data-say of the drawer; without one there is no button.
   Returns {stop(drop), hold()}: drop = forget what is still being recognised; hold() ends a recording first and is true while its words are still to come. */
(()=>{"use strict";const d=document,N=window.Niyanta,R=window.SpeechRecognition||window.webkitSpeechRecognition,A=window.AudioContext||window.webkitAudioContext;if(!N)return;
const via=(d.querySelector("[data-say]")||{dataset:{}}).dataset.say||"",can=via&&A&&window.MediaRecorder&&navigator.mediaDevices;if(!window.isSecureContext||!R&&!can){N.dictate=()=>null;return}
const sprite=(d.querySelector('meta[name="icons"]')||{}).content||"",ic=n=>'<svg class="ic sm" aria-hidden="true"><use href="'+sprite+"#"+n+'"/></svg>',
ls={get(k){try{return localStorage.getItem(k)}catch(e){return null}},set(k,v){try{localStorage.setItem(k,v)}catch(e){}}},K="ny-say-lang",LANG={"en-IN":"English (India)","hi-IN":"हिन्दी","mr-IN":"मराठी","en-GB":"English (UK)","en-US":"English (US)"},
own=navigator.language||"en-IN",home=()=>{const z=Intl.DateTimeFormat().resolvedOptions().timeZone;return/^en/i.test(own)&&/Kolkata|Calcutta/.test(z)?"en-IN":/-/.test(own)?own:own==="en"?"en-IN":own},
ERR={mic:"The recording did not work. Please try again.",silent:"I did not hear anything. Is the right microphone switched on?","not-allowed":"The microphone is blocked. Allow it for this site in your browser, then try again.","service-not-allowed":"Dictation is switched off in this browser.","audio-capture":"No microphone was found.",network:"This browser has no speech service. Use Google Chrome or Edge.","language-not-supported":"Your browser cannot listen in this language. Pick another one."},
/* what another way of listening can solve; the choice is kept for a week, then the browser gets another try */
SWAP=/^(network|service-not-allowed|language-not-supported)$/,WEEK=6048e5,MAX=120,HZ=16e3;
/* recorded sound as a 16 kHz mono WAV, null when it is silent */
const wav=async b=>{const c=new A();let s;try{s=await c.decodeAudioData(await b.arrayBuffer())}finally{c.close()}
const o=new OfflineAudioContext(1,Math.max(1,Math.min(MAX+2,s.duration)*HZ|0),HZ),n=o.createBufferSource();n.buffer=s;n.connect(o.destination);n.start();const f=(await o.startRendering()).getChannelData(0);
let top=0;for(let i=0;i<f.length;i+=800){let q=0;const e=Math.min(f.length,i+800);for(let j=i;j<e;j++)q+=f[j]*f[j];top=Math.max(top,q/(e-i))}if(top<9e-6)return null;
const v=new DataView(new ArrayBuffer(44+f.length*2)),t=(p,x)=>{for(let i=0;i<4;i++)v.setUint8(p+i,x.charCodeAt(i))},u=(p,x)=>v.setUint32(p,x,true),h=(p,x)=>v.setUint16(p,x,true);
t(0,"RIFF");u(4,36+f.length*2);t(8,"WAVE");t(12,"fmt ");u(16,16);h(20,1);h(22,1);u(24,HZ);u(28,HZ*2);h(32,2);h(34,16);t(36,"data");u(40,f.length*2);for(let i=0;i<f.length;i++)v.setInt16(44+i*2,Math.max(-1,Math.min(1,f[i]))*32767,true);return new Blob([v],{type:"audio/wav"})},
/* the same handles as SpeechRecognition, but it records and all words come at the end */
tape=()=>{let m,s,gone=false,q=false,tick;const ab=new AbortController(),off=()=>{clearInterval(tick);if(s)s.getTracks().forEach(x=>x.stop())},fail=e=>{off();if(gone)return;r.onerror({error:e});r.onend()},
r={tape:true,async start(){try{s=await navigator.mediaDevices.getUserMedia({audio:{channelCount:1,echoCancellation:true,noiseSuppression:true,autoGainControl:true}})}catch(e){return fail(e.name==="NotAllowedError"?"not-allowed":e.name==="NotFoundError"?"audio-capture":"mic")}
if(gone||q)return gone?off():fail("");const p=[],t0=Date.now();try{m=new MediaRecorder(s);m.ondataavailable=e=>{if(e.data.size)p.push(e.data)};
m.onstop=async()=>{off();if(gone)return;try{const b=await wav(new Blob(p,{type:m.mimeType}));if(gone)return;if(!b)return fail("silent");const f=new FormData();f.append("audio",b,"speech.wav");f.append("lang",r.lang);const j=await N.req("ai/dictate",{body:f,signal:ab.signal});if(gone)return;if(!j.text)return fail("silent");r.onresult({results:[[{transcript:j.text}]]});r.onend()}catch(e){fail(e.status===undefined?"mic":{text:e.message})}};
m.start()}catch(e){return fail("mic")}
r.ontime(0);tick=setInterval(()=>{const n=(Date.now()-t0)/1e3|0;if(n>=MAX)r.onfull();else r.ontime(n)},500)},
stop(){q=true;clearInterval(tick);if(m&&m.state!=="inactive")m.stop()},abort(){gone=true;ab.abort();if(m&&m.state!=="inactive")m.stop();off()}};return r};
let now=null,byUs=can&&(!R||Date.now()-(+ls.get("ny-say-srv")||0)<WEEK);
N.dictate=(t,box)=>{const b=d.createElement("button"),bar=d.createElement("div"),say=(on)=>{const l=on?"Stop dictation":"Dictate";b.innerHTML=ic(on?"stop":"mic");b.title=l;b.setAttribute("aria-label",l);b.setAttribute("aria-pressed",on)};
b.type="button";b.className="dc-b";say(false);t.after(b);bar.className="dc-bar";bar.hidden=true;bar.innerHTML='<span class="dc-w" aria-hidden="true"><i></i><i></i><i></i></span><span class="dc-m" role="status"></span><span class="dc-t" aria-hidden="true"></span><select class="dc-l" aria-label="Language you speak"></select><small class="dc-p"></small>';box.after(bar);
const msg=bar.querySelector(".dc-m"),sel=bar.querySelector("select"),tip=bar.querySelector(".dc-p"),clock=bar.querySelector(".dc-t");let lang=ls.get(K)||home(),rec=null,on=false,head="",tail="",said="",mute=0,mine=false,hide;
if(!LANG[lang])LANG[lang]=(()=>{try{return new Intl.DisplayNames([own],{type:"language"}).of(lang)}catch(e){return lang}})();
Object.entries(LANG).forEach(([v,l])=>sel.add(new Option(l,v,false,v===lang)));
const line=(m,bad)=>{clearTimeout(hide);bar.hidden=!m;bar.classList.toggle("bad",!!bad);msg.textContent=m||"";clock.textContent="";bar.classList.toggle("busy",!!rec&&!on||!!bad&&m!==ERR["language-not-supported"]);if(bad)hide=setTimeout(()=>{if(!on)bar.hidden=true},8e3)},
/* write the words between what was there; false when the field is full */
put=s=>{s=s.replace(/\s+/g," ").trim();if(s){if(/\S$/.test(head))s=" "+s;else if(!head.trim())s=s[0].toUpperCase()+s.slice(1);if(/^[^\s.,;:!?)]/.test(tail))s+=" "}
const max=t.maxLength>0?t.maxLength-head.length-tail.length:1/0,ok=s.length<=max;if(!ok)s=s.slice(0,Math.max(0,max));t.value=head+s+tail;const c=head.length+s.length;t.setSelectionRange(c,c);t.scrollTop=t.scrollHeight;mine=true;t.dispatchEvent(new Event("input",{bubbles:true}));mine=false;return ok},
base=()=>{const a=d.activeElement===t||t.selectionEnd?t.selectionEnd:t.value.length;head=t.value.slice(0,a);tail=t.value.slice(a);said=""},
end=(m)=>{const r=rec;on=false;rec=null;if(now===api)now=null;b.classList.remove("on");say(false);if(r){r.onresult=r.onend=r.onerror=()=>{};try{r.abort()}catch(e){}}line(m,!!m)},
hint=()=>{const k=K+(byUs?"-via":"-ok");tip.textContent=ls.get(k)?"":byUs?"The sound goes to "+via+" to be turned into text. Niyanta does not keep it.":"Your browser may send the sound to its maker (Google, Microsoft or Apple) to turn it into text.";ls.set(k,"1")},
listen=()=>{const r=rec=byUs?tape():new R();let heard=false,up=false,err="";const swap=()=>{r.onresult=r.onend=r.onerror=()=>{};try{r.abort()}catch(e){}byUs=true;ls.set("ny-say-srv",Date.now());if(!on)return end("Please say that again. Niyanta listens itself from now on.");base();hint();listen()};
/* some browsers do not even answer; with the microphone allowed that is no open question to the person */
if(!r.tape&&can){r.onstart=r.onaudiostart=()=>{up=true};setTimeout(async()=>{let p;try{p=await navigator.permissions.query({name:"microphone"})}catch(e){}if(p&&p.state==="granted"&&!up&&!heard&&rec===r&&on)swap()},3e3)}
r.lang=lang;r.interimResults=true;r.continuous=!/Android/i.test(navigator.userAgent);
r.onresult=e=>{if(rec!==r)return;heard=true;mute=0;let s="";for(let i=0;i<e.results.length;i++)s+=" "+e.results[i][0].transcript;said=s;if(!put(s))end("The field is full.")};
r.onerror=e=>{err=e.error};r.ontime=n=>{if(rec===r&&on)clock.innerHTML=(n/60|0)+":"+String(n%60).padStart(2,"0")+"<i> / "+(MAX/60)+":00</i>"};r.onfull=()=>{if(rec===r&&on)api.stop()};
/* browsers stop after a pause or a minute: go on until the person stops, but not for ever in silence */
r.onend=()=>{if(rec!==r)return;if(!r.tape&&can&&SWAP.test(err))return swap();
if(err)console.warn("Dictation:",err.text||err);if(err&&err.text)return end(err.text);if(ERR[err])return end(ERR[err]);if(!on){end();t.focus();return}if(!heard&&++mute>2)return end("I did not hear anything. Is the right microphone switched on?");base();setTimeout(()=>{if(on&&rec===r)listen()},err?400:80)};
try{r.start()}catch(e){end("Dictation could not start. Try again.")}},
start=()=>{if(now)now.stop();now=api;on=true;mute=0;base();b.classList.add("on");say(true);line("Listening…");hint();t.focus({preventScroll:true});listen()},
api={stop(drop){if(!rec)return;if(drop){end();return}on=false;b.classList.remove("on");say(false);const r=rec;line(r.tape?"Writing it down…":"Finishing…");try{r.stop()}catch(e){}setTimeout(()=>{if(rec===r)end(r.tape?"That took too long. Please try again.":"")},r.tape?7e4:2500)},
hold(){if(!rec||!rec.tape)return false;if(on)api.stop();return true}};
b.addEventListener("click",()=>on?api.stop():rec?end():start());
sel.addEventListener("change",()=>{lang=sel.value;ls.set(K,lang);if(rec&&rec.tape)rec.lang=lang;else if(rec){const r=rec;r.onresult=r.onend=r.onerror=null;try{r.abort()}catch(e){}base();setTimeout(()=>{if(on)listen()},200)}else start()});
/* typing by hand ends it: two writers in one field get in each other's way (a recording goes on, its words come later, at the cursor) */
t.addEventListener("input",()=>{if(!mine&&rec){if(rec.tape)base();else end()}});d.addEventListener("visibilitychange",()=>{if(d.hidden)api.stop()});
return api}})();
