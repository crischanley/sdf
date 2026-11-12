(() => {
    const iconPaths = {
        'fa-home': '<path d="m3 10 9-7 9 7v10a1 1 0 0 1-1 1h-5v-6h-6v6H4a1 1 0 0 1-1-1z"/>',
        'fa-history': '<path d="M3 12a9 9 0 1 0 2.6-6.3L3 8"/><path d="M3 3v5h5"/><path d="M12 7v5l3 2"/>',
        'fa-receipt': '<path d="M5 3h14v18l-3-2-4 2-4-2-3 2z"/><path d="M8 8h8M8 12h8M8 16h4"/>',
        'fa-user-circle': '<circle cx="12" cy="8" r="3.5"/><path d="M5 20a7 7 0 0 1 14 0"/>',
        'fa-caret-down': '<path d="m6 9 6 6 6-6z" fill="currentColor" stroke="none"/>',
        'fa-chevron-down': '<path d="m6 9 6 6 6-6"/>',
        'fa-cog': '<circle cx="12" cy="12" r="3"/><path d="m19.4 15 .1.1 1.2 1-1.5 2.6-1.5-.6a8 8 0 0 1-1.7 1l-.2 1.6h-3l-.3-1.6a8 8 0 0 1-1.7-1l-1.5.6-1.5-2.6 1.2-1a7 7 0 0 1 0-2l-1.2-1 1.5-2.6 1.5.6a8 8 0 0 1 1.7-1l.3-1.6h3l.2 1.6a8 8 0 0 1 1.7 1l1.5-.6 1.5 2.6-1.2 1a7 7 0 0 1 .1 2z"/>',
        'fa-gears': '<circle cx="9" cy="10" r="2.5"/><circle cx="17" cy="16" r="2"/><path d="m9 4 .7 1.4 1.5.5v1.6l-1.5.5L9 9.5l-1.4-.7-1.5.5-1.1-1.1.5-1.5L4.8 5.3l1.6-.5L7 3.3zM17 11l.6 1.1 1.2.4v1.3l-1.2.4-.6 1.1-1.1-.6-1.2.4-.9-.9.4-1.2-.6-1.1 1.3-.4.4-1.2z"/>',
        'fa-sign-out-alt': '<path d="M10 4H5v16h5M14 8l4 4-4 4M8 12h10"/>',
        'fa-right-from-bracket': '<path d="M10 4H5v16h5M14 8l4 4-4 4M8 12h10"/>',
        'fa-search': '<circle cx="10.8" cy="10.8" r="6.8"/><path d="m16 16 5 5"/>',
        'fa-trash': '<path d="M4 7h16M10 11v6M14 11v6M6 7l1 14h10l1-14M9 7V4h6v3"/>',
        'fa-trash-alt': '<path d="M4 7h16M10 11v6M14 11v6M6 7l1 14h10l1-14M9 7V4h6v3"/>',
        'fa-trash-can': '<path d="M4 7h16M10 11v6M14 11v6M6 7l1 14h10l1-14M9 7V4h6v3"/>',
        'fa-edit': '<path d="M12 20h9"/><path d="m16.5 3.5 4 4L9 19l-5 1 1-5z"/>',
        'fa-undo': '<path d="M3 7v5h5"/><path d="M4.5 11a8 8 0 1 1 1.8 6"/>',
        'fa-floppy-disk': '<path d="M4 3h13l3 3v15H4z"/><path d="M8 3v6h8V3M8 21v-8h8v8"/>',
        'fa-save': '<path d="M4 3h13l3 3v15H4z"/><path d="M8 3v6h8V3M8 21v-8h8v8"/>',
        'fa-upload': '<path d="M12 16V4m-5 5 5-5 5 5"/><path d="M4 15v5h16v-5"/>',
        'fa-download': '<path d="M12 4v12m-5-5 5 5 5-5"/><path d="M4 17v4h16v-4"/>',
        'fa-print': '<path d="M7 8V3h10v5M7 17H4V9h16v8h-3"/><path d="M7 14h10v7H7zM17 11h.01"/>',
        'fa-filter': '<path d="M4 5h16l-6 7v6l-4 2v-8z"/>',
        'fa-eye': '<path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7-10-7-10-7z"/><circle cx="12" cy="12" r="3"/>',
        'fa-eye-slash': '<path d="m3 3 18 18M10.6 5.1A10 10 0 0 1 12 5c6.5 0 10 7 10 7a15 15 0 0 1-3 3.8M6.2 6.2C3.5 8 2 12 2 12s3.5 7 10 7a9 9 0 0 0 3-.5"/><path d="M9.9 9.9a3 3 0 0 0 4.2 4.2"/>',
        'fa-sign-in-alt': '<path d="M14 4h5v16h-5M10 8l-4 4 4 4M6 12h11"/>',
        'fa-plus': '<path d="M12 5v14M5 12h14"/>',
        'fa-shield-alt': '<path d="M12 22s8-4 8-11V5l-8-3-8 3v6c0 7 8 11 8 11z"/><path d="m9 12 2 2 4-4"/>',
        'fa-shield-halved': '<path d="M12 22s8-4 8-11V5l-8-3-8 3v6c0 7 8 11 8 11z"/><path d="M12 3v18"/>',
        'fa-file-export': '<path d="M13 3H6v18h12v-8M13 3v5h5"/><path d="M14 14h7m-3-3 3 3-3 3"/>',
        'fa-money-bill': '<rect x="2" y="5" width="20" height="14" rx="2"/><circle cx="12" cy="12" r="3"/><path d="M5 8h1m12 8h1"/>',
        'fa-money-check-dollar': '<rect x="2" y="5" width="20" height="14" rx="2"/><path d="M6 9h4m-4 3h3m8 2a2 2 0 1 0 0-4 2 2 0 0 0 0 4z"/>',
        'fa-archive': '<path d="M3 4h18v4H3zM5 8v12h14V8M10 12h4"/>',
        'fa-copy': '<rect x="8" y="8" width="12" height="13" rx="1"/><path d="M16 8V4H4v13h4"/>',
        'fa-eraser': '<path d="m7 4 13 13-5 5H7L3 18zM12 9l-8 8"/>',
        'fa-check': '<path d="m5 12 4 4L19 6"/>',
        'fa-times': '<path d="m6 6 12 12M18 6 6 18"/>',
        'fa-paper-plane': '<path d="m22 2-7 20-4-9-9-4z"/><path d="M22 2 11 13"/>',
        'fa-arrow-up': '<path d="M12 19V5m-7 7 7-7 7 7"/>',
        'fa-arrow-left': '<path d="M19 12H5m7 7-7-7 7-7"/>',
        'fa-arrow-right': '<path d="M5 12h14m-7-7 7 7-7 7"/>',
        'fa-info-circle': '<circle cx="12" cy="12" r="10"/><path d="M12 11v6m0-10h.01"/>',
        'fa-phone': '<path d="M22 16.9v3a2 2 0 0 1-2.2 2 19.8 19.8 0 0 1-8.6-3.1 19.4 19.4 0 0 1-6-6A19.8 19.8 0 0 1 2.1 4.2 2 2 0 0 1 4.1 2h3a2 2 0 0 1 2 1.7l.5 3a2 2 0 0 1-.6 1.8L7.7 9.8a16 16 0 0 0 6 6l1.3-1.3a2 2 0 0 1 1.8-.6l3 .5a2 2 0 0 1 2.2 2.5z"/>',
        'fa-chart-bar': '<path d="M3 3v18h18M7 14h3v4H7zM12 9h3v9h-3zM17 5h3v13h-3z"/>',
        'fa-clock': '<circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/>',
        'fa-address-card': '<rect x="2" y="4" width="20" height="16" rx="2"/><circle cx="8" cy="11" r="2"/><path d="M4.5 17a4 4 0 0 1 7 0M14 9h5m-5 4h5"/>',
        'fa-book': '<path d="M4 4h13a3 3 0 0 1 3 3v13H7a3 3 0 0 1-3-3z"/><path d="M4 17a3 3 0 0 1 3-3h13M8 8h8"/>',
        'fa-ellipsis': '<circle cx="5" cy="12" r="1" fill="currentColor"/><circle cx="12" cy="12" r="1" fill="currentColor"/><circle cx="19" cy="12" r="1" fill="currentColor"/>',
        'fa-exclamation-circle': '<circle cx="12" cy="12" r="10"/><path d="M12 7v6m0 4h.01"/>',
        'fa-exclamation-triangle': '<path d="m10.3 3.9-8 14A2 2 0 0 0 4 21h16a2 2 0 0 0 1.7-3.1l-8-14a2 2 0 0 0-3.4 0z"/><path d="M12 9v4m0 4h.01"/>',
        'fa-triangle-exclamation': '<path d="m10.3 3.9-8 14A2 2 0 0 0 4 21h16a2 2 0 0 0 1.7-3.1l-8-14a2 2 0 0 0-3.4 0z"/><path d="M12 9v4m0 4h.01"/>',
        'fa-file-contract': '<path d="M5 3h10l4 4v14H5zM15 3v5h4M8 12h8M8 16h5"/>',
        'fa-file-excel': '<path d="M5 3h10l4 4v14H5zM15 3v5h4M8 12l4 6m0-6-4 6m6-6h2m-2 3h2"/>',
        'fa-file-image': '<path d="M5 3h10l4 4v14H5zM15 3v5h4"/><circle cx="10" cy="11" r="1.5"/><path d="m7 18 4-4 2 2 2-2 2 4"/>',
        'fa-file-lines': '<path d="M5 3h10l4 4v14H5zM15 3v5h4M8 12h8M8 16h8"/>',
        'fa-file-pdf': '<path d="M5 3h10l4 4v14H5zM15 3v5h4M8 16v-5h2a1.5 1.5 0 0 1 0 3H8m5 2v-5h1a2.5 2.5 0 0 1 0 5zm4 0v-5h3m-3 2h2"/>',
        'fa-file-word': '<path d="M5 3h10l4 4v14H5zM15 3v5h4M8 12l1 6 2-4 2 4 1-6"/>',
        'fa-gauge': '<path d="M4 19a9 9 0 1 1 16 0H4z"/><path d="m12 13 4-4M7 16h.01m10 0h.01"/>',
        'fa-image': '<rect x="3" y="3" width="18" height="18" rx="2"/><circle cx="8.5" cy="8.5" r="1.5"/><path d="m21 15-5-5L5 21"/>',
        'fa-lock': '<rect x="4" y="10" width="16" height="11" rx="2"/><path d="M8 10V7a4 4 0 1 1 8 0v3m-4 5v2"/>',
        'fa-star': '<path d="m12 3 2.8 5.7 6.2.9-4.5 4.4 1.1 6.2-5.6-3-5.6 3 1.1-6.2L3 9.6l6.2-.9z"/>',
        'fa-user-check': '<circle cx="9" cy="8" r="4"/><path d="M2 21a7 7 0 0 1 14 0m1-7 2 2 4-4"/>',
        'fa-user-graduate': '<path d="m2 9 10-5 10 5-10 5z"/><path d="M6 11v5c4 3 8 3 12 0v-5m4-2v7"/>',
        'fa-user-tie': '<circle cx="12" cy="7" r="4"/><path d="M5 21a7 7 0 0 1 14 0l-3-8-4 3-4-3z"/>',
        'fa-mars': '<circle cx="10" cy="14" r="6"/><path d="m14 10 7-7m-6 0h6v6"/>',
        'fa-venus': '<circle cx="12" cy="8" r="6"/><path d="M12 14v8m-4-4h8"/>'
    };

    const toSvg = (icon, extraClass = '') => {
        const iconName = [...icon.classList].find((className) => iconPaths[className]);
        if (!iconName) return;

        const svg = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
        svg.setAttribute('viewBox', '0 0 24 24');
        svg.setAttribute('class', `icon-svg ${extraClass}`.trim());
        svg.setAttribute('aria-hidden', 'true');
        svg.setAttribute('focusable', 'false');
        svg.style.width = '1em';
        svg.style.height = '1em';
        svg.style.maxWidth = '1em';
        svg.style.maxHeight = '1em';
        svg.innerHTML = iconPaths[iconName];
        icon.replaceWith(svg);
    };

    const iconFor = (label) => {
        const action = label.trim().toLowerCase();

        if (/\b(search|find)\b/.test(action)) return 'fa-search';
        if (/\b(delete|remove|trash|permanent)\b/.test(action)) return 'fa-trash';
        if (/\b(edit|modify)\b/.test(action)) return 'fa-edit';
        if (/\b(restore|undo|reset)\b/.test(action)) return 'fa-undo';
        if (/\b(save|update|register|create account|create admin|create)\b/.test(action)) return 'fa-save';
        if (/\b(upload|attach)\b/.test(action)) return 'fa-upload';
        if (/\b(download|export)\b/.test(action)) return 'fa-download';
        if (/\b(print)\b/.test(action)) return 'fa-print';
        if (/\b(filter)\b/.test(action)) return 'fa-filter';
        if (/\b(show|view|details)\b/.test(action)) return 'fa-eye';
        if (/\b(hide)\b/.test(action)) return 'fa-eye-slash';
        if (/\b(logout|log out|sign out)\b/.test(action)) return 'fa-sign-out-alt';
        if (/\b(login|log in|sign in)\b/.test(action)) return 'fa-sign-in-alt';
        if (/\b(add|new account)\b/.test(action)) return 'fa-plus';
        if (/\b(verify|verification)\b/.test(action)) return 'fa-shield-alt';
        if (/\b(release|ready for release)\b/.test(action)) return 'fa-file-export';
        if (/\b(payment|paid)\b/.test(action)) return 'fa-money-bill';
        if (/\b(archive)\b/.test(action)) return 'fa-archive';
        if (/\b(copy)\b/.test(action)) return 'fa-copy';
        if (/\b(clear|reset filters)\b/.test(action)) return 'fa-eraser';
        if (/\b(accept|approve|yes|continue|confirm)\b/.test(action)) return 'fa-check';
        if (/\b(reject|deny|cancel|no|close)\b/.test(action)) return 'fa-times';
        if (/\b(submit|request|get started)\b/.test(action)) return 'fa-paper-plane';
        if (/\b(back to top|top)\b/.test(action)) return 'fa-arrow-up';
        if (/\b(back)\b/.test(action)) return 'fa-arrow-left';
        if (/\b(home)\b/.test(action)) return 'fa-home';
        if (/\b(how it works)\b/.test(action)) return 'fa-info-circle';
        if (/\b(contact|phone)\b/.test(action)) return 'fa-phone';
        if (/\b(report|summary|analytics)\b/.test(action)) return 'fa-chart-bar';
        if (/\b(time|clock)\b/.test(action)) return 'fa-clock';
        return '';
    };

    document.querySelectorAll('button, a.btn, a.button, a.icon-btn, a.approve-btn, a.delete-btn-admin, a[class*="cta"], a.nav-cta, a.admin-contact-link, a.back-button, .landing-links a, .process-guide-footer a').forEach((control) => {
        if (control.matches('.password-toggle')) return;
        if (control.querySelector('i, svg')) return;

        const label = control.href?.startsWith('tel:')
            ? 'phone'
            : control.getAttribute('aria-label')
            || control.getAttribute('title')
            || control.textContent
            || '';
        const iconName = iconFor(label);
        if (!iconName) return;

        const icon = document.createElement('i');
        icon.className = `fas ${iconName} action-icon`;
        icon.setAttribute('aria-hidden', 'true');
        control.prepend(icon);
    });

    document.querySelectorAll('input[type="search"], input[placeholder]').forEach((input) => {
        if (!/search/i.test(input.getAttribute('placeholder') || '')) return;
        if (input.parentElement?.querySelector('.fa-search')) return;
        input.classList.add('action-search-input');
    });

    document.querySelectorAll('i[class*="fa-"]').forEach((icon) => {
        toSvg(icon, icon.closest('.sidebar-links') ? 'sidebar-icon' : 'action-icon');
    });

    document.querySelectorAll('.action-icon').forEach((icon) => {
        if (icon instanceof SVGElement) return;
        toSvg(icon, 'action-icon');
    });

    // Give every result modal the same 2.5 second icon and progress animation.
    const resultModalSelector = [
        '#success-modal', '#success-modal-new', '#status-modal', '#statusModal',
        '#error-modal-new', '#errorModal', '#profileNotice',
        '#receiptSuccessModal', '#receiptDeleteSuccessModal', '#notice-modal.is-success'
    ].join(',');
    const resultModalTimers = new WeakMap();

    function isResultModalVisible(modal) {
        const style = window.getComputedStyle(modal);
        return style.display !== 'none' && style.visibility !== 'hidden' && modal.getClientRects().length > 0;
    }

    function setResultModalVisibility(modal, shouldShow) {
        if (shouldShow) {
            if (modal.dataset.resultModalActive === 'true') return;
            modal.dataset.resultModalActive = 'true';
            const failed = modal.classList.contains('error-theme')
                || modal.id === 'error-modal-new'
                || modal.id === 'errorModal';
            modal.classList.add('result-modal-active');
            modal.classList.toggle('result-modal-failed', failed);

            const icon = modal.querySelector('.circle-wrap, .svg-box, .profile-notice-icon, .receipt-success-icon, .notice-success-icon');
            if (icon) {
                icon.classList.remove('show-check');
                void icon.offsetWidth;
                window.setTimeout(() => {
                    if (isResultModalVisible(modal)) icon.classList.add('show-check');
                }, 150);
            }

            // Persistent result dialogs stay open until their own button closes them.
            if (modal.dataset.resultModalPersistent === 'true') return;

            // Redirecting result modals manage their own completion event.
            if (modal.dataset.resultModalRedirect) return;

            const closeTimer = window.setTimeout(() => {
                if (modal.matches('.receipt-success-overlay')) {
                    modal.classList.remove('show');
                    modal.setAttribute('aria-hidden', 'true');
                } else {
                    modal.style.display = 'none';
                }
                modal.classList.remove('result-modal-active', 'result-modal-failed');
                delete modal.dataset.resultModalActive;
            }, 2500);
            resultModalTimers.set(modal, closeTimer);
            return;
        }

        if (modal.dataset.resultModalActive !== 'true') return;
        window.clearTimeout(resultModalTimers.get(modal));
        resultModalTimers.delete(modal);
        modal.classList.remove('result-modal-active', 'result-modal-failed');
        delete modal.dataset.resultModalActive;
    }

    function refreshResultModals() {
        document.querySelectorAll(resultModalSelector).forEach((modal) => {
            setResultModalVisibility(modal, isResultModalVisible(modal));
        });
    }

    refreshResultModals();
    const resultModalObserver = new MutationObserver(refreshResultModals);
    resultModalObserver.observe(document.body, { attributes: true, childList: true, subtree: true, attributeFilter: ['class', 'style', 'aria-hidden'] });
})();
