// @author Florent HAZARD <f.hazard@sowapps.com>
'use strict';
document.querySelector('[name=code]').value = location.hash.slice(1);
history.replaceState(null, '', location.pathname);
