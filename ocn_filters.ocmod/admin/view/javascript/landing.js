(() => {
  const editor = document.querySelector('#ocf-pages')
  if (!editor) return
  const dialog = editor.closest('dialog')
  bind(editor)
  if (!dialog) return

  const kit = document[Symbol.for('ocn.kit.ui.1')]
  if (!kit) return
  const context = dialog.querySelector('[data-collection-dialog]')
  const title = dialog.querySelector('header h2')
  const slot = dialog.querySelector('[data-editor-slot]')
  const footer = dialog.querySelector('footer')
  const loading = dialog.querySelector('[data-loading]')
  const status = loading.querySelector('[role=status]')
  const loadingText = status.textContent
  const discard = dialog.querySelector('[data-discard]')
  const continueEdit = discard.querySelector('[data-continue-edit]')
  const createActions = editor.querySelector('.ocf-page-actions')
  let pending, initial, actions, previousFocus
  const snapshot = form => new URLSearchParams(new FormData(form)).toString()

  function restoreEditor() {
    discard.hidden = true
    slot.inert = false
    if (actions) actions.hidden = false
  }
  continueEdit.onclick = () => {
    restoreEditor()
    const target = previousFocus?.isConnected ? previousFocus : slot.querySelector('select')
    target?.focus()
  }
  discard.querySelector('[data-discard-edit]').onclick = () => dialog.close('discard')
  dialog.addEventListener('ocn:dismiss', event => {
    const form = slot.querySelector('form')
    if (!form) return
    if (form.hasAttribute('aria-busy')) return event.preventDefault()
    if (snapshot(form) === initial) return
    event.preventDefault()
    if (!discard.hidden) return
    previousFocus = document.activeElement
    slot.inert = true
    if (actions) actions.hidden = true
    discard.hidden = false
    continueEdit.focus()
  })
  dialog.addEventListener('close', () => {
    if (dialog.open) return
    pending?.abort()
    restoreEditor()
    actions?.remove()
    actions = null
    editor.querySelector('form').append(createActions)
    editor.querySelector('form').reset()
    editor.querySelector('[role=alert]').textContent = ''
    slot.replaceChildren(editor)
    loading.hidden = true
  })

  function show(section) {
    loading.hidden = true
    if (slot.firstElementChild !== section) slot.replaceChildren(section)
    const form = section.querySelector('form')
    initial = snapshot(form)
    actions = section.querySelector('.ocf-page-actions')
    footer.append(actions)
    form.elements.category.focus({preventScroll:true})
    dialog.querySelector('.ocn-ui-body').scrollTop = 0
  }

  for (const link of document.querySelectorAll('[data-new], [data-open-editor]')) {
    link.addEventListener('click', async event => {
      if (!dialog.showModal || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return
      event.preventDefault()
      if (dialog.open) return
      const create = link.hasAttribute('data-new')
      title.textContent = create ? context.dataset.titleNew : context.dataset.titleEdit
      if (!kit.show(dialog, link)) return
      if (create) return show(editor)

      const url = new URL(link.href)
      url.searchParams.set('fragment','editor')
      editor.remove()
      status.textContent = loadingText
      loading.hidden = false
      const controller = new AbortController()
      pending = controller
      try {
        const response = await fetch(url, {signal:controller.signal, redirect:'error'})
        if (!response.ok) throw new Error()
        const html = await response.text()
        if (controller.signal.aborted) return
        const section = new DOMParser().parseFromString(html,'text/html').querySelector('#ocf-pages')
        if (section?.querySelector('[name=id]')?.value !== url.searchParams.get('edit')) throw new Error()
        bind(section)
        show(section)
      } catch {
        if (!controller.signal.aborted) status.textContent = editor.querySelector('form').dataset.failure
      }
    })
  }

  const url = new URL(location.href)
  const result = url.searchParams.has('updated') ? 'updated' : 'created'
  const id = url.searchParams.get(result)
  if (/^[a-f0-9]{16}$/.test(id || '')) {
    const notice = document.querySelector('[data-created]')
    const link = new URL(editor.querySelector('form').dataset.list)
    link.searchParams.set('edit',id)
    if (result === 'updated') notice.querySelector('span').textContent = notice.dataset.updated
    notice.querySelector('a').href = link
    notice.hidden = false
    url.searchParams.delete(result)
    history.replaceState(null,'',url)
  }

  function bind(editor) {
    const form = editor.querySelector('form')
    const actions = editor.querySelector('.ocf-page-actions')
    const alert = form.querySelector('[role=alert]')
    const publish = actions.querySelector('[value=publish]')
    const withdraw = actions.querySelector('[value=withdraw]')
    form.addEventListener('input', () => { publish.hidden = withdraw.hidden = true })
    form.addEventListener('submit', async event => {
      event.preventDefault()
      if (form.hasAttribute('aria-busy')) return
      const request = new FormData(form)
      request.set('operation', event.submitter?.value || 'save')
      request.set('language', form.elements.language.value)
      form.setAttribute('aria-busy', 'true')
      actions.inert = true
      alert.textContent = ''
      try {
        const response = await fetch(form.action, { method: 'POST', body: request })
        const data = await response.json()
        if (!data.success) alert.textContent = data.error?.warning || form.dataset.failure
        else {
          const next = new URL(form.dataset.list)
          if (data.id) next.searchParams.set(dialog ? (request.get('id') ? 'updated' : 'created') : 'edit', data.id)
          location.replace(next)
        }
      } catch {
        alert.textContent = form.dataset.failure
      } finally {
        form.removeAttribute('aria-busy')
        actions.inert = false
        if (alert.textContent) alert.focus()
      }
    })
  }
})()
