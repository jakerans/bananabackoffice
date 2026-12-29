// Offline regression check for server-rendered pages. Each run owns a temporary
// browser profile and only receives synthetic markup and test responses on stdin.
import { execFileSync, spawn } from 'node:child_process'
import { once } from 'node:events'
import { createInterface } from 'node:readline'
import { mkdtempSync, readFileSync, realpathSync, rmSync, writeFileSync } from 'node:fs'
import { tmpdir } from 'node:os'
import { dirname, join } from 'node:path'
import { pathToFileURL } from 'node:url'

const { scenario, html, fixtures } = JSON.parse(readFileSync(0, 'utf8'))
const url = file => pathToFileURL(file).href
const build = 'public/build/'
const manifest = JSON.parse(readFileSync(build + 'manifest.json', 'utf8'))
const app = url(build + manifest['resources/js/app.js'].file)
const css = Object.values(manifest).filter(asset => asset.file.endsWith('.css'))
    .map(asset => readFileSync(build + asset.file, 'utf8')).join('\n')
    .replace(/\/build\/assets\/([\w.-]+\.woff2?)/g, (_, file) =>
        'data:font/woff2;base64,' + readFileSync(build + 'assets/' + file).toString('base64'))

// Use the installed assets even if a developer has a Vite server open.
// Disallow network requests, form navigation and external resources.
const page = html.replace(/<link\b[^>]*>|<script\b[^>]*\bsrc="[^"]+"[^>]*><\/script>/gi, '')
    .replace('<head>', '<head><meta http-equiv="Content-Security-Policy" content="default-src \'none\'; script-src file: \'unsafe-inline\' \'unsafe-eval\'; style-src file: \'unsafe-inline\'; font-src data:; img-src file: data:; form-action \'none\'">' +
        '<link rel="stylesheet" href="app.css"><script defer src="' + app + '"></script>')
    .replace('</body>', '<script src="' + url('vendor/livewire/flux/dist/flux-lite.min.js') + '"></script>' +
        '<script src="' + url('vendor/livewire/livewire/dist/livewire.min.js') + '" data-csrf="offline" data-update-uri="/livewire/update"></script></body>')

