// @author Florent HAZARD <f.hazard@sowapps.com>
'use strict';

// Chrome advertises image input to Android keyboards for a rich editing host.
// Keep the draft itself plain text. All pictures go through the same file intake.
function bindDraftKeyboard(source,attach,refuse) {
    if (!source) return;
    const android = navigator.userAgentData?.platform === 'Android' || /Android/i.test(navigator.userAgent);
    const field = android ? document.createElement('div') : source;
    function transfer(event,data) {
        const files = Array.from(data?.files || []);
        if (!files.length && !android) return;
        event.preventDefault();
        if (field.readOnly || field.disabled) return;
        if (files.length) return attach(files);
        const plain = data?.getData('text/plain');
        if (plain) insert(plain);
    }
    field.addEventListener('paste',event=>transfer(event,event.clipboardData));
    if (!android) return;

    field.id = source.id;
    field.setAttribute('role','textbox');
    field.setAttribute('aria-multiline','true');
    field.setAttribute('aria-label',source.getAttribute('aria-label'));
    field.contentEditable = 'true';
    // Keep focus while the saved draft loads with editing locked.
    field.tabIndex = 0;
    field.form = source.form;
    field.maxLength = source.maxLength;
    source.replaceWith(field);

    // Keep textarea offsets (UTF-16), including for dictation while the editor
    // is folded. A final break lets Chrome place the caret on an empty last line.
    let value = '', place = [0,0];
    function select(start,end) {
        end = Math.min(end,value.length);
        place = [Math.min(start,end),end];
        if (document.activeElement !== field) return;
        field.normalize();
        const node = field.firstChild?.nodeType === Node.TEXT_NODE ? field.firstChild : field;
        getSelection().setBaseAndExtent(node,place[0],node,place[1]);
    }
    function remember() {
        if (document.activeElement !== field) return place;
        const selection = getSelection();
        if (!selection?.rangeCount || !field.contains(selection.anchorNode) || !field.contains(selection.focusNode)) return place;
        const range = selection.getRangeAt(0);
        if (range.startContainer === field.firstChild && range.endContainer === field.firstChild
            && field.firstChild?.nodeType === Node.TEXT_NODE) return place = [range.startOffset,range.endOffset];
        const prefix = document.createRange();
        prefix.selectNodeContents(field);
        prefix.setEnd(range.startContainer,range.startOffset);
        const start = prefix.toString().length;
        return place = [start,start+range.toString().length];
    }
    document.addEventListener('selectionchange',remember);
    field.addEventListener('focus',()=>select(...place));
    function render(text,start=text.length,end=start) {
        value = text;
        field.textContent = text;
        if (text.endsWith('\n')) field.append(document.createElement('br'));
        select(start,end);
    }
    Object.defineProperties(field,{
        value:{get:()=>value,set:text=>render(text)},
        selectionStart:{get:()=>remember()[0]},
        selectionEnd:{get:()=>remember()[1]},
        setSelectionRange:{value:select},
        placeholder:{get:()=>field.ariaPlaceholder,set:text=>{field.ariaPlaceholder=text;}},
        required:{get:()=>field.ariaRequired==='true',set:required=>{field.ariaRequired=String(required);}},
        readOnly:{get:()=>field.contentEditable==='false',set:locked=>{
            if (field.readOnly===locked) return;
            field.contentEditable = String(!locked);
            field.ariaReadOnly = String(locked);
        }}
    });
    field.placeholder = source.placeholder;
    field.required = source.required;
    field.value = source.value;

    function insert(text) {
        const [from,to] = remember();
        const room = field.maxLength-value.length+to-from;
        const added = text.replace(/\r\n?/g,'\n').slice(0,Math.max(0,room)).replace(/[\uD800-\uDBFF]$/,'');
        if (!added) return;
        render(value.slice(0,from)+added+value.slice(to),from+added.length);
        field.dispatchEvent(new Event('input',{bubbles:true}));
    }
    field.addEventListener('drop',event=>transfer(event,event.dataTransfer));
    field.addEventListener('beforeinput',event=>{
        if (!event.cancelable || event.isComposing) return;
        if (field.readOnly || event.inputType.startsWith('format')) return event.preventDefault();
        if (event.dataTransfer?.files.length || /^insertFrom(Paste|Drop)/.test(event.inputType)) {
            return transfer(event,event.dataTransfer);
        }
        // Use the browser's native text and composition handling. Keep line
        // breaks as text rather than allowing Chrome to create paragraph nodes.
        if (['insertParagraph','insertLineBreak'].includes(event.inputType)) {
            event.preventDefault();
            return insert('\n');
        }
        if (event.data && (event.data.includes('\n') || value.length+event.data.length > field.maxLength)) {
            event.preventDefault();
            insert(event.data);
        }
    });

    // Some keyboard commits insert an image directly, with no paste or
    // cancelable beforeinput. Restore even replaced text before notifying
    // draft observers. Never fetch an address supplied by the keyboard.
    function picture(src) {
        const header = /^data:(image\/(?:png|jpeg|webp));base64,/i.exec(src);
        if (!header || src.length > 11200000) return refuse();
        let bytes;
        try {
            const binary = atob(src.slice(header[0].length));
            bytes = new Uint8Array(binary.length);
            for (let i=0;i<bytes.length;i++) bytes[i] = binary.charCodeAt(i);
        } catch { return refuse(); }
        attach([new Blob([bytes],{type:header[1]})]);
    }
    field.addEventListener('input',event=>{
        const image = field.querySelector('img'), files = event.dataTransfer?.files;
        if (files?.length || field.readOnly || field.querySelector(':not(br)')) {
            event.stopImmediatePropagation();
            render(value,...place);
            if (field.readOnly) return;
            if (files?.length) attach(Array.from(files));
            else if (image) picture(image.getAttribute('src') || '');
            return;
        }
        const text = field.textContent;
        if (text.length > field.maxLength) {
            event.stopImmediatePropagation();
            render(value,...place);
            return;
        }
        value = text;
        if (!value && field.firstChild) render('');
        remember();
    });
}
