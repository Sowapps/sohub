// @author Florent HAZARD <f.hazard@sowapps.com>
'use strict';

// Called only by tests/speech-model.py --live. Use the actual editor loop and
// clock. Substitute the microphone and the local HTTP hop, never the decoder.
const {chromium}=require(process.env.PW);
const assert=require('node:assert/strict');
const input=require('node:readline').createInterface({input:process.stdin})[Symbol.asyncIterator]();
const output=data=>process.stdout.write(data+'\n');

(async()=>{
    const audio=(await input.next()).value;
    const browser=await chromium.launch();
    try {
        for(const seconds of [30,90]){
            const page=await browser.newPage();
            const errors=[];
            page.on('pageerror',err=>errors.push(err.message));
            await page.setContent('<section id="conversation"><button id="dictate" hidden></button><textarea id="draft"></textarea></section>');
            await page.exposeFunction('recognize',async sound=>{
                output(sound);
                return JSON.parse((await input.next()).value);
            });
            await page.evaluate(()=>{
                Object.assign(window,{blocked:false,active:{},dictation:null,t:{},scope:'fixture',
                    recovery:{pending:()=>false},canWrite:()=>true,controls:()=>{},phone:{chosen:()=>false},
                    touch:{say:()=>{}},speechSignal:()=>undefined,calls:[]});
                Object.defineProperty(navigator,'mediaDevices',{value:{
                    getUserMedia:async()=>({getTracks:()=>[]})
                }});
                const node={connect:()=>node,gain:{}};
                window.AudioContext=class {
                    constructor(){this.audioWorklet={addModule:async()=>{}};}
                    createGain(){return node;}
                    createMediaStreamSource(){return node;}
                    async resume(){}
                    async close(){}
                };
                window.AudioWorkletNode=class {
                    constructor(){window.source=this.port={};}
                    connect(){return node;}
                };
                window.fetch=async (url,options)=>{
                    if(url!=='/app/dictation')throw Error('Unexpected request');
                    if(!options.body)return new Response(null,{status:204,headers:{'X-SoHub-Live':'1'}});
                    const bytes=new Uint8Array(options.body.buffer,options.body.byteOffset,options.body.byteLength);
                    calls.push(bytes.length/32000);
                    let raw='';
                    for(let at=0;at<bytes.length;at+=16384)raw+=String.fromCharCode(...bytes.subarray(at,at+16384));
                    return Response.json({text:await recognize(btoa(raw))});
                };
            });
            await page.addScriptTag({path:require('node:path').resolve(__dirname,'../web/voice-field.js')});
            await page.addScriptTag({path:require('node:path').resolve(__dirname,'../web/dictation.js')});
            await page.locator('#dictate').click();
            await page.waitForFunction(()=>window.source?.onmessage);
            const result=await page.evaluate(async ({seconds,audio})=>{
                const clip=new Int16Array(Uint8Array.from(atob(audio),c=>c.charCodeAt(0)).buffer);
                const button=document.querySelector('#dictate'),draft=document.querySelector('#draft');
                const start=performance.now();
                const wait=ms=>new Promise(resolve=>setTimeout(resolve,ms));
                for(let offset=0;offset<seconds*16000;offset+=1024){
                    const data=Float32Array.from({length:Math.min(1024,seconds*16000-offset)},(_,i)=>clip[(i+offset)%clip.length]/32767);
                    await wait(Math.max(0,start+(offset+data.length)/16-performance.now()));
                    source.onmessage({data});
                }
                const stop=performance.now(),before=draft.value,stopCalls=calls.length;
                button.click();
                // The microphone is still active during the last syllable margin.
                for(let i=0;i<5;i++){
                    await wait(60);
                    source.onmessage({data:new Float32Array(960)});
                }
                while(button.dataset.state!=='idle'){
                    if(performance.now()-stop>45000) throw Error('Did not settle');
                    await wait(10);
                }
                return {seconds,calls:calls.length,afterStop:calls.length-stopCalls,decoded:Math.round(calls.reduce((a,b)=>a+b,0)),
                    stopMs:Math.round(performance.now()-stop),unchanged:before===draft.value,text:draft.value};
            },{seconds,audio});
            assert.deepEqual(errors,[]);
            assert.ok(result.text.length && !result.text.includes('[…]'));
            output(JSON.stringify(result));
            await page.close();
        }
    } finally {await browser.close();}
})().catch(err=>{console.error(err);process.exitCode=1;}).finally(()=>process.stdin.destroy());