async function check(frame, scenario, fixtures) {
    const win = frame.contentWindow
    const doc = frame.contentDocument
    const find = selector => doc.querySelector(selector)
    const control = name => find('[data-test="' + name + '"]')
    const visible = node => node?.getClientRects().length && win.getComputedStyle(node).visibility === 'visible'
    const assert = (ok, label) => { if (!ok) throw new Error(frame.width + 'px ' + label) }
    async function until(predicate, label) {
        for (let i = 0; i < 60 && !predicate(); i++) await new Promise(resolve => setTimeout(resolve, 20))
        assert(predicate(), label)
    }

    // Chrome's virtual clock can advance script timers while a Flux transition is paused.
    function finishDialogTransitions(...dialogs) {
        for (const dialog of dialogs) {
            for (const transition of dialog.getAnimations()) {
                if (['opacity', 'transform'].includes(transition.transitionProperty)) transition.finish()
            }
        }
    }

    await doc.fonts.ready
    assert(win.Livewire && win.Flux, 'missing page scripts')
    assert(doc.documentElement.scrollWidth <= Number(frame.width), 'page overflow')
    if (scenario === 'department') {
        const cards = control(fixtures.cards)
        const table = control(fixtures.table)
        if (Number(frame.width) < 768) {
            assert(visible(cards) && !visible(table), 'expected summaries instead of a wide grid')
            const card = cards.querySelector('article')
            assert(card.innerText.includes('Sold revenue') && card.innerText.includes('$8,450'), 'missing sold amount')
            card.querySelector('summary').click()
            assert(visible(card.querySelector('details dd')), 'remaining figures unavailable')
            assert(cards.scrollWidth <= cards.clientWidth, 'figures overflow the phone')
        } else {
            assert(visible(table) && !visible(cards), 'expected desktop comparison')
            const label = table.querySelector('tbody td')
            const left = label.getBoundingClientRect().left
            const viewport = table.closest('ui-table-scroll-area')
            viewport.scrollLeft = viewport.scrollWidth
            assert(Math.abs(label.getBoundingClientRect().left - left) < 1, 'row label scrolled away')
        }
        return
    }
    if (scenario === 'dispatch') {
        const card = find('[data-day="2026-12-30"] [data-move]')
        const link = card.querySelector('a')
        assert(visible(link) && link.draggable && link.hash === '#work-package-' + fixtures.package, 'missing draggable job link')
        const text = link.querySelector('strong')
        const press = new win.MouseEvent('mousedown', { bubbles: true, cancelable: true, button: 0 })
        assert(text.dispatchEvent(press), 'job text cancelled the drag')
        const dataTransfer = new win.DataTransfer()
        text.dispatchEvent(new win.DragEvent('dragstart', { bubbles: true, dataTransfer }))
        assert(dataTransfer.getData('text/plain') === String(fixtures.package), 'drag lost the booking')
        const review = [...card.querySelectorAll('a')].find(a => a.innerText === 'Reschedule')
        assert(visible(review) && review.href === card.dataset.move, 'keyboard and drag destinations differ')
        return
    }
    if (scenario === 'receivables') {
        const responses = []
        win.fetch = () => new Promise(resolve => responses.push(data => resolve(win.Response.json(data))))
        const input = find('main input[type="search"]')
        const link = () => control('deposit-owed').querySelector('a')
        const lookup = () => new URL(link().href).searchParams.get('queue_find')
        const type = value => {
            input.focus()
            input.value = value
            input.dispatchEvent(new win.Event('input', { bubbles: true }))
        }
        const checkBlocked = () => {
            link().focus()
            assert(doc.activeElement === input && link().closest('[inert]'), 'stale receivable is still interactive')
        }
        type(fixtures.lookup)
        await Promise.resolve()
        checkBlocked()
        await until(() => responses.length === 1, 'first search missing')
        checkBlocked()
        type('DEP-44')
        responses.shift()(fixtures.first)
        await until(() => lookup() === fixtures.lookup, 'first search did not render')
        checkBlocked()
        await until(() => responses.length === 1, 'second search missing')
        responses.shift()(fixtures.second)
        await until(() => lookup() === 'DEP-44', 'second search did not replace the return link')
        link().focus()
        assert(doc.activeElement === link(), 'current receivable is still blocked')
        type('')
        await Promise.resolve()
        checkBlocked()
        return
    }
    if (scenario === 'assignment') {
        let release
        win.fetch = async () => win.Response.json(fixtures.open)
        control('give-work').click()
        const dialog = find('dialog[data-modal="work-award"]')
        await until(() => dialog.open, 'assignment did not open')
        finishDialogTransitions(dialog)
        const cancel = [...dialog.querySelectorAll('button')].find(button => button.innerText === 'Cancel')
        const choose = index => {
            const select = control('award-subcontractor')
            select.selectedIndex = index
            select.dispatchEvent(new win.Event('change', { bubbles: true }))
        }
        const before = cancel.getBoundingClientRect()
        win.fetch = async () => win.Response.json(fixtures.select)
        choose(1)
        await until(() => visible(control('award-crew-warning')), 'missing crew warning')
        const after = cancel.getBoundingClientRect()
        assert(cancel.isConnected && Math.abs(before.top - after.top) < 1 && after.bottom <= win.innerHeight, 'crew warning moved Cancel')
        win.fetch = () => new Promise(resolve => { release = () => resolve(win.Response.json(fixtures.clear)) })
        choose(0)
        await until(() => release, 'crew change missing')
        cancel.click()
        finishDialogTransitions(dialog)
        await until(() => !dialog.open, 'Cancel blocked during crew change')
        release()
        await until(() => !control('award-crew-warning'), 'late crew change did not arrive')
        assert(!dialog.open, 'late crew change reopened the form')
        return
    }
    if (scenario === 'reschedule') {
        win.fetch = async () => win.Response.json(fixtures.open)
        const trigger = control('reschedule-work')
        trigger.click()
        const dialog = find('dialog[data-modal="reschedule-work"]')
        await until(() => dialog.open, 'reschedule dialog did not open')
        finishDialogTransitions(dialog)
        const cancel = [...dialog.querySelectorAll('button')].find(button => button.innerText === 'Cancel')
        cancel.click()
        finishDialogTransitions(dialog)
        await until(() => !dialog.open && doc.activeElement === trigger, 'cancel lost the booking focus')
        return
    }
    if (scenario === 'staff-search') {
        win.requestAnimationFrame = callback => win.setTimeout(() => callback(win.performance.now()), 16)
        const search = find('main input[type="search"]')
        const rows = () => [...doc.querySelectorAll('[data-staff-member]')].filter(visible)
        const count = () => control('staff-count').innerText.trim().replace(/\s+/g, ' ')
        const type = value => {
            search.value = value
            search.dispatchEvent(new win.Event('input', { bubbles: true }))
        }
        type('lakeview')
        await until(() => rows().length === 1, 'search did not filter by grant')
        assert(count() === '1 of 2 staff members', 'wrong filtered staff count')
        const manage = rows()[0].querySelector('a')
        assert(manage.href === fixtures.manage && visible(manage), 'wrong staff action')
        assert(manage.getBoundingClientRect().right <= frame.width, 'manage action outside the viewport')
        type('no matching user')
        await until(() => rows().length === 0 && doc.body.innerText.includes('No matching staff.'), 'missing empty state')
        assert(count() === '0 of 2 staff members', 'wrong empty staff count')
        const clear = [...doc.querySelectorAll('main button')].find(button => button.innerText === 'Clear search')
        clear.click()
        await until(() => rows().length === 2, 'clear did not restore the list')
        assert(count() === '2 staff members', 'clear did not restore the total')
        return
    }
    if (['directory', 'crew', 'activity', 'media-empty', 'estimate', 'room', 'quantity', 'swap', 'customer', 'create', 'media', 'template', 'preview', 'staff', 'line', 'products', 'materials', 'saved-line'].includes(scenario)) {
        win.requestAnimationFrame = callback => win.setTimeout(() => callback(win.performance.now()), 16)
    }
    if (['directory', 'estimate'].includes(scenario)) {
        const mobile = Number(frame.width) < 1024
        const menu = find('[aria-controls="mobile-navigation"]')
        const navigation = find(mobile ? '#mobile-navigation nav' : '#desktop-navigation nav')
        if (mobile) {
            menu.click()
            await until(() => visible(navigation), 'mobile menu did not open')
        }
        const current = navigation.querySelector('[data-estimates-link][aria-current="page"]')
        assert(visible(current) && current.innerText.trim() === 'Estimates', 'missing active Estimates link')
        assert(navigation.innerText.includes('Calendar') && navigation.innerText.includes('Sales visits'), 'Sales menu changed')
        if (mobile) {
            find('#mobile-navigation').close()
            assert(!visible(navigation), 'mobile menu did not close')
        }
    }
    if (scenario === 'activity') {
        if (!visible(find('#estimate-details'))) {
            control('toggle-details').click()
        }
        await until(() => visible(control('activity-message')), 'message missing from Activity')
        const message = control('activity-message')
        message.querySelector('summary').click()
        assert(message.open && message.innerText.includes('Please review the bedroom options.'), 'message not expanded')
        assert(message.scrollWidth <= message.clientWidth, 'sent message clipped')
        return
    }
    if (scenario === 'notes') {
        const editor = control('rich-noteText')
        assert(visible(editor) && visible(editor.querySelector('[contenteditable]')), 'notes not editable inline')
        assert(editor.querySelector('[aria-label="Text color"]') && editor.querySelector('[aria-label="Highlight"]'), 'missing color controls')
        return
    }
    if (scenario === 'crew-cards') {
        const first = find('#crew-areas-0')
        const second = find('#crew-areas-1')
        const handle = control('move-crew-areas-0')
        const before = (a, b) => a.getBoundingClientRect().top < b.getBoundingClientRect().top
        assert(visible(handle) && before(first, second), 'expected two ordered crew cards')
        handle.focus()
        handle.dispatchEvent(new win.KeyboardEvent('keydown', { key: 'ArrowDown', bubbles: true }))
        await until(() => before(second, first), 'card did not move down by keyboard')
        const dataTransfer = new win.DataTransfer()
        handle.dispatchEvent(new win.DragEvent('dragstart', { bubbles: true, dataTransfer }))
        second.dispatchEvent(new win.DragEvent('drop', { bubbles: true, dataTransfer }))
        await until(() => before(first, second), 'card did not return after drop')
        if (Number(frame.width) >= 1024) {
            const resize = control('resize-crew-areas-0')
            resize.click()
            await until(() => first.offsetWidth < second.offsetWidth, 'half width card stayed wide')
            resize.click()
            await until(() => first.offsetWidth === second.offsetWidth, 'card did not return to full width')
        }
        return
    }
    if (scenario === 'crew') {
        const order = control('estimate-work-order')
        assert(visible(order) && visible(control('work-order-hours')), 'missing work order')
        if (Number(frame.width) < 1024) {
            assert(find('.quote-name').innerText.includes('Interior Work Order'), 'wrong document title')
        }
        assert(!order.innerText.includes('Paint doors'), 'unselected work included')
        assert(control('work-order-options').innerText.includes('Paint doors'), 'staff options missing')
        for (const view of ['hours', 'price']) {
            control('crew-option-view').click()
            await until(() => visible(control('crew-option-' + view)), 'option views did not open')
            control('crew-option-' + view).click()
            await until(() => Boolean(visible(control('crew-option-duration'))) === (view === 'hours'), 'option view did not change')
            assert(control('work-order-hours').innerText.trim() === '3 hrs', 'optional work changed the crew total')
        }
        control('toggle-options').click()
        await until(() => !visible(control('add-option')), 'optional work did not hide')
        control('toggle-options').click()
        await until(() => visible(control('add-option')), 'optional work did not return')
        assert(order.innerText.includes('Bedroom') && order.innerText.includes('Estimated: 2 gal'), 'missing room or paint')
        assert(control('work-order-hours').innerText.trim() === '3 hrs', 'expected three hours')
        const area = find('#crew-areas-0')
        control('hide-crew-areas-0').click()
        await until(() => visible(control('crew-hidden')) && !visible(area), 'card did not hide')
        assert(order.innerText.includes('Estimated: 2 gal') && control('work-order-hours').innerText.trim() === '3 hrs', 'hiding a card changed product or labor totals')
        control('crew-hidden').click()
        await until(() => visible(control('restore-crew-areas-0')), 'hidden cards did not open')
        control('crew-hidden').dispatchEvent(new win.KeyboardEvent('keydown', { key: 'Escape', bubbles: true }))
        await until(() => !visible(control('restore-crew-areas-0')), 'Escape left hidden cards open')
        control('crew-hidden').click()
        await until(() => visible(control('restore-crew-areas-0')), 'hidden cards did not reopen')
        control('restore-crew-areas-0').click()
        await until(() => visible(area) && !visible(control('crew-hidden')), 'card did not return')
        control('crew-products').click()
        await until(() => !order.innerText.includes('Estimated: 2 gal'), 'products stayed visible')
        control('crew-products').click()
        order.querySelector('[aria-label="Work order view"] button:last-child').click()
        await until(() => visible(control('crew-card-hours')), 'substrate totals missing')
        const rowHours = find('#crew-substrates-0 [data-test="crew-row-hours"]')
        for (const mode of ['totals', 'none', 'all']) {
            control('crew-hours-menu').click()
            const choice = control('crew-hours-' + mode)
            await until(() => visible(choice), 'hour choices missing')
            choice.click()
            await until(() => !!visible(rowHours) === (mode === 'all') && !!visible(control('crew-card-hours')) === (mode !== 'none'), 'incorrect hour mode ' + mode)
        }
        order.querySelector('[aria-label="Show total hours"]').click()
        await until(() => !visible(control('work-order-hours')), 'hours did not hide')
        win.fetch = async () => win.Response.json(fixtures.editEstimateNote)
        control('edit-crew_note').click()
        await until(() => control('editing-crew_note')?.contains(doc.activeElement), 'inline crew editor did not focus')
        return
    }
    if (['directory', 'media-empty', 'estimate', 'room', 'quantity', 'swap', 'customer', 'create', 'send', 'media', 'template', 'preview', 'staff', 'line', 'products', 'materials', 'saved-line'].includes(scenario)) {
        win.fetch = async (_, options) => {
            const component = JSON.parse(options.body).components[0]
            const action = component.updates.estimateType === 'residential_interior' ? { method: 'interior' } : component.calls[0]
            if (action.method === 'chooseLineMaterial') {
                const key = Object.hasOwn(component.updates, 'lineItemForm.hours') ? 'first' : 'second'
                return win.Response.json(fixtures[key])
            }
            const key = action.method === 'chooseExtra' && action.params[1] === false ? 'removeExtra' : action.method
            assert(Object.hasOwn(fixtures, key), 'unexpected estimate action')
            return win.Response.json(fixtures[key])
        }
        if (scenario === 'saved-line') {
            find('[data-test^="open-line-item-"]').click()
            await until(() => visible(control('line-work-hours')) && visible(control('line-material-cost-1')), 'saved sections did not reopen')
            await until(() => doc.activeElement === control('line-item-name'), 'saved line did not focus Name')
            assert(control('line-item-price-preview').innerText === '$303.00', 'saved price changed')
            assert(control('line-work-hours').value === '2.25', 'crew hours missing')
            assert(control('line-next').disabled && !control('line-previous').disabled, 'wrong line bounds')
            control('line-previous').click()
            await until(() => visible(control('room-overview')) && !visible(control('line-item-name')), 'previous did not open Hall')
            assert(control('room-previous').disabled && !control('room-next').disabled, 'wrong room bounds')
            return
        }
        if (scenario === 'products') {
            find('[data-test^="open-area-"]').click()
            const edit = () => find('button[wire\\:click="editRoomSurface(0)"]')
            await until(() => visible(edit()), 'surface missing')
            if (Number(frame.width) >= 1024) edit().closest('tr').querySelector('td[aria-label]').click()
            else edit().click()
            await until(() => visible(control('surface-add-product')), 'product action unavailable')
            control('surface-add-product').click()
            const search = control('surface-product-search')
            await until(() => doc.activeElement === search, 'search did not focus')
            search.value = 'enamel'
            search.dispatchEvent(new win.Event('input', { bubbles: true }))
            const matches = () => [...control('surface-product-picker').querySelectorAll('.quote-choice')].filter(visible)
            await until(() => matches().length === 1 && matches()[0].innerText === 'Trim Enamel', 'search did not filter')
            search.dispatchEvent(new win.KeyboardEvent('keydown', { key: 'ArrowDown', bubbles: true }))
            await until(() => doc.activeElement === matches()[0], 'product search did not focus the match')
            matches()[0].click()
            await until(() => visible(control('surface-product-1')), 'missing additional paint')
            if (Number(frame.width) >= 768) {
                assert(find('[data-product-move]').getBoundingClientRect().right <= find('[data-product-name]').getBoundingClientRect().left, 'product controls overlap the name')
            }
            const fields = find('.substrate-fields')
            assert(fields.scrollWidth <= fields.clientWidth, 'horizontal scrolling in products')
            control('surface-advanced').click()
            await until(() => control('surface-advanced').getAttribute('aria-current') === 'location', 'advanced section not highlighted')
            assert(control('surface-override').disabled, 'rep can edit hourly rate')
            control('surface-hide_from_customer').click()
            await until(() => control('surface-show_price').disabled, 'hidden work can show prices')
        } else if (scenario === 'staff') {
            control('action-list').click()
            await until(() => visible(control('share-with-staff')), 'missing share action')
            control('share-with-staff').click()
            await until(() => visible(control('staff-share')), 'staff dialog missing')
            assert(control('share-submit').disabled, 'can submit empty staff selection')
            control('staff-share').querySelector('label').click()
            await until(() => !control('share-submit').disabled, 'staff member not selectable')
        } else if (scenario === 'line' || scenario === 'materials') {
            control('add-work').click()
            await until(() => visible(control('add-line-item')), 'missing line item')
            control('add-line-item').click()
            await until(() => visible(control('line-item-template')), 'missing line templates')
            control('line-item-template').querySelector('button').click()
            await until(() => visible(control('line-item-name')), 'missing new line form')
            control('line-item-cost').click()
            await until(() => visible(control('line-item-hours')), 'missing hours')
            const hours = control('line-item-hours')
            hours.value = '1'
            hours.dispatchEvent(new win.Event('input', { bubbles: true }))
            if (scenario === 'materials') {
                control('line-item-materials').click()
                const add = control('line-add-material')
                await until(() => visible(add), 'missing material table')
                for (const [index, cost] of ['94.00', '110.00'].entries()) {
                    add.click()
                    await until(() => doc.activeElement === control('line-product-search'), 'material search did not focus')
                    const products = control('line-product-picker').querySelectorAll('.quote-choice')
                    products[index].click()
                    const field = () => control('line-material-quantity-' + index)
                    await until(() => visible(field()) && doc.activeElement === field(), 'quantity did not focus')
                    field().value = '0.5'
                    field().dispatchEvent(new win.Event('input', { bubbles: true }))
                    await until(() => control('line-material-cost-' + index).innerText === cost, 'material cost did not change')
                    assert(control('line-material-price-' + index).readOnly, 'rep can override material cost')
                }
                const body = control('line-material-table').closest('.quote-content')
                assert(body.scrollWidth <= body.clientWidth, 'material table overflow')
                assert(control('line-item-total').innerText === '196.00', 'labor changed')
                assert(control('line-item-price-preview').innerText === '$399.00', 'material rounding mismatch')
                control('line-show-costs').click()
                await until(() => visible(control('line-exact-costs')) && control('line-exact-costs').innerText.includes('$93.50 + $109.50 = $203.00'), 'unrounded costs missing')
                control('line-show-costs').click()
                control('line-material-actions-1').click()
                await until(() => visible(control('line-material-remove-1')), 'material menu did not open')
                control('line-material-remove-1').click()
                await until(() => !control('line-material-cost-1') && control('line-item-price-preview').innerText === '$290.00', 'removing paint did not restore the total')
                return
            }
            await until(() => control('line-item-total').innerText === '50.00', 'hourly price did not update')
            assert(control('line-item-price-preview').innerText === '$50.00', 'line heading lost the hourly price')
            control('line-mode-quantity').click()
            for (const [name, value] of [['quantity', '2'], ['price-each', '14.25']]) {
                const field = control('line-item-' + name)
                field.value = value
                field.dispatchEvent(new win.Event('input', { bubbles: true }))
            }
            await until(() => control('line-item-price-preview').innerText === '$29.00', 'quantity did not round up')
            control('line-mode-price').click()
            const price = control('line-item-price')
            price.value = '10'
            price.dispatchEvent(new win.Event('input', { bubbles: true }))
            await until(() => control('line-item-price-preview').innerText === '$10.00', 'custom price did not replace quantity')
            control('add-work-hours').click()
            await until(() => doc.activeElement === control('line-work-hours'), 'missing custom work hours')
            control('line-item-notes').click()
            await until(() => find('#line-item-notes [contenteditable]') === doc.activeElement, 'crew note did not focus')
            control('line-item-media').click()
            await until(() => visible(control('estimate-upload')), 'missing line upload')
            const editor = control('line-item-name').closest('dialog')
            finishDialogTransitions(editor)
            await until(() => win.getComputedStyle(editor).opacity === '0', 'line editor still visible under upload')
            assert(control('estimate-upload').closest('dialog').open && editor.open, 'draft did not stay mounted')
        } else if (scenario === 'create' || scenario === 'directory') {
            if (scenario === 'directory') {
                if (Number(frame.width) >= 1280) {
                    const toggle = control('toggle-navigation')
                    toggle.click()
                    await until(() => doc.body.classList.contains('nav-compact'), 'navigation did not collapse')
                    toggle.click()
                    await until(() => !doc.body.classList.contains('nav-compact'), 'navigation did not expand')
                }
                const trigger = find('[data-test^="row-actions-"]')
                trigger.focus()
                trigger.click()
                const remove = find('[data-test^="row-delete-"]')
                await until(() => visible(remove), 'missing draft actions')
                await until(() => doc.activeElement === remove.closest('ui-menu').querySelector('[data-flux-menu-item]'), 'first menu action did not receive focus')
                remove.click()
                const cancel = find('[data-modal="estimate-draft-action"] button[autofocus]')
                await until(() => visible(cancel) && doc.activeElement === cancel, 'draft confirmation did not focus Cancel')
                cancel.closest('dialog').requestClose()
                await until(() => doc.activeElement === trigger, 'draft actions lost focus after Escape')
                const checkbox = find('[data-test^="select-estimate-"]')
                checkbox.click()
                await until(() => visible(control('bulk-archive')) && !visible(control('bulk-unarchive')), 'active selection actions')
                assert(control('selection-bar').innerText.includes('1 Estimate selected'), 'selection count')
                assert(doc.documentElement.scrollWidth <= Number(frame.width), 'selection bar overflow')
                const archive = control('bulk-archive')
                archive.focus()
                archive.click()
                const safe = find('[data-modal="estimate-bulk-action"] button[autofocus]')
                await until(() => visible(safe) && doc.activeElement === safe, 'bulk confirmation did not focus Cancel')
                safe.closest('dialog').requestClose()
                await until(() => doc.activeElement === archive, 'bulk action lost focus after Escape')
                assert(checkbox.checked, 'dismissal dropped selection')
                control('deselect-all').click()
                await until(() => !visible(control('selection-bar')) && !checkbox.checked, 'selection did not clear')
                const filters = control('estimate-filter')
                filters.click()
                await until(() => visible(find('#estimate-filter-type')), 'filters did not open')
                assert(doc.documentElement.scrollWidth <= Number(frame.width), 'filters overflow')
                control('filter-type').click()
                await until(() => visible(control('all-type')) && doc.activeElement === find('#filter-choices-type input'), 'type search did not focus')
                control('all-type').click()
                await until(() => control('filter-type').innerText.includes('Exterior'), 'Select All missing types')
                control('filter-type-residential_exterior').click()
                control('done-type').click()
                await until(() => control('filter-type').innerText.trim() === 'Interior', 'could not remove Exterior')
                control('filter-status').click()
                await until(() => visible(control('filter-status-viewed')), 'missing status choices')
                assert(control('filter-status-pending').innerText.trim() === 'On Hold', 'open estimates have the wrong label')
                control('filter-status-pending').click()
                await until(() => control('filter-status').innerText.trim() === 'On Hold', 'On Hold did not stage')
                control('filter-status-pending').click()
                control('filter-status-draft').click()
                control('filter-status-viewed').click()
                await until(() => control('filter-status').innerText.includes('Draft, Viewed'), 'status choices did not combine')
                control('done-status').click()
                control('filter-status').click()
                await until(() => visible(control('filter-status-viewed')) && control('filter-status-draft').nextElementSibling === control('filter-status-viewed'), 'selected statuses did not move up on reopen')
                control('done-status').click()
                control('filter-archived').click()
                await until(() => visible(control('filter-archived-only')), 'archive choices missing')
                control('filter-archived-only').click()
                await until(() => control('filter-archived').innerText.includes('Only Archived'), 'archive choice not staged')
                control('estimate-date-from').click()
                await until(() => visible(control('estimate-date-picker')), 'calendar did not open')
                const bounds = control('estimate-date-picker').getBoundingClientRect()
                assert(bounds.left >= 0 && bounds.right <= Number(frame.width), 'calendar outside viewport')
                control('estimate-date-this-month').click()
                await until(() => !visible(control('estimate-date-picker')) && !control('estimate-date-to').innerText.includes('Select Date'), 'month preset did not stage dates')
                control('estimate-date-to').dispatchEvent(new win.KeyboardEvent('keydown', { key: 'Escape', bubbles: true }))
                await until(() => !visible(find('#estimate-filter-type')) && doc.activeElement === filters, 'filter Escape lost focus')
                const columns = control('estimate-columns')
                const first = find('.estimate-directory th:nth-child(2)')
                const chooser = find('.estimate-directory [x-trap="columns"]')
                const actions = chooser.querySelectorAll('button')
                for (const apply of [false, true]) {
                    columns.focus()
                    columns.click()
                    await until(() => visible(chooser), 'column picker did not open')
                    const box = chooser.getBoundingClientRect()
                    assert(box.top >= 0 && box.bottom <= doc.documentElement.clientHeight, 'column actions outside viewport')
                    const list = chooser.firstElementChild
                    assert(list.scrollHeight > list.clientHeight, 'columns should scroll above the footer')
                    list.scrollTop = list.scrollHeight
                    assert(actions[actions.length - 1].getBoundingClientRect().bottom <= box.bottom, 'Done scrolled out of reach')
                    list.scrollTop = 0
                    actions[0].click()
                    actions[actions.length - (apply ? 1 : 2)].click()
                    await until(() => !visible(chooser) && Boolean(visible(first)) !== apply, 'column selection did not apply or cancel')
                }
            }
            control('start-estimate').click()
            await until(() => visible(control('estimate-type')), 'estimate type missing')
            const choices = control('estimate-type').querySelectorAll('button')
            assert(choices[0].innerText.trim() === 'Interior' && choices[1].innerText.trim() === 'Exterior', 'wrong estimate types')
            choices[0].focus()
            choices[0].dispatchEvent(new win.KeyboardEvent('keydown', { key: 'ArrowRight', bubbles: true }))
            await until(() => doc.activeElement === choices[1], 'estimate type arrow key lost focus')
            choices[0].click()
            await until(() => visible(control('quote-template')), 'template missing')
            assert(visible(control('empty-quote')) && control('quote-template').innerText.trim() === 'Bedrooms and hallway', 'wrong template choices')
            const dialog = find('dialog[open]')
            assert(dialog.scrollWidth <= dialog.clientWidth, 'creation window clipped')
            if (scenario === 'directory') {
                control('empty-quote').click()
                await until(() => visible(find('[data-test^="estimate-lead-"]')), 'no eligible booked lead')
                assert(dialog.scrollWidth <= dialog.clientWidth, 'booked lead picker clipped')
            }
        } else if (scenario === 'customer') {
            assert(!control('back-to-estimate') && !control('finish-presentation'), 'staff controls in customer view')
            const sections = control('customer-sections')
            assert(Boolean(visible(sections)) === (Number(frame.width) >= 1350), 'wrong customer navigation')
            if (visible(sections)) {
                sections.querySelector('[href="#estimate-terms"]').click()
                await until(() => sections.querySelector('[aria-current]')?.hash === '#estimate-terms', 'terms did not become current')
                await until(() => find('#estimate-terms').getBoundingClientRect().top < win.innerHeight, 'terms did not scroll into view')
                win.scrollTo(0, 0)
                win.dispatchEvent(new win.Event('scroll'))
                await until(() => sections.querySelector('[aria-current]')?.hash === '#estimate', 'section did not follow manual scrolling')
                sections.querySelector('[href="#estimate-terms"]').click()
                await until(() => find('#estimate-terms').getBoundingClientRect().top < win.innerHeight, 'terms did not reopen')
                sections.querySelector('[href="#estimate"]').click()
                await until(() => sections.querySelector('[aria-current]')?.hash === '#estimate', 'estimate did not become current')
            }
            const accept = find('[data-test^="accept-"]')
            accept.focus()
            accept.click()
            await until(() => visible(control('review-options')), 'accept did not open the options review')
            await until(() => doc.activeElement === control('cancel-review'), 'review did not start on Close')
            const dialog = find('dialog[open]')
            assert(dialog.scrollWidth <= dialog.clientWidth, 'options review clipped')
            control('review-extra').click()
            await until(() => control('review-total').innerText === '$1,299.00', 'review price did not change')
            assert(control('review-extra').getAttribute('aria-pressed') === 'true', 'chosen option is not announced')
            assert(control('preview-total').innerText === '$1,009.00', 'underlying price changed')
            const phone = Number(frame.width) < 640
            if (phone) {
                assert(visible(control('phone-review')) && !visible(control('accept-sign')), 'missing phone review step')
                control('phone-review').click()
                await until(() => visible(control('phone-back')) && visible(control('accept-sign')), 'no phone breakdown')
                control('phone-back').click()
                await until(() => visible(control('review-extra')) && visible(control('phone-review')), 'options did not reopen')
                assert(control('review-total').innerText === '$1,299.00', 'phone back reset price')
                control('phone-review').click()
                await until(() => visible(control('review-breakdown')), 'missing breakdown details')
            }
            control('review-breakdown').click()
            await until(() => visible(control('review-added')), 'options breakdown did not expand')
            control('accept-sign').click()
            await until(() => visible(control('signature-pad')), 'accept did not open the agreement')
            assert(visible(control('signer-agrees')) && visible(control('sign-agreement')), 'missing agreement controls')
            assert(control('sign-agreement').disabled && control('clear-signature').disabled, 'blank form permits signing')
            assert(control('signature-price').innerText === '$1,299.00', 'wrong final price')
            await until(() => doc.activeElement === control('cancel-accept'), 'signature did not focus Close')
            control('method-draw').focus()
            control('method-draw').dispatchEvent(new win.KeyboardEvent('keydown', { key: 'ArrowRight', bubbles: true }))
            await until(() => doc.activeElement === control('method-type'), 'keyboard could not reach Type')
            control('method-type').click()
            await until(() => visible(control('typed-name')) && !visible(control('signature-pad')), 'type did not replace drawing')
            const name = control('typed-name')
            await until(() => doc.activeElement === name, 'type did not focus the name')
            name.value = '123'
            name.dispatchEvent(new win.Event('input', { bubbles: true }))
            control('signer-agrees').click()
            await until(() => control('signer-agrees').checked, 'consent did not toggle')
            assert(control('sign-agreement').disabled, 'numeric name enabled signing')
            control('signer-agrees').click()
            name.value = 'Test Homeowner'
            name.dispatchEvent(new win.Event('input', { bubbles: true }))
            assert(control('sign-agreement').disabled, 'name alone enabled acceptance')
            control('signer-agrees').click()
            await until(() => !control('sign-agreement').disabled, 'consented typed name could not sign')
            control('clear-signature').click()
            await until(() => name.value === '' && control('sign-agreement').disabled, 'clear did not remove the typed signature')
            await until(() => doc.activeElement === name, 'clear did not refocus the name')
            control('method-draw').click()
            await until(() => visible(control('signature-pad')), 'draw did not restore the canvas')
            control('accept-details').querySelector('summary').click()
            await until(() => visible(control('agreement-deposit')), 'agreement terms did not expand')
            assert(dialog.scrollWidth <= dialog.clientWidth && doc.documentElement.scrollWidth <= Number(frame.width), 'agreement overflow')
            control('return-signature').click()
            await until(() => !control('accept-details').open && doc.activeElement === control('accept-details').querySelector('summary'), 'terms did not return to the signature form')
            assert(control('signature-price').innerText === '$1,299.00' && control('sign-agreement').disabled, 'reading terms changed the offer or accepted it')
            control('back-accept').click()
            await until(() => visible(control('review-options')), 'back did not reopen options')
            assert(control('review-total').innerText === '$1,299.00', 'back lost the selected doors')
            await until(() => visible(control('review-added')) && doc.activeElement === control('cancel-review'), 'back lost breakdown or focus')
            if (phone) {
                dialog.requestClose()
            } else {
                control('cancel-review').click()
            }
            await until(() => !find('dialog[open]') && !control('signature-pad'), 'cancel left agreement open')
            assert(doc.activeElement === accept, 'accept did not regain focus')
            const desktop = visible(sections)
            const menu = control(desktop ? 'guest-more' : 'preview-menu')
            menu.focus()
            menu.click()
            if (!desktop) {
                await until(() => visible(control('guest-more-mobile')), 'missing More')
                control('guest-more-mobile').click()
            }
            const suffix = desktop ? '' : '-mobile'
            const decline = control('guest-decline' + suffix)
            await until(() => visible(decline) && visible(control('guest-print' + suffix)) && visible(control('guest-download' + suffix)), 'missing customer menu actions')
            decline.focus()
            decline.click()
            const cancel = find('[data-modal="decline-estimate"] button[autofocus]')
            await until(() => visible(cancel) && doc.activeElement === cancel, 'decline did not focus Cancel')
            const reason = control('decline-reason')
            assert(visible(reason) && !reason.required && reason.maxLength === 1000, 'decline reason missing or required')
            cancel.click()
            await until(() => !find('[data-modal="decline-estimate"]').open, 'decline dialog stayed open')
            await until(() => doc.activeElement === (desktop ? menu : decline), 'decline did not return focus')
        } else if (scenario === 'media' || scenario === 'media-empty') {
            control('add-media').click()
            await until(() => visible(control('estimate-upload')), 'upload did not open')
            const dialog = find('dialog[open]')
            assert(dialog.scrollWidth <= dialog.clientWidth && control('estimate-upload').multiple, 'file upload clipped')
            if (scenario === 'media-empty') {
                assert(doc.documentElement.scrollWidth <= Number(frame.width), 'overflow on empty upload')
                assert(!control('media-select-all') && !control('media-file-0'), 'unexpected file controls on an empty upload')
                return
            }
            const audience = (customer, crew) => until(() =>
                control('media-customer').getAttribute('aria-pressed') === String(customer)
                && control('media-crew').getAttribute('aria-pressed') === String(crew),
                'wrong media visibility for selected file')
            await audience(false, false)
            const fileTitle = control('media-title-0')
            const fileDescription = control('media-description-0')
            assert(visible(fileTitle) && visible(fileDescription) && fileTitle.placeholder === 'first.pdf', 'file caption inputs missing')
            fileTitle.value = 'Bedroom colors'
            fileTitle.dispatchEvent(new win.Event('input', { bubbles: true }))
            fileDescription.value = 'Choose from page 2'
            fileDescription.dispatchEvent(new win.Event('input', { bubbles: true }))
            await until(() => control('media-file-0').innerText.includes('Bedroom colors'), 'file title did not update')
            control('media-customer').click()
            await audience(true, false)
            control('media-crew').click()
            await audience(true, true)
            control('media-file-1').click()
            await audience(false, false)
            assert(control('media-title-1').value === '' && control('media-description-1').value === '', 'file caption leaked between files')
            control('media-file-0').click()
            await audience(true, true)
            assert(fileTitle.value === 'Bedroom colors' && fileDescription.value === 'Choose from page 2', 'file caption was lost')
            control('media-customer').click()
            await audience(false, true)
            control('media-crew').click()
            await audience(false, false)
            control('media-customer').click()
            await audience(true, false)
            control('media-select-all').click()
            await audience('mixed', false)
            control('media-crew').click()
            await audience('mixed', true)
            await until(() => visible(control('media-summary')) && control('media-summary').innerText.includes('Estimate and Work Order')
                && control('media-summary').innerText.includes('second.pdf'), 'selected file destinations not listed')
            control('media-file-1').click()
            await audience(false, true)
            control('media-file-0').click()
            await audience(true, true)
            control('media-select-all').click()
            await audience('mixed', true)
            control('media-crew').click()
            await audience('mixed', false)
            control('media-customer').click()
            await audience(true, false)
            control('media-select-all').click()
            control('media-file-1').click()
            await audience(true, false)
        } else if (scenario === 'send') {
            control('open-email').click()
            await until(() => visible(control('estimate-composer')), 'send did not open')
            const dialog = find('dialog[open]')
            assert(visible(control('send-estimate')) && !control('send-estimate').disabled, 'send action unavailable')
            assert(dialog.scrollWidth <= dialog.clientWidth && control('email-recipient').innerText === 'homeowner@example.org', 'composer clipped or wrong address')
            control('choose-email-recipient').click()
            await until(() => visible(control('estimate-contact-query')), 'To did not open the contact picker')
            const picker = control('estimate-contact-query').closest('dialog')
            await until(() => doc.activeElement === control('estimate-contact-query'), 'search did not receive focus')
            finishDialogTransitions(dialog, picker)
            const recipient = control('choose-email-recipient').getBoundingClientRect()
            const panel = picker.getBoundingClientRect()
            assert(panel.right <= win.innerWidth && panel.bottom <= win.innerHeight && picker.scrollWidth <= picker.clientWidth, 'recipient search clipped')
            if (win.innerWidth >= 768 && win.CSS.supports('position-anchor', '--recipient')) {
                assert(Math.abs(panel.top - recipient.bottom) < 3 && Math.abs(panel.left - recipient.left) < 3, 'recipient search detached from To ' + panel.top + '/' + recipient.bottom)
            }
            let closed = false
            picker.addEventListener('close', () => { closed = true }, { once: true })
            picker.requestClose()
            await until(() => closed, 'recipient picker did not close')
            await until(() => !control('estimate-contact-query') && dialog.open && doc.activeElement === control('choose-email-recipient'), 'picker did not return to To')
            const editor = control('rich-estimateMessage')
            const field = editor.querySelector('[contenteditable]')
            await until(() => field.innerText.includes('Best regards'), 'message not populated')
            field.focus()
            const range = doc.createRange()
            range.selectNodeContents(field)
            win.getSelection().removeAllRanges()
            win.getSelection().addRange(range)
            doc.execCommand('insertText', false, 'Review the walls')
            win.getSelection().selectAllChildren(field)
            field.dispatchEvent(new win.MouseEvent('mouseup', { bubbles: true }))
            editor.querySelector('[aria-label="Bold"]').click()
            assert(field.querySelector('b,strong')?.innerText === 'Review the walls', 'formatting lost')
            const openLink = () => field.dispatchEvent(new win.KeyboardEvent('keydown', { key: 'k', ctrlKey: true, bubbles: true }))
            const link = editor.querySelector('[aria-label="Link address"]')
            win.getSelection().selectAllChildren(field)
            openLink()
            await until(() => visible(link), 'link shortcut did not open')
            await until(() => doc.activeElement === link, 'link shortcut lost focus from ' + doc.activeElement?.tagName)
            assert(link.closest('.estimate-editor-bar') && editor.scrollWidth <= editor.clientWidth, 'inline link editor clipped')
            if (win.CSS.highlights) assert(win.CSS.highlights.has('estimate-link'), 'link lost the visible selection')
            link.value = 'https://example.org/walls'
            link.dispatchEvent(new win.Event('input', { bubbles: true }))
            link.dispatchEvent(new win.KeyboardEvent('keydown', { key: 'Enter', bubbles: true }))
            await until(() => field.querySelector('a')?.innerText === 'Review the walls', 'link text lost')
            assert(!win.CSS.highlights?.has('estimate-link'), 'temporary link highlight persisted')
            win.getSelection().collapse(field.querySelector('a').firstChild, 1)
            openLink()
            await until(() => doc.activeElement === link && link.value === 'https://example.org/walls', 'existing link did not reopen')
            link.parentElement.querySelector('[aria-label="Remove link"]').click()
            await until(() => !field.querySelector('a') && field.innerText.includes('Review the walls'), 'unlink lost text')
            win.getSelection().collapseToEnd()
            field.dispatchEvent(new win.MouseEvent('mouseup', { bubbles: true }))
            control('insert-placeholder').click()
            const number = control('email-placeholder-0')
            await until(() => visible(number), 'placeholder choices missing')
            number.click()
            await until(() => field.innerText.includes('Review the walls' + number.dataset.placeholder), 'placeholder not inserted')
            control('email-preview').click()
            await until(() => visible(control('exit-email-preview')), 'email preview did not open')
            await until(() => find('dialog[open] iframe[title="Customer estimate"]')?.src.includes('composer=1'), 'missing customer preview')
            control('exit-email-preview').click()
            await until(() => dialog.open && !control('exit-email-preview').closest('dialog').open, 'preview did not return to the composer')
            assert(field.innerText.includes('Review the walls'), 'preview lost draft text')
        } else if (scenario === 'template') {
            control('action-list').click()
            await until(() => visible(control('template-action')) && visible(control('menu-preview')), 'missing template or preview action')
            control('template-action').click()
            await until(() => visible(control('confirm-save-estimate-template')), 'template window did not open')
            const dialog = find('dialog[open]')
            assert(dialog.innerText.includes('Edit Template') && dialog.innerText.includes('Label') && dialog.innerText.includes('Estimate Types') && dialog.scrollWidth <= dialog.clientWidth, 'template form clipped')
        } else if (scenario === 'swap') {
            control('swap-products').click()
            await until(() => visible(control('swap-source')), 'swap did not open')
            const dialog = find('dialog[open]')
            assert(doc.activeElement === dialog.querySelector('button[autofocus]'), 'focus did not start on Cancel')
            assert(control('confirm-product-swap').disabled, 'empty swap can submit')
            const source = control('swap-source')
            source.selectedIndex = 1
            source.dispatchEvent(new win.Event('change', { bubbles: true }))
            await until(() => dialog.innerText.includes('1 surface will change'), 'swap review missing')
            assert(!control('swap-replacement').disabled, 'replacement disabled after source selected')
            control('add-product-swap').click()
            await until(() => dialog.querySelectorAll('[data-test="swap-source"]').length === 2, 'second swap missing')
            assert(control('swap-source').selectedIndex === 1, 'first swap lost')
            assert(control('add-product-swap').disabled && dialog.scrollWidth <= dialog.clientWidth, 'too many swaps or clipped fields')
        } else if (scenario === 'quantity') {
            find('[data-test^="open-area-"]').click()
            await until(() => visible(control('room-add-option')), 'missing optional substrate')
            control('room-add-option').click()
            await until(() => visible(control('surface-all-rates')), 'missing rate picker')
            control('surface-all-rates').click()
            const rate = () => control('surface-rate').querySelector('button')
            await until(() => visible(rate()), 'no door rate')
            rate().click()
            await until(() => visible(control('rate-quantity')), 'quantity not shown')
            await until(() => doc.activeElement === control('rate-quantity'), 'quantity not focused')
            assert(rate().getAttribute('aria-pressed') === 'true' && win.getComputedStyle(rate().querySelector('span.block')).color === win.getComputedStyle(rate()).color, 'selected rate label unreadable')
            rate().click()
            await until(() => !visible(control('rate-quantity')) && visible(rate()), 'could not return to rates')
            rate().click()
            await until(() => visible(control('rate-quantity')) && doc.activeElement === control('rate-quantity'), 'same rate did not reopen')
            control('rate-quantity').value = '2'
            control('rate-quantity').dispatchEvent(new win.Event('input', { bubbles: true }))
            control('rate-done').click()
            await until(() => visible(control('room-overview')) && control('room-overview').innerText.includes('Door rate'), 'doors not staged')
            assert(control('room-overview').innerText.includes('$1,009.00'), 'option changed the base price')
        } else if (scenario === 'room') {
            find('[data-test^="open-area-"]').click()
            await until(() => visible(control('room-overview')), 'room window did not open')
            assert(visible(control('room-add-option')) && visible(control('room-add-substrate')), 'missing substrate choices')
            assert(control('room-overview').innerText.includes('$1,009.00'), 'room amount missing')
            const dialog = find('dialog[open]')
            if (Number(frame.width) <= 960) {
                const details = dialog.querySelector('.room-breakdown')
                assert(visible(details), 'breakdown missing')
                details.querySelector('summary').click()
                assert(details.innerText.includes('$900.00') && details.innerText.includes('$109.00'), 'wrong breakdown')
            }
            assert(dialog.offsetWidth <= Number(frame.width) && dialog.scrollWidth <= dialog.clientWidth, 'room window clipped')
            control('edit-room-details').click()
            const description = () => control('rich-areaForm.description').querySelector('[contenteditable]')
            await until(() => visible(description()) && description().innerText.includes('Paint walls'), 'missing generated area description')
            description().textContent = 'Different work'
            description().dispatchEvent(new win.InputEvent('input', { bubbles: true }))
            control('reset-description').click()
            assert(description().innerText === 'Paint walls' && visible(control('area-next')), 'area reset failed')
        } else if (scenario === 'estimate') {
            if (Number(frame.width) >= 1024) {
                const rail = control('toggle-navigation')
                const links = find('#desktop-navigation nav')
                const expanded = links.clientWidth
                rail.click()
                await until(() => links.clientWidth < expanded && rail.getAttribute('aria-expanded') === 'false', 'navigation did not collapse')
                assert(visible(links.querySelector('[data-estimates-link][aria-current] svg')), 'compact rail lost Estimates')
                rail.click()
                await until(() => links.clientWidth === expanded, 'navigation did not expand')
            }
            assert(Boolean(visible(control('document-switcher'))) === (Number(frame.width) < 1024), 'wrong switcher')
            if (Number(frame.width) >= 1280) {
                const statuses = control('status-menu-document')
                control('status-document').click()
                await until(() => visible(statuses), 'status menu did not open')
                const items = Array.from(statuses.querySelectorAll('[data-flux-menu-item]'))
                assert(items.map(item => item.innerText.trim()).join('|') === 'Draft|Sent|On Hold|Viewed|Accepted|Declined|Invoiced', 'wrong status choices')
                assert(items[0].getAttribute('aria-current') === 'true' && items[5].title.includes('open estimate'), 'current or unavailable status not explained')
                items[2].click()
                await until(() => visible(find('dialog[data-modal="estimate-hold"][open]')), 'On Hold bypassed the required visit')
                find('dialog[open]').requestClose()
                await until(() => !find('dialog[open]'), 'hold dialog did not close')
                control('status-details').click()
                const sidebar = control('status-menu-details')
                await until(() => visible(sidebar), 'sidebar status did not open')
                sidebar.querySelectorAll('[data-flux-menu-item]')[3].click()
                await until(() => doc.activeElement?.innerText?.trim() === 'Activity', 'Viewed did not focus activity')
                control('expand-activity').click()
                await until(() => visible(find('dialog[data-modal="estimate-activity"][open]')), 'activity did not expand')
                assert(find('dialog[open]').innerText.includes('Created'), 'expanded activity lost timeline')
                find('dialog[open]').requestClose()
                await until(() => !find('dialog[open]'), 'activity panel did not close')
                control('settings-button').click()
                await until(() => visible(control('status-settings')), 'settings lost status control')
                const searchSettings = control('estimate-settings').querySelector('[aria-label="Search settings"]')
                searchSettings.click()
                const settingsQuery = control('estimate-settings').querySelector('input[type="search"]')
                await until(() => visible(settingsQuery), 'settings search unavailable')
                settingsQuery.dispatchEvent(new win.KeyboardEvent('keydown', { key: 'Escape', bubbles: true }))
                await until(() => !visible(settingsQuery) && doc.activeElement === searchSettings, 'settings search Escape lost focus')
                control('status-settings').click()
                const menu = control('status-menu-settings')
                await until(() => visible(menu), 'settings status menu did not open')
                menu.querySelectorAll('[data-flux-menu-item]')[3].click()
                await until(() => visible(find('dialog[open][data-modal="estimate-activity"]')), 'settings Viewed did not open Activity')
                find('dialog[open][data-modal="estimate-activity"]').requestClose()
                await until(() => visible(control('status-settings')), 'closing Activity lost settings')
                control('estimate-settings').closest('dialog').requestClose()
                await until(() => !find('dialog[open]'), 'settings did not close')
            }
            control('contact-document').click()
            const contactMenu = control('contact-document').parentElement.querySelector('[data-flux-menu]')
            await until(() => visible(contactMenu), 'contact actions did not open')
            assert(visible(control('edit-estimate-contact')) && visible(control('pick-estimate-contact')), 'missing contact shortcuts')
            control('edit-estimate-contact').click()
            await until(() => visible(control('estimate-contact-first')), 'contact editor did not open')
            await until(() => doc.activeElement === control('estimate-contact-first'), 'contact editor did not focus first name')
            assert(control('use-contact-recipient').getAttribute('aria-checked') !== 'true', 'recipient change must be opt-in')
            assert(visible(control('cancel-contact')), 'contact editor footer inaccessible')
            control('cancel-contact').click()
            await until(() => !find('dialog[open]'), 'contact editor did not close')
            await until(() => !control('estimate-contact-first'), 'contact editor did not clear')
            await until(() => doc.activeElement === control('contact-document'), 'contact editor did not restore focus')
            control('quick-add').click()
            await until(() => visible(control('quick-item')) && visible(control('quick-option')), 'quick add did not open')
            assert(control('quick-item').getAttribute('wire:click') === 'chooseItem(false)' && control('quick-option').getAttribute('wire:click') === 'chooseItem(true)', 'wrong quick add target')
            control('quick-add').click()
            if (Number(frame.width) < 1024) {
                const add = find('.quote-tools button')
                assert(visible(add) && add.getBoundingClientRect().left >= control('toggle-details').getBoundingClientRect().right, 'add button displaced')
            }
            control('select-included').click()
            await until(() => visible(find('[data-test="included-work"] input[value]')) && find('[data-test="included-work"] input[value]').checked, 'select all failed')
            control('select-included').click()
            assert(visible(control('open-email')) && visible(control('add-option')), 'missing estimate actions')
            if (Number(frame.width) < 1280) {
                const details = control('toggle-details')
                assert(visible(details), 'no details shortcut')
                details.click()
                await until(() => visible(find('#estimate-details')), 'missing tablet details')
                details.click()
                await until(() => !visible(find('#estimate-details')), 'details did not close')
            }
            const optional = find('[data-test="estimate-extras"] input[value]')
            control('select-optional').click()
            await until(() => optional.checked, 'selecting all options failed')
            assert(!control('select-included').checked, 'selecting options also selected included work')
            const bar = control('selection-bar')
            await until(() => visible(bar) && bar.innerText.includes('Move to Added Options'), 'selection actions missing')
            assert(visible(control('swap-selected-products')) && control('swap-selected-products').getAttribute('wire:click') === 'openProductSwap(true)', 'selected swap lost its scope')
            if (Number(frame.width) === 320) {
                const more = bar.querySelector('button.selection-scroll[aria-label="More actions"]')
                const earlier = bar.querySelector('button.selection-scroll[aria-label="Earlier actions"]')
                const strip = control('swap-selected-products').parentElement
                await until(() => visible(more) && !more.disabled, 'more actions unreachable')
                more.click()
                await until(() => strip.scrollLeft > 1 && !earlier.disabled, 'selection did not scroll')
                earlier.click()
                await until(() => strip.scrollLeft <= 1 && earlier.disabled && !more.disabled, 'selection did not scroll back')
            }
            assert(Math.abs(bar.getBoundingClientRect().bottom - win.innerHeight) < 2 && !bar.innerText.includes('Make Option'), 'wrong option toolbar')
            control('deselect-work').click()
            await until(() => !optional.checked && !visible(bar), 'clearing options failed')
            control('toggle-options').click()
            await until(() => !visible(optional) && !visible(control('add-option')), 'options did not collapse')
            control('toggle-options').click()
            await until(() => visible(optional) && visible(control('add-option')), 'options did not reopen')
            control('add-option').click()
            await until(() => visible(control('add-area')) && visible(control('add-line-item')), 'missing option chooser')
            assert(find('dialog[open]').innerText.includes('Create Area or Line Item') &&
                control('add-area').getAttribute('wire:click') === 'newArea(true)' &&
                control('add-line-item').getAttribute('wire:click') === 'newLineItem(true)', 'opening a regular item instead of an option')
            control('add-area').click()
            await until(() => visible(control('area-template')), 'area templates did not open')
            control('area-template').querySelector('button').click()
            await until(() => visible(control('area-name')), 'custom area did not open')
            assert(['width', 'length', 'height'].map(field => control('area-' + field).value).join(',') === '12,15,8', 'wrong starting dimensions')
            await until(() => doc.activeElement === control('area-name'), 'area name did not focus')
            if (Number(frame.width) >= 1280) assert(control('area-name').closest('dialog').offsetWidth >= 1200, 'area details too narrow')
        } else {
            control('preview-menu').click()
            await until(() => visible(control('preview-navigation')), 'missing navigation drawer')
            const terms = control('preview-navigation').querySelector('a[href="#estimate-terms"]')
            assert(find(terms.hash), 'terms destination missing')
            terms.click()
            await until(() => !control('preview-navigation').closest('dialog').open, 'terms drawer still open')
            assert(win.location.hash === '#estimate-terms', 'terms were not selected')
            const link = control('agreement-toc').querySelector('a')
            link.scrollIntoView({ block: 'center' })
            assert(find('.quote-preview header').getBoundingClientRect().top === 0, 'preview header scrolled away')
            assert(link.getBoundingClientRect().top > find('.quote-preview header').getBoundingClientRect().bottom &&
                link.getBoundingClientRect().bottom < control('back-to-estimate').getBoundingClientRect().top, 'agreement link obstructed')
            control('items-optional').scrollIntoView({ block: 'center' })
            assert(visible(control('items-optional')) && control('preview-total').innerText === '$1,009.00', 'incorrect base price')
            control('items-optional').querySelector('button').click()
            await until(() => control('preview-total').innerText === '$1,299.00', 'preview total not updated')
            assert(control('agreement-lines').innerText.includes('$1,299.00'), 'agreement total did not update')
            assert(visible(control('items-added')), 'missing added work')
            await until(() => doc.activeElement === control('items-added').querySelector('button'), 'added option lost focus')
            control('items-added').querySelector('button').click()
            await until(() => control('preview-total').innerText === '$1,009.00', 'removing did not restore price')
            assert(visible(control('items-optional')) && !control('items-added'), 'extra did not return to options')
            await until(() => doc.activeElement === control('items-optional').querySelector('button'), 'removed option lost focus')
        }
        assert(doc.documentElement.scrollWidth <= Number(frame.width), 'overflow after changing work')
        return
    }
    const account = control('user-menu-button')
    assert(visible(account) && account.getBoundingClientRect().right <= Number(frame.width), 'account menu clipped')

    if (scenario === 'leads') {
        const link = find('main a[href^="' + fixtures.inquiry + '?"]')
        assert(visible(link) && link.innerText.includes('Maya Patel'), 'missing inquiry link')
        const mobile = Number(frame.width) < 1024
        if (mobile) {
            find('[aria-controls="mobile-navigation"]').click()
            await until(() => visible(find('#mobile-navigation nav')), 'mobile menu did not open')
        }
        const search = find((mobile ? '#mobile-navigation' : 'header') + ' form[role="search"]')
        assert(visible(search) && search.action === fixtures.list, 'lead search unavailable')
        assert(search.elements.view.value === 'all' && visible(search.elements.search), 'wrong search scope')
        return
    }

    if (scenario === 'job-tools') {
        const tools = find('nav[aria-label="Job tools"]')
        const current = tools.querySelector('[aria-current="page"]')
        assert(visible(current) && current.innerText.toLowerCase().includes(fixtures.panel), 'wrong job tool')
        assert(control('selected-work-number').innerText.includes('Job #' + fixtures.job), 'wrong job')
        assert(visible(find('nav[aria-label="Job stages"]')) && !control('project-path'), 'expected one customer timeline')
        assert(visible(find('#project-step-' + fixtures.panel)), 'requested panel missing')
        assert([...tools.querySelectorAll('a')].every(a => visible(a) && a.getBoundingClientRect().right <= Number(frame.width)), 'job tools clipped')
        return
    }

    if (scenario === 'deposit') {
        const home = [...control('customer-journey').querySelectorAll('a')].find(a => a.href === fixtures.home)
        const stages = find('nav[aria-label="Job stages"]')
        const record = control('record-deposit-invoice')
        assert(visible(home) && home.innerText.includes('My work today'), 'return to Home missing')
        assert(control('selected-work-number').innerText.includes('Job #' + fixtures.job), 'wrong job')
        assert(visible(stages) && !control('project-path'), 'expected one customer timeline')
        assert(visible(record) && record.closest('#project-step-payments'), 'deposit form unavailable')
        find('#project-step-payments').scrollIntoView({ behavior: 'instant' })
        const box = record.getBoundingClientRect()
        assert(box.left >= 0 && box.right <= Number(frame.width), 'deposit action clipped')
        return
    }

    if (scenario === 'handoff') {
        const job = control('handoff-project')
        const home = [...control('project-handoff-form').querySelectorAll('a')].find(a => a.href === fixtures.home)
        assert(visible(job) && job.innerText.includes('Job #' + fixtures.job), 'job number missing')
        assert(visible(home) && home.innerText.includes('My work today'), 'return to Home missing')
        const scope = control('handoff-includedScope')
        assert(visible(scope) && scope.value === 'All four sides.', 'draft missing')
        return
    }

    function checkTabWrap(dialog) {
        const stops = [...dialog.querySelectorAll('a[href], button:enabled')].filter(visible)
        const tab = shiftKey => doc.activeElement.dispatchEvent(new win.KeyboardEvent('keydown', {
            key: 'Tab', bubbles: true, cancelable: true, shiftKey,
        }))
        stops[0].focus()
        tab(true)
        assert(doc.activeElement === stops.at(-1), 'Shift+Tab escaped')
        tab(false)
        assert(doc.activeElement === stops[0], 'Tab escaped')
    }
    if (Number(frame.width) === 320) {
        const trigger = find('[aria-controls="mobile-navigation"]')
        trigger.focus()
        trigger.click()
        const menu = find('#mobile-navigation')
        assert(menu.open && menu.contains(doc.activeElement), 'mobile menu focus')
        checkTabWrap(menu)
        menu.querySelector('[aria-label="Close menu"]').click()
        assert(!menu.open && doc.activeElement === trigger, 'menu focus return')
    }

    win.fetch = async (_, options) => {
        const method = JSON.parse(options.body).components[0].calls[0].method
        if (!Object.hasOwn(fixtures, method)) throw new Error('unexpected action')
        return win.Response.json(fixtures[method])
    }
    if (scenario === 'intake' && Number(frame.width) === 768) {
        const button = control('address-manual')
        button.focus()
        button.click()
        await until(() => doc.activeElement.id === 'lead-addressLine1', 'focus lost switching to manual entry')
    }
    if (scenario === 'intake' && Number(frame.width) === 1280) {
        const services = control('lead-services').querySelectorAll('input[type=checkbox]')
        // Chrome's dump-dom virtual clock advances timers but can stop painting.
        // Give the picker its next Alpine update without measuring frame times.
        win.requestAnimationFrame = callback => win.setTimeout(() => callback(win.performance.now()), 16)
        services[0].click()
        await win.Alpine.nextTick()
        services[1].click()
        const choices = () => [...control('lead-services').querySelectorAll('input[type=radio]')].filter(visible)
        await until(() => choices().length === 2, 'missing primary service choices')
        const [first, second] = choices()
        first.click()
        second.click()
        assert(second.checked && !first.checked && first.name && first.name === second.name, 'radio group split')
        assert(win.getComputedStyle(second.nextElementSibling, '::after').content !== 'none', 'selection relies on color')
    }
    if (Number(frame.width) !== 390) return
    if (scenario === 'intake') {
        control('save-lead').click()
        const summary = () => control('form-errors')
        await until(() => summary() && doc.activeElement === summary(), 'summary did not receive focus')
        const bounds = summary().getBoundingClientRect()
        assert(bounds.top >= 0 && bounds.bottom < win.innerHeight, 'errors hidden')
        const links = summary().querySelectorAll('a')
        assert(links.length === 4, 'missing required field links')
        for (const link of links) {
            link.click()
            assert(find(link.hash)?.contains(doc.activeElement), 'wrong focus for ' + link.hash)
            const rect = doc.activeElement.getBoundingClientRect()
            assert(rect.top >= 0 && rect.bottom < control('save-lead').getBoundingClientRect().top, 'focus obscured')
        }
    } else {
        for (const close of ['cancel', 'requestClose']) {
            const trigger = () => control('unlink-customer')
            trigger().focus()
            trigger().click()
            const opened = () => find('dialog[open]')
            await until(() => opened(), 'confirmation did not open')
            const dialog = opened()
            const cancel = dialog.querySelector('button[autofocus]')
            assert(doc.activeElement === cancel && cancel.innerText.trim() === 'Cancel', 'unsafe initial focus')
            checkTabWrap(dialog)
            if (close === 'cancel') cancel.click()
            else dialog.requestClose()
            await until(() => !dialog.open && doc.activeElement === trigger(), 'focus lost after ' + close)
        }
    }
}

