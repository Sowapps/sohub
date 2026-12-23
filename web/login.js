// @author Florent HAZARD <f.hazard@sowapps.com>
'use strict';

for (const button of document.querySelectorAll('button[data-progress]')) {
    const label = button.textContent;
    button.form.addEventListener('submit', event => {
        if (button.hasAttribute('aria-busy')) {
            event.preventDefault();
            return;
        }
        if (event.defaultPrevented || (event.submitter && event.submitter !== button)) return;
        // The native submission still needs the name and value of this button.
        button.setAttribute('aria-busy','true');
        button.setAttribute('aria-disabled','true');
        button.textContent = button.dataset.progress;
    });
    window.addEventListener('pageshow', () => {
        button.textContent = label;
        button.removeAttribute('aria-busy');
        button.removeAttribute('aria-disabled');
    });
}
