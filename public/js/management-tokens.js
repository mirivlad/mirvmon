'use strict';

document.addEventListener('DOMContentLoaded', () => {
    const modal = document.querySelector('[data-management-auto-open]');
    const secret = document.getElementById('issued-token');
    if (modal && window.bootstrap) {
        window.bootstrap.Modal.getOrCreateInstance(modal).show();
    }
    const credentialModal = document.getElementById('management-credential-modal');
    if (credentialModal) {
        credentialModal.addEventListener('hidden.bs.modal', () => {
            if (secret) {
                secret.value = '';
                secret.removeAttribute('value');
            }
            window.location.replace('/admin/api-tokens');
        });
    }
    document.querySelectorAll('[data-management-copy]').forEach((button) => {
        button.addEventListener('click', async () => {
            const field = document.getElementById(button.dataset.managementCopy);
            if (!field) return;
            field.select();
            try {
                await navigator.clipboard.writeText(field.value);
            } catch {
                document.execCommand('copy');
            }
        });
    });
    const all = document.getElementById('management-select-all');
    const scopes = Array.from(document.querySelectorAll('input[name="scopes[]"]'));
    if (all) {
        const sync = () => {
            all.checked = scopes.every((scope) => scope.checked);
            all.indeterminate = !all.checked && scopes.some((scope) => scope.checked);
        };
        all.addEventListener('change', () => {
            scopes.forEach((scope) => { scope.checked = all.checked; });
            sync();
        });
        scopes.forEach((scope) => scope.addEventListener('change', sync));
        sync();
    }
});
