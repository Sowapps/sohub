// @author Florent HAZARD <f.hazard@sowapps.com>
'use strict';

// The sign-in ended: the last list must not stay on this device.
try { localStorage.removeItem('sohub.list.v1'); } catch { /* Nothing was kept. */ }
try { sessionStorage.removeItem('sohub.devices.v1'); } catch { /* Nothing was kept. */ }
location.replace(document.body.dataset.return);
