/* Notices & guides form: the editor text goes into the form, the people list shows for "Chosen people" */
(()=>{"use strict";const d=document,f=d.querySelector("[data-nc-form]");if(!f)return;
const box=f.querySelector("[data-nc-people]"),aud=()=>{const v=f.querySelector("[data-nc-aud]:checked");box.hidden=!v||v.value!=="people"};
f.addEventListener("change",e=>{if(e.target.matches("[data-nc-aud]"))aud()});aud();
f.addEventListener("submit",()=>{f.elements.body.value=f.rte.isEmpty()?"":f.rte.get()});
f.addEventListener("rte:save",()=>f.requestSubmit())})();
