import './estimate-rich-text.js'

// Flux and the navigation drawer use native dialogs for Escape and focus restoration. Keep
// Tab inside its controls too, including when the browser would focus its toolbar.
document.addEventListener('keydown', (event) => {
    if (event.key !== 'Tab' || event.defaultPrevented) return

    const dialog = event.target.closest('[data-flux-modal] dialog[open], #mobile-navigation[open]')
    if (!dialog?.querySelector('button[autofocus]')) return

    const controls = Array.from(dialog.querySelectorAll('button, input, textarea, select, a[href], [tabindex]'))
        .filter((control) => control.tabIndex >= 0 && !control.matches(':disabled') && control.getClientRects().length)
    const first = controls[0]
    const last = controls.at(-1)

    if (event.target === (event.shiftKey ? first : last)) {
        event.preventDefault()
        const destination = event.shiftKey ? last : first
        destination.focus()
    }
})

// Only tables wider than their own scroll area need a keyboard stop.
function updateTable(area) {
    if (area.scrollWidth > area.clientWidth) {
        area.dataset.scrollableTable = ''
        area.tabIndex = 0
        area.setAttribute('role', 'region')
        area.setAttribute('aria-label', area.closest('main').dataset.tableScrollLabel)
    } else if (area.hasAttribute('data-scrollable-table')) {
        for (const name of ['data-scrollable-table', 'tabindex', 'role', 'aria-label']) area.removeAttribute(name)
    }
}

const tableSizes = new ResizeObserver((entries) => {
    for (const { target } of entries) {
        const area = target.matches('table') ? target.parentElement : target
        if (area?.isConnected) updateTable(area)
    }
})

function observeTables() {
    tableSizes.disconnect()
    for (const table of document.querySelectorAll('main[data-table-scroll-label] :is(ui-table-scroll-area, .overflow-x-auto) > table')) {
        if (table.parentElement.matches(':is([aria-label], [tabindex], [role]):not([data-scrollable-table])')) continue
        tableSizes.observe(table.parentElement)
        tableSizes.observe(table)
    }
}

// A mode change replaces the focused lookup button. Only move focus if the
// person stayed on that button until the response arrived and it went away.
function preserveAddressFocus({ el }) {
    const button = document.activeElement
    const picker = button?.closest('[data-address-mode]')
    if (!picker || !button.matches('button') || !el.contains(picker)) return

    const mode = picker.dataset.addressMode
    queueMicrotask(() => {
        if (!picker.isConnected || mode === picker.dataset.addressMode || document.activeElement !== document.body) return
        picker.querySelector('input:enabled:not([type="hidden"]), button:enabled')?.focus()
    })
}

document.addEventListener('livewire:navigated', observeTables)
function watchLivewire() {
    observeTables()
    window.Livewire.hook('morph', preserveAddressFocus)
    window.Livewire.hook('morphed', observeTables)
}

if (window.Livewire) watchLivewire()
else document.addEventListener('livewire:init', watchLivewire, { once: true })
