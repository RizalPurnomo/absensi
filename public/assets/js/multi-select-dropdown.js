/**
 * Komponen dropdown multi-pilih dengan pencarian dan checklist berbasis Bootstrap 5.
 *
 * Setiap elemen `[data-multiselect]` memakai `<input type="checkbox">` asli di
 * dalam form sehingga filter terkirim langsung sebagai array query (`name[]`).
 */

/**
 * Menghubungkan perilaku buka/tutup, pencarian, pilih semua, dan ringkasan
 * pada seluruh elemen `[data-multiselect]` di dokumen.
 *
 * @param {ParentNode} root Elemen akar tempat pencarian komponen.
 */
export function initMultiSelectDropdowns(root = document) {
    const containers = Array.from(root.querySelectorAll('[data-multiselect]'));

    if (containers.length === 0) {
        return;
    }

    const closeAll = (exceptContainer = null) => {
        containers.forEach((container) => {
            if (container === exceptContainer) {
                return;
            }

            const menu = container.querySelector('[data-multiselect-menu]');
            const trigger = container.querySelector('[data-multiselect-trigger]');

            if (menu instanceof HTMLElement) {
                menu.hidden = true;
            }

            if (trigger instanceof HTMLElement) {
                trigger.setAttribute('aria-expanded', 'false');
            }
        });
    };

    containers.forEach((container) => {
        if (!(container instanceof HTMLElement) || container.dataset.multiselectReady === '1') {
            return;
        }

        container.dataset.multiselectReady = '1';

        const trigger = container.querySelector('[data-multiselect-trigger]');
        const menu = container.querySelector('[data-multiselect-menu]');
        const searchInput = container.querySelector('[data-multiselect-search]');
        const emptyNotice = container.querySelector('[data-multiselect-empty]');
        const selectAllBtn = container.querySelector('[data-multiselect-select-visible]');
        const clearBtn = container.querySelector('[data-multiselect-clear]');
        const items = Array.from(container.querySelectorAll('[data-multiselect-item]'));
        const placeholder = container.dataset.placeholder || 'Semua pilihan';

        if (!(trigger instanceof HTMLElement) || !(menu instanceof HTMLElement)) {
            return;
        }

        const updateSummary = () => {
            const checkedItems = items.filter((item) => {
                const checkbox = item.querySelector('input[type="checkbox"]');

                return checkbox instanceof HTMLInputElement && checkbox.checked;
            });

            if (checkedItems.length === 0) {
                trigger.textContent = placeholder;

                return;
            }

            if (checkedItems.length === 1) {
                const label = checkedItems[0].dataset.label || '';
                trigger.textContent = label !== '' ? label : '1 dipilih';

                return;
            }

            trigger.textContent = `${checkedItems.length} pegawai dipilih`;
        };

        const filterItems = () => {
            const keyword = searchInput instanceof HTMLInputElement
                ? searchInput.value.trim().toLowerCase()
                : '';
            let visibleCount = 0;

            items.forEach((item) => {
                if (!(item instanceof HTMLElement)) {
                    return;
                }

                const text = (item.dataset.searchText || '').toLowerCase();
                const matched = keyword === '' || text.includes(keyword);
                item.hidden = !matched;

                if (matched) {
                    visibleCount += 1;
                }
            });

            if (emptyNotice instanceof HTMLElement) {
                emptyNotice.hidden = visibleCount > 0 || items.length === 0;
            }
        };

        trigger.addEventListener('click', (event) => {
            event.stopPropagation();
            const willOpen = menu.hidden;

            closeAll(container);
            menu.hidden = !willOpen;
            trigger.setAttribute('aria-expanded', willOpen ? 'true' : 'false');

            if (willOpen && searchInput instanceof HTMLInputElement) {
                searchInput.focus();
            }
        });

        menu.addEventListener('click', (event) => {
            event.stopPropagation();
        });

        if (searchInput instanceof HTMLInputElement) {
            searchInput.addEventListener('input', filterItems);
            searchInput.addEventListener('keydown', (event) => {
                if (event.key === 'Enter') {
                    event.preventDefault();
                } else if (event.key === 'Escape') {
                    closeAll();
                    trigger.focus();
                }
            });
        }

        items.forEach((item) => {
            const checkbox = item.querySelector('input[type="checkbox"]');

            if (checkbox instanceof HTMLInputElement) {
                checkbox.addEventListener('change', updateSummary);
            }
        });

        if (selectAllBtn instanceof HTMLButtonElement) {
            selectAllBtn.addEventListener('click', () => {
                items.forEach((item) => {
                    if (!(item instanceof HTMLElement) || item.hidden) {
                        return;
                    }

                    const checkbox = item.querySelector('input[type="checkbox"]');

                    if (checkbox instanceof HTMLInputElement) {
                        checkbox.checked = true;
                    }
                });

                updateSummary();
            });
        }

        if (clearBtn instanceof HTMLButtonElement) {
            clearBtn.addEventListener('click', () => {
                items.forEach((item) => {
                    const checkbox = item.querySelector('input[type="checkbox"]');

                    if (checkbox instanceof HTMLInputElement) {
                        checkbox.checked = false;
                    }
                });

                updateSummary();
            });
        }

        updateSummary();
        filterItems();
    });

    document.addEventListener('click', (event) => {
        const target = event.target;

        if (!(target instanceof Element)) {
            closeAll();

            return;
        }

        const label = target.closest('label[for]');

        if (label instanceof HTMLLabelElement && label.htmlFor !== '') {
            const linkedTrigger = containers.some((container) => {
                const trigger = container.querySelector('[data-multiselect-trigger]');

                return trigger instanceof HTMLElement && trigger.id === label.htmlFor;
            });

            if (linkedTrigger) {
                return;
            }
        }

        closeAll();
    });
    document.addEventListener('keydown', (event) => {
        if (event.key === 'Escape') {
            closeAll();
        }
    });
}

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', () => initMultiSelectDropdowns());
} else {
    initMultiSelectDropdowns();
}
