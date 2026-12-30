// @author Florent HAZARD <f.hazard@sowapps.com>
'use strict';

(() => {
    const panel = document.querySelector('#reception');
    if (!panel) return;
    const sheet = document.querySelector('#sessionDetails');
    const scopes = {contact:t.receptionContact,device:t.receptionDevice,server:t.receptionServer};
    const types = {text:t.receptionText,code:t.receptionCode,image:t.image,form_file:t.receptionForm};
    const modes = {auto:t.receptionAuto,inline:t.receptionInline,file:t.receptionFile,
        reference:t.receptionReference,refuse:t.receptionRefuse};

    function make(tag, text = '') {
        const node = document.createElement(tag);
        node.textContent = text;
        if (tag === 'button') node.type = 'button';
        return node;
    }
    function select(choices) {
        const control = make('select');
        for (const [value,name] of Object.entries(choices)) control.add(new Option(name,value));
        return control;
    }
    function label(field,id,text) {
        const caption = make('label',text);
        caption.htmlFor = field.id = 'reception-'+id;
        return caption;
    }

    // Display the selected level, excluding any narrower overrides. Resolve a
    // missing code field only after checking every applicable code source.
    function resolve(data, target, draft, type, suffix) {
        const order = Object.keys(scopes);
        const sources = order.slice(order.indexOf(target));
        for (const kind of type==='code' ? ['code','text'] : [type]) {
            const key = kind+suffix;
            const prefix = kind===type ? '' : types[kind]+' · ';
            for (const source of sources) {
                const settings = source===target ? draft : data.levels[source].settings;
                if (Object.hasOwn(settings,key)) return [settings[key],prefix+scopes[source]];
            }
            if (Object.hasOwn(data.defaults,key)) return [data.defaults[key],prefix+'SoHub'];
        }
        throw new Error('Missing reception default');
    }

    const level = select(scopes), kind = select(types);
    const editor = make('div'), fields = make('div'), actions = make('div');
    fields.className = 'receptionFields';
    actions.className = 'receptionActions';
    const discard = make('button',t.cancel), save = make('button',t.receptionSave);
    save.className = 'receptionSave';
    const result = make('div'), reload = make('button',t.receptionReload);
    result.setAttribute('role','status');
    reload.hidden = editor.hidden = true;
    if (sheet) editor.append(label(level,'level',t.receptionLevel),level);
    else editor.append(make('strong',scopes.server));
    actions.append(discard,save);
    editor.append(label(kind,'kind',t.receptionKind),kind,fields,make('small',t.receptionHelp),actions);
    panel.append(editor,result,reload);

    let data, draft, contact, visit = 0, retry, reading, busy = false, dirty = false;
    const selected = () => data.levels[level.value];
    const current = () => sheet ? sheet.open && !blocked && active?.point.id===contact : !stopped;
    const controls = [];
    function update(message = '') {
        const {editable,settings} = selected();
        const locked = !editable || busy || !reload.hidden;
        const invalid = controls.some(({field})=>!field.validity.valid);
        dirty = invalid || [...new Set([...Object.keys(draft),...Object.keys(settings)])]
            .some(key=>draft[key]!==settings[key]);
        for (const {field,reset,origin,suffix} of controls) {
            const own = Object.hasOwn(draft,kind.value+suffix);
            const [,source] = resolve(data,level.value,draft,kind.value,suffix);
            origin.textContent = own ? source : t.receptionInherited+' · '+source;
            field.disabled = locked;
            reset.disabled = locked || !own;
        }
        level.disabled = kind.disabled = dirty || busy || !reload.hidden;
        save.disabled = locked || !dirty || invalid;
        discard.disabled = locked || !dirty;
        actions.hidden = !editable || !reload.hidden;
        result.textContent = message || (!editable ? t.readOnly : invalid
            ? t.receptionInvalid.replace('{max}',data.maximum) : dirty ? t.receptionPending : '');
    }

    function show(message = '') {
        draft = {...selected().settings};
        for (const {field,suffix} of controls) {
            if (suffix==='_limit') field.max = data.maximum;
            field.value = resolve(data,level.value,draft,kind.value,suffix)[0];
        }
        update(message);
        editor.hidden = false;
    }
    for (const [suffix,title] of [['_limit',t.receptionLimit],['',t.receptionSmall],['_large',t.receptionLarge]]) {
        const field = suffix==='_limit' ? make('input') : select(modes);
        if (suffix==='_limit') {
            field.type='number';
            field.min='0';
            field.required=true;
            field.inputMode='numeric';
        }
        const row = make('div'), origin = make('small'), reset = make('button',t.receptionInherit);
        fields.append(label(field,suffix || 'small',title),row,origin);
        reset.setAttribute('aria-label',t.receptionInherit+' · '+title);
        origin.id = field.id+'-origin';
        field.setAttribute('aria-describedby',origin.id);
        row.append(field,reset);
        controls.push({field,suffix,origin,reset});
        field.oninput = () => {
            draft[kind.value+suffix] = suffix==='_limit' ? field.valueAsNumber : field.value;
            update();
        };
        reset.onclick = () => {
            delete draft[kind.value+suffix];
            field.value = resolve(data,level.value,draft,kind.value,suffix)[0];
            update();
            field.focus();
        };
    }
    level.onchange = kind.onchange = discard.onclick = () => show();

    function clear() {
        ++visit;
        clearTimeout(retry);
        reading?.abort();
        reading = null;
        data = draft = null;
        busy = dirty = false;
        editor.hidden = reload.hidden = true;
        result.textContent = '';
    }
    async function exchange(change,delay = 1500) {
        if (busy || !current() || !panel.open) return;
        const request = ++visit;
        const controller = new AbortController();
        if (!change) reading = controller;
        const timeout = setTimeout(()=>controller.abort(),8000);
        busy = true;
        if (change) update(t.receptionSaving);
        else if (delay===1500) result.textContent = t.settingsLoading;
        const path = '/app/reception'+(contact ? '?contact_point_id='+encodeURIComponent(contact) : '');
        try {
            const response = await fetch(path,{
                method:change?'POST':'GET',body:change && JSON.stringify(change),
                headers:{'X-SoHub-View':scope,...(change?{'Content-Type':'application/json'}:{})},
                signal:controller.signal,redirect:'error',cache:'no-store'
            });
            if (!response.ok) throw Object.assign(new Error(),{status:response.status});
            const view = await response.json();
            if (visit!==request || !current()) return;
            data = view;
            busy = false;
            show(change ? t.receptionSaved : '');
        } catch (error) {
            if (visit!==request || !current()) return;
            busy = false;
            if ([401,403,404].includes(error.status)) {
                clear();
                result.textContent = t.receptionDenied;
            } else if (change) {
                // A missing response may follow a successful write. Only read again.
                reload.hidden = false;
                update(error.status===409 ? t.receptionConflict : t.receptionUnknown);
            } else {
                const seconds = (delay/1000).toLocaleString(document.documentElement.lang);
                result.textContent = t.receptionFailed.replace('{seconds}',seconds);
                retry = setTimeout(()=>exchange(undefined,Math.min(delay*2,30000)),delay);
            }
        } finally {
            clearTimeout(timeout);
            if (reading===controller) reading = null;
        }
    }

    save.onclick = () => {
        if (!save.disabled && selected().editable) {
            void exchange({scope:level.value,expected_revision:selected().revision,settings:draft});
        }
    };
    reload.onclick = () => {
        clear();
        void exchange();
    };
    panel.ontoggle = () => {
        if (!panel.open) {
            // Cancel reads and retries. A pending save owns its draft until the response.
            if (!dirty) clear();
            return;
        }
        if (!dirty && !busy) {
            clear();
            void exchange();
        }
    };
    if (sheet) {
        document.querySelector('#details').addEventListener('click',()=>{
            clear();
            panel.open = false;
            const point = active?.point;
            panel.hidden = !point || !canWrite(point) || !point.session_until;
            contact = point?.id;
            level.value = 'contact';
            kind.value = 'text';
        });
        sheet.addEventListener('close',()=>{ if (!sheet.open) clear(); });
    } else level.value = 'server';
    document.addEventListener('sohub-ended',()=>{clear();panel.hidden=true;});
    document.addEventListener('sohub-before-update',event=>{
        if (busy || dirty) event.preventDefault();
    });
})();
