// @author Florent HAZARD <f.hazard@sowapps.com>
'use strict';

window.SoHubFilePicker = (() => {
    const types = ['image/jpeg','image/webp','image/png','text/plain','application/pdf'];
    const digest = async blob => Array.from(new Uint8Array(await crypto.subtle.digest('SHA-256',await blob.arrayBuffer())),
        b=>b.toString(16).padStart(2,'0')).join('');
    const media = file => /\.(txt|log)$/i.test(file.name) ? 'text/plain' : file.type;
    const url = id => '/app/form-files/'+id;
    const headers = () => ({'X-SoHub-View':document.body.dataset.scope});
    async function request(record, options = {}) {
        const response=await fetch(url(record.id),{cache:'no-store',redirect:'error',headers:headers(),
            signal:AbortSignal.any([record.controller.signal,AbortSignal.timeout(20000)]),...options});
        if (!response.ok) throw response.status;
        return response;
    }

    function mount(host,{field,value,disabled,chat,onChange}) {
        const records=[];
        const max = Number(field.max || 4);
        const choose = element('label',t.formFileChoose,'formChoose');
        const input = document.createElement('input');
        input.type='file';
        input.multiple=max>1;
        input.accept=[...types,'.log','.txt'].join(',');
        choose.append(input);
        const hint=element('small',t.formFileRules);
        const list=element('div','','formFiles');
        const error=element('small','','questionError');
        error.setAttribute('role','alert');
        host.append(choose,hint,error,list);
        let gone=false;
        const complete = r => r.state==='ready';
        const active = r => !gone && !r.controller.signal.aborted;
        function controls() {
            input.disabled=disabled || records.length>=max;
            for (const b of list.querySelectorAll('button')) b.disabled=disabled;
        }
        function change() {
            controls();
            if (!gone) onChange(records.filter(r=>!r.local || complete(r)).map(r=>r.id));
        }
        function release(r) {
            r.controller.abort();
            if (r.preview) URL.revokeObjectURL(r.preview);
        }
        function remove(r) {
            if (gone || disabled) return;
            release(r);
            records.splice(records.indexOf(r),1);
            r.row.remove();
            error.textContent='';
            // Dropping a restored item must not invalidate another screen's saved copy.
            if (r.local) fetch(url(r.id), {method:'DELETE',cache:'no-store',redirect:'error',headers:headers()}).catch(()=>{});
            change();
        }
        async function preview(r) {
            const file=r.file;
            if (media(file)==='text/plain') {
                const sample=await file.slice(0,320).text();
                if (active(r)) r.sample.append(element('pre',sample));
            } else if (media(file).startsWith('image/')) {
                const img=document.createElement('img');
                img.alt=file.name;
                img.src=r.preview=URL.createObjectURL(file);
                r.sample.append(img);
            } else {
                // Use the device viewer on demand. No third-party preview service or embedded document.
                r.sample.textContent='PDF · '+Math.ceil(file.size/1024)+' KiB';
                if (await file.slice(0,5).text() !== '%PDF-' || !active(r)) return;
                const open = element('a', t.formPreviewPdf + ' ↗');
                open.href = r.preview = URL.createObjectURL(file.slice(0,file.size,'application/pdf'));
                open.target = '_blank';
                open.rel = 'noopener noreferrer';
                r.sample.append(open);
            }
        }
        async function recover(r) {
            const response=await request(r);
            const media=response.headers.get('X-SoHub-Media');
            const name=decodeURIComponent(response.headers.get('X-SoHub-Name'));
            const blob=await response.blob();
            if (!types.includes(media) || await digest(blob)!==response.headers.get('X-SoHub-Digest')) throw new Error();
            r.file=new File([blob],name,{type:media});
        }
        async function upload(r) {
            const file=r.file;
            r.hash ??= await digest(file);
            while (active(r) && r.offset<file.size) {
                const response=await request(r,{method:'POST',body:file.slice(r.offset,r.offset+1048576),
                    headers:{...headers(),'Content-Type':'application/octet-stream','X-SoHub-Target':chat.point.id,
                        'X-SoHub-Name':encodeURIComponent(file.name),'X-SoHub-Media':media(file),
                        'X-SoHub-Size':String(file.size),'X-SoHub-Digest':r.hash,'X-SoHub-Offset':String(r.offset)}});
                const {offset}=await response.json();
                if (!Number.isInteger(offset) || offset<=r.offset || offset>file.size) throw new Error();
                r.offset=offset;
                r.progress.value=offset/file.size;
            }
        }
        async function transfer(r) {
            r.state='working';
            r.retry.hidden=true;
            r.progress.hidden=false;
            r.status.textContent='';
            try {
                if (r.local) await upload(r);
                else await recover(r);
                if (!active(r)) return;
                r.name.textContent=r.file.name;
                await preview(r);
                r.state='ready';
            } catch {
                if (!active(r)) return;
                r.state='failed';
                r.status.textContent=r.local ? t.formFileFailed : t.formFileRead;
                r.retry.hidden=false;
            }
            r.progress.hidden=true;
            if (r.local && active(r)) change();
        }
        function add(id,file) {
            const row=element('div','','formFileRow');
            const name=element('span',file?.name||'…');
            const progress=document.createElement('progress');
            progress.max=1;
            const status=element('small','');
            status.setAttribute('role','status');
            const retry=element('button',t.formFileAgain);
            const drop=element('button',t.formFileRemove);
            retry.type=drop.type='button';
            const sample=element('div','','formSample');
            const r={row,name,progress,status,retry,sample,id,file,local:!!file,offset:0,controller:new AbortController()};
            retry.onclick=()=>transfer(r);
            drop.onclick=()=>remove(r);
            records.push(r);
            row.append(name,progress,status,sample,retry,drop);
            list.append(row);
            controls();
            transfer(r);
        }
        input.onchange=()=>{
            error.textContent='';
            for (const file of input.files) {
                if (records.length>=max || !types.includes(media(file)) || !file.size || file.size>8388608) {
                    error.textContent=t.formFileLimit;
                    continue;
                }
                add(crypto.randomUUID(),file);
            }
            input.value='';
        };
        value.forEach(id=>add(id,null));
        controls();
        return {
            pending:()=>records.some(r=>r.state==='working'),
            validate:()=>records.every(complete),
            labels:()=>records.map(r=>r.name.textContent),
            setDisabled(flag){disabled=flag; controls();},
            destroy(){gone=true; records.forEach(release);}
        };
    }
    return {mount};
})();