// Native dialog close events run on a rendering frame. With virtual time,
// Chrome can exhaust the entire polling budget before that frame arrives.
// Read only the offline page's completion marker, never the browser log.
async function checkWithRealTime(args, file) {
    const chrome = spawn(process.argv[2], [...args, '--enable-logging=stderr', url(file)], {
        stdio: ['ignore', 'ignore', 'pipe'], windowsHide: true, timeout: 30000,
    })
    const exited = once(chrome, 'close')
    try {
        for await (const line of createInterface({ input: chrome.stderr })) {
            const result = line.match(/BACKOFFICE_RESULT:([^"]{1,180})"/)
            if (result) return result[1]
        }
        throw new Error('Chrome did not report the rendered page result')
    } finally {
        chrome.kill()
        await exited
    }
}

const root = realpathSync(tmpdir())
const folder = mkdtempSync(join(root, 'backoffice-page-'))
try {
    const widths = scenario === 'customer' ? [320, 390, 768, 1280, 1440] : [320, 390, 768, 1280]
    const frames = widths.map(width =>
        '<iframe style="position:fixed;inset:0;border:none" width="' + width + '" height="844" srcdoc="' + page.replaceAll('&', '&amp;').replaceAll('"', '&quot;') + '"></iframe>')
    const realTime = ['send', 'reschedule', 'assignment', 'receivables'].includes(scenario)
    const data = JSON.stringify(fixtures).replaceAll('<', '\\u003c')
    const script = 'window.onload = async () => { try { for (const frame of document.querySelectorAll("iframe")) ' +
        'await (' + check + ')(frame, "' + scenario + '", ' + data + '); document.body.innerText = "passed" ' +
        '} catch(error) { document.body.innerText = error.message } ' +
        (realTime ? 'console.info("BACKOFFICE_RESULT:" + document.body.innerText)' : '') + ' }'
    const file = join(folder, 'test.html')
    writeFileSync(file, '<!doctype html><body>' + frames.join('') + '<script>' + script + '</script></body>')
    writeFileSync(join(folder, 'app.css'), css)
    const args = ['--headless', '--disable-background-networking', '--no-first-run',
        '--disable-sync', '--hide-scrollbars', '--user-data-dir=' + join(folder, 'profile'),
        '--window-size=1400,900']
    if (realTime) {
        console.log(await checkWithRealTime(args, file))
    } else {
        const budget = ['customer', 'directory', 'estimate'].includes(scenario) ? 9500 : 4500
        const result = execFileSync(process.argv[2], [...args, '--virtual-time-budget=' + budget, '--dump-dom', url(file)],
            { encoding: 'utf8', maxBuffer: 10_000_000, timeout: 30000, stdio: ['ignore', 'pipe', 'ignore'] })
        // Never print a full DOM or snapshot when the renderer fails.
        console.log(result.match(/<body>([^<]{1,180})<\/body>/)?.[1] ?? 'renderer did not finish')
    }
} finally {
    if (dirname(folder) !== root || realpathSync(folder) !== folder) throw new Error('Unexpected temporary directory')
    rmSync(folder, { recursive: true, force: true, maxRetries: 5 })
}
