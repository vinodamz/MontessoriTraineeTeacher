const fs = require('fs');
const vm = require('vm');
const assert = require('node:assert/strict');
// Run the real autosave closure with controllable network responses.
// The optional path allows verifying this regression against an older source.
const path = require('node:path');
const source = fs.readFileSync(process.argv[2] || path.join(__dirname, '../assets/js/materials-daily.js'), 'utf8').replace(/\}\)\(\);\s*$/, 'globalThis.saveMaterialForTest = saveRow; })();');
const requests = [];
const drafts = new Map();
const form = {querySelector: () => ({value:'test-csrf'}), querySelectorAll: () => [], addEventListener: () => {}};
const context = {window:{fetch:true, addEventListener(){}}, document:{getElementById:id=>id==='bulkForm'?form:null, addEventListener(){}}, localStorage:{getItem:k=>drafts.get(k)||null,setItem:(k,v)=>drafts.set(k,v),removeItem:k=>drafts.delete(k)}, FormData, console, setTimeout, clearTimeout, Promise, fetch:(_,options)=>new Promise(resolve=>requests.push({code:options.body.get('condition_code'),resolve}))};
vm.createContext(context); vm.runInContext(source, context);
const controls={'.mm-cond':{value:'good'},'.mm-note':{value:''},'.mm-status':{},'.mm-upmsg':{}};
const row={dataset:{id:'42',saved:'',lastSaved:'{"c":"","t":""}'},querySelector:s=>controls[s]};
async function main(){
 const first=context.saveMaterialForTest(row);
 controls['.mm-cond'].value='broken';
 const second=context.saveMaterialForTest(row);
 assert.equal(requests.length,1,'A second request must wait for the first response');
 requests[0].resolve({json:async()=>({ok:true,label:'Good',tone:'ok',by:'QA',at:'now'})});
 await first; await new Promise(setImmediate);
 assert.equal(requests.length,2);
 assert.equal(row.dataset.saved,'good','Only the acknowledged condition is confirmed');
 assert.equal(requests[1].code,'broken');
 requests[1].resolve({json:async()=>({ok:true,label:'Broken / parts missing',tone:'bad',by:'QA',at:'now'})});
 await second;
 assert.equal(row.dataset.saved,'broken');
 assert.equal(row.dataset.lastSaved,JSON.stringify({c:'broken',t:''}));
 console.log('PASS delayed rapid condition changes: serialized writes, accurate acknowledgement, latest choice retained');
}
main().catch(error=>{console.error(error.message);process.exitCode=1;});
