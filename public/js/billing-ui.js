(() => {
    const iconLabels = [
        ['ti-edit', 'Edit'], ['ti-pencil', 'Edit'], ['ti-eye', 'View details'], ['ti-printer', 'Print'],
        ['ti-download', 'Download'], ['ti-upload', 'Upload'], ['ti-ban', 'Deactivate'], ['ti-circle-check', 'Activate'],
        ['ti-x', 'Close'], ['ti-search', 'Search'], ['ti-plus', 'Add'], ['ti-history', 'View history'], ['ti-receipt', 'View invoice'],
    ];
    document.querySelectorAll('.rp-page button, .rp-page a, .billing-invoice-page button, .billing-invoice-page a').forEach((control) => {
        const visibleText = (control.innerText || '').trim();
        if (visibleText) return;
        const iconClass = control.querySelector('i[class*="ti-"]')?.className || '';
        const label = control.getAttribute('aria-label') || control.getAttribute('title') || iconLabels.find(([icon]) => iconClass.includes(icon))?.[1] || 'Billing action';
        if (!control.hasAttribute('aria-label')) control.setAttribute('aria-label', label);
        if (!control.hasAttribute('title')) control.setAttribute('title', label);
    });
})();
