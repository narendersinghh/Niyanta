/* Dictation for Goraiya: N.dictate(textarea,box) puts a microphone button behind the textarea and a line below box while it listens; the words appear at the cursor and can be edited before sending.
   The browser does the listening (Chrome, Edge, Safari); where it cannot, there is no button. Returns {stop(drop)}: drop = forget what is still being recognised. */
(()=>{"use strict";const d=document,N=window.Niyanta,R=window.SpeechRecognition||window.webkitSpeechRecognition;if(!N)return;if(!R||!window.isSecureContext){N.dictate=()=>null;return}
const sprite=(d.querySelector('meta[name="icons"]')||{}).content||"",ic=n=>'<svg class="ic sm" aria-hidden="true"><use href="'+sprite+"#"+n+'"/></svg>',
ls={get(k){try{return localStorage.getItem(k)}catch(e){return null}},set(k,v){try{localStorage.setItem(k,v)}catch(e){}}},K="ny-say-lang",LANG={"en-IN":"English (India)","hi-IN":"हिन्दी","mr-IN":"मराठी","en-GB":"English (UK)","en-US":"English (US)"},
own=navigator.language||"en-IN",home=()=>{const z=Intl.DateTimeFormat().resolvedOptions().timeZone;return/^en/i.test(own)&&/Kolkata|Calcutta/.test(z)?"en-IN":/-/.test(own)?own:own==="en"?"en-IN":own},
ERR={"not-allowed":"The microphone is blocked. Allow it for this site in your browser, then try again.","service-not-allowed":"Dictation is switched off in this browser.","audio-capture":"No microphone was found.",network:"Dictation could not reach the speech service of your browser. Check your internet connection.","language-not-supported":"Your browser cannot listen in this language. Pick another one."};
let now=null;
N.dictate=(t,box)=>{const b=d.createElement("button"),bar=d.createElement("div"),say=(on)=>{const l=on?"Stop dictation":"Dictate";b.innerHTML=ic(on?"stop":"mic");b.title=l;b.setAttribute("aria-label",l);b.setAttribute("aria-pressed",on)};
b.type="button";b.className="dc-b";say(false);t.after(b);bar.className="dc-bar";bar.hidden=true;bar.innerHTML='<span class="dc-w" aria-hidden="true"><i></i><i></i><i></i></span><span class="dc-m" role="status"></span><select class="dc-l" aria-label="Language you speak"></select><small class="dc-p"></small>';box.after(bar);
const msg=bar.querySelector(".dc-m"),sel=bar.querySelector("select"),tip=bar.querySelector(".dc-p");let lang=ls.get(K)||home(),rec=null,on=false,head="",tail="",said="",mute=0,mine=false,hide;
if(!LANG[lang])LANG[lang]=(()=>{try{return new Intl.DisplayNames([own],{type:"language"}).of(lang)}catch(e){return lang}})();
Object.entries(LANG).forEach(([v,l])=>sel.add(new Option(l,v,false,v===lang)));
const line=(m,bad)=>{clearTimeout(hide);bar.hidden=!m;bar.classList.toggle("bad",!!bad);msg.textContent=m||"";if(bad)hide=setTimeout(()=>{if(!on)bar.hidden=true},8e3)},
/* write the words between what was there; false when the field is full */
put=s=>{s=s.replace(/\s+/g," ").trim();if(s){if(/\S$/.test(head))s=" "+s;else if(!head.trim())s=s[0].toUpperCase()+s.slice(1);if(/^[^\s.,;:!?)]/.test(tail))s+=" "}
const max=t.maxLength>0?t.maxLength-head.length-tail.length:1/0,ok=s.length<=max;if(!ok)s=s.slice(0,Math.max(0,max));t.value=head+s+tail;const c=head.length+s.length;t.setSelectionRange(c,c);t.scrollTop=t.scrollHeight;mine=true;t.dispatchEvent(new Event("input",{bubbles:true}));mine=false;return ok},
base=()=>{const a=d.activeElement===t||t.selectionEnd?t.selectionEnd:t.value.length;head=t.value.slice(0,a);tail=t.value.slice(a);said=""},
end=(m)=>{const r=rec;on=false;rec=null;if(now===api)now=null;b.classList.remove("on");say(false);if(r){r.onresult=r.onend=r.onerror=null;try{r.abort()}catch(e){}}line(m,!!m)},
listen=()=>{const r=rec=new R();let heard=false,err="";r.lang=lang;r.interimResults=true;r.continuous=!/Android/i.test(navigator.userAgent);
r.onresult=e=>{if(rec!==r)return;heard=true;mute=0;let s="";for(let i=0;i<e.results.length;i++)s+=" "+e.results[i][0].transcript;said=s;if(!put(s))end("The field is full.")};
r.onerror=e=>{err=e.error};
/* browsers stop after a pause or a minute: go on until the person stops, but not for ever in silence */
r.onend=()=>{if(rec!==r)return;if(ERR[err])return end(ERR[err]);if(!on){end();t.focus();return}if(!heard&&++mute>2)return end("I did not hear anything. Is the right microphone switched on?");base();setTimeout(()=>{if(on&&rec===r)listen()},err?400:80)};
try{r.start()}catch(e){end("Dictation could not start. Try again.")}},
start=()=>{if(now)now.stop();now=api;on=true;mute=0;base();b.classList.add("on");say(true);line("Listening…");tip.textContent=ls.get(K+"-ok")?"":"Your browser may send the sound to its maker (Google, Microsoft or Apple) to turn it into text.";ls.set(K+"-ok","1");t.focus({preventScroll:true});listen()},
api={stop(drop){if(!rec)return;if(drop){end();return}on=false;b.classList.remove("on");say(false);line("Finishing…");const r=rec;try{r.stop()}catch(e){}setTimeout(()=>{if(rec===r)end()},2500)}};
b.addEventListener("click",()=>on?api.stop():rec?end():start());
sel.addEventListener("change",()=>{lang=sel.value;ls.set(K,lang);if(rec){const r=rec;r.onresult=r.onend=r.onerror=null;try{r.abort()}catch(e){}base();setTimeout(()=>{if(on)listen()},200)}else start()});
/* typing by hand ends it: two writers in one field get in each other's way */
t.addEventListener("input",()=>{if(!mine&&rec)end()});d.addEventListener("visibilitychange",()=>{if(d.hidden)api.stop()});
return api}})();
