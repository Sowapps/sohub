// @author Florent HAZARD <f.hazard@sowapps.com>
'use strict';

// The sign-in ended: the last list must not stay on this device.
try { localStorage.removeItem('sohub.list.v1'); } catch { /* Nothing was kept. */ }
try { sessionStorage.removeItem('sohub.devices.v1'); } catch { /* Nothing was kept. */ }
// Drop the association synchronously before redirect. The worker also
// validates a live session on every new share, even if cleanup is interrupted.
try { localStorage.removeItem('sohub.share.owner'); } catch { /* No local storage. */ }
if (navigator.locks && window.caches) void navigator.locks.request('sohub-share',async()=>{
    await caches.delete('sohub-share-view');
    await caches.delete('sohub-share');
}).catch(()=>{});
location.replace(document.body.dataset.return);
