(() => {
  const editor = document.querySelector('#ocf-pages')
  const dialog = editor.closest('dialog')
  bind(editor)
  if (!dialog) return

  const loading = dialog.querySelector('[data-loading]')
  const status = loading.querySelector('[role=status]')
  const loadingText = status.textContent
  let trigger, pending, initial
  const snapshot = form => new URLSearchParams(new FormData(form)).toString()

  function close() {
    const form = dialog.querySelector('form')
    if (form?.hasAttribute('aria-busy')) return
    if (form && snapshot(form) !== initial && !window.confirm(dialog.dataset.discard)) return
    pending?.abort()
    dialog.close()
    dialog.querySelector('#ocf-pages')?.remove()
    editor.querySelector('form').reset()
    editor.querySelector('[role=alert]').textContent = ''
    dialog.append(editor)
    loading.hidden = true
    trigger.focus()
  }

  function show(section) {
    loading.hidden = true
    dialog.append(section)
    const form = section.querySelector('form')
    initial = snapshot(form)
    if (!dialog.open) dialog.showModal()
    form.elements.category.focus({preventScroll:true})
    dialog.scrollTop = 0
  }

  dialog.addEventListener('cancel', event => { event.preventDefault(); close() })
  dialog.addEventListener('click', event => {
    if (event.target.closest('[data-cancel]')) close()
  })
  for (const link of document.querySelectorAll('[data-new], [data-open-editor]')) {
    link.addEventListener('click', async event => {
      if (!dialog.showModal || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return
      event.preventDefault()
      if (dialog.open) return
      trigger = link
      if (link.hasAttribute('data-new')) return show(editor)

      const url = new URL(link.href)
      url.searchParams.set('fragment','editor')
      editor.remove()
      status.textContent = loadingText
      loading.hidden = false
      dialog.showModal()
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
    const alert = form.querySelector('[role=alert]')
    const publish = form.querySelector('[value=publish]')
    const withdraw = form.querySelector('[value=withdraw]')
    form.addEventListener('input', () => { publish.hidden = withdraw.hidden = true })
    form.addEventListener('submit', async event => {
      event.preventDefault()
      if (form.hasAttribute('aria-busy')) return
      const request = new FormData(form)
      request.set('operation', event.submitter?.value || 'save')
      request.set('language', form.elements.language.value)
      form.setAttribute('aria-busy', 'true')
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
      }
    })
  }
})()
