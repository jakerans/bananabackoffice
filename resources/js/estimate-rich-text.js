// Native editing keeps browser selection, keyboard shortcuts and undo history.
class EstimateEditor extends HTMLElement {
    static observedAttributes = ['data-content']
    prefix = '<!--estimate-rich-->'
    selection = null
    current = null

    connectedCallback() {
        this.render()
    }

    attributeChangedCallback() {
        this.render()
    }

    get field() {
        return this.querySelector('[contenteditable]')
    }

    render() {
        const field = this.field
        const value = this.getAttribute('data-content') || ''
        if (!field || value === this.current) return
        this.current = value
        this.selection = null

        if (!value.startsWith(this.prefix)) {
            field.textContent = value
            return
        }

        // A Livewire validation response can echo unsaved data. Rebuild the
        // supported text elements before anything joins the active document.
        const template = document.createElement('template')
        template.innerHTML = value.slice(this.prefix.length)
        for (const node of template.content.querySelectorAll('*')) {
            const tag = node.localName
            if (node.namespaceURI !== 'http://www.w3.org/1999/xhtml' ||
                !['b','i','strong','em','u','div','p','br','ol','ul','li','a','span','font'].includes(tag)) {
                node.replaceWith(document.createTextNode(node.textContent))
                continue
            }
            const color = node.style.color || node.getAttribute('color')
            const background = node.style.backgroundColor
            const href = node.getAttribute('href')
            for (const attribute of node.getAttributeNames()) node.removeAttribute(attribute)
            if (tag === 'a' && this.hasAttribute('links') && this.validLink(href)) {
                node.href = href
                node.target = '_blank'
                node.rel = 'noopener noreferrer'
            }
            if (tag === 'span' || tag === 'font') {
                if (color && tag === 'font') node.setAttribute('color', color)
                else if (color) node.style.color = color
                if (background) node.style.backgroundColor = background
            }
        }
        field.replaceChildren(template.content)
    }

    save() {
        const field = this.field
        const value = field.querySelector('b,i,strong,em,u,ol,ul,a,span,font')
            ? this.prefix + field.innerHTML
            : field.innerText
        if (value === this.current) return
        this.current = value
        this.dispatchEvent(new CustomEvent('estimate-edit', { detail: value, bubbles: true }))
    }

    remember() {
        const selection = document.getSelection()
        if (selection?.rangeCount && this.field.contains(selection.getRangeAt(0).commonAncestorContainer)) {
            this.selection = selection.getRangeAt(0).cloneRange()
        }
    }

    restore() {
        const field = this.field
        const saved = this.selection
        field.focus()
        if (saved && field.contains(saved.commonAncestorContainer)) {
            const selection = document.getSelection()
            selection.removeAllRanges()
            selection.addRange(saved)
        }
    }

    command(action, value = null) {
        this.restore()
        document.execCommand(action, false, value)
        this.remember()
        this.save()
    }

    validLink(value) {
        if (!value?.startsWith('https://') || !URL.canParse(value)) return false
        const url = new URL(value)
        return !url.username && !url.password
    }

    addLink(value) {
        if (!this.hasAttribute('links') || !this.validLink(value)) return false
        this.restore()
        if (document.getSelection().isCollapsed) {
            const anchor = document.createElement('a')
            anchor.href = value
            anchor.textContent = value
            this.command('insertHTML', anchor.outerHTML)
        } else {
            this.command('createLink', value)
        }
        return true
    }

    resetText(text = '') {
        this.field.textContent = text
        this.selection = null
        this.save()
        this.field.focus()
    }
}

if (!customElements.get('estimate-editor')) customElements.define('estimate-editor', EstimateEditor)
