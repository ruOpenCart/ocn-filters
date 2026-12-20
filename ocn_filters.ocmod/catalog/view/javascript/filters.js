(() => {
  const root = document.querySelector('[data-ocf]')
  if (!root || root.dataset.ready) return
  const form = root.querySelector('form')
  const dialog = root.querySelector('dialog')
  const open = root.querySelector('.ocf-open')
  if (dialog.showModal) root.dataset.ready = 'true'
  // Both core and AI Simple hide layout columns on phones.
  const column = root.closest('#column-left, #column-right')
  const content = document.getElementById('content')
  if (column && content) {
    const anchor = document.createComment('ocn filters')
    root.before(anchor)
    const place = () => {
      if (getComputedStyle(column).display === 'none') {
        if (column.contains(root)) content.prepend(root)
      } else if (!column.contains(root)) anchor.after(root)
    }
    place()
    window.addEventListener('resize', place)
  }

  let timer, pending
  const original = form.cloneNode(true)

  function stopPreview() {
    clearTimeout(timer)
    pending?.abort()
    form.removeAttribute('aria-busy')
  }

  open.addEventListener('click', () => {
    dialog.append(form)
    dialog.showModal()
  })
  dialog.addEventListener('close', () => {
    stopPreview()
    form.replaceChildren(...original.cloneNode(true).childNodes)
    dialog.after(form)
    open.focus()
  })
  form.addEventListener('click', e => {
    if (e.target.closest('.ocf-close')) dialog.close()
  })

  function destination() {
    const url = new URL(location.href)
    url.hash = ''
    for (const key of [...url.searchParams.keys()]) {
      if (key === 'page' || key.startsWith('ocf_')) url.searchParams.delete(key)
    }
    const params = new FormData(form)
    for (const key of new Set(params.keys())) {
      if (!key.startsWith('ocf_')) continue
      const value = params.getAll(key).filter(Boolean).join(',')
      if (value) url.searchParams.set(key.replace('[]', ''), value)
    }
    return url
  }

  form.addEventListener('submit', e => {
    e.preventDefault()
    stopPreview()
    location.assign(destination())
  })

  // Only the counts are provisional. Applying navigates normally so the URL,
  // browser history, page metadata and both themes use the same server response.
  form.addEventListener('input', () => {
    stopPreview()
    for (const input of form.querySelectorAll('input[type=checkbox]')) input.disabled = false
    for (const el of form.querySelectorAll('[data-total]')) el.textContent = '…'
    timer = setTimeout(async () => {
      pending = new AbortController()
      const { signal } = pending
      form.setAttribute('aria-busy', 'true')
      try {
        const response = await fetch(destination(), { signal })
        if (!response.ok) throw Error()
        const html = await response.text()
        if (signal.aborted) return
        const template = document.createElement('template')
        template.innerHTML = html
        const preview = template.content.querySelector('[data-ocf] form')
        if (!preview) throw Error()
        const total = preview.querySelector('[data-total]').textContent
        for (const el of form.querySelectorAll('[data-total]')) el.textContent = total
        const counts = new Map([...preview.querySelectorAll('input[type=checkbox]')].map(el => [el.name + ':' + el.value, el]))
        for (const input of form.querySelectorAll('input[type=checkbox]')) {
          const next = counts.get(input.name + ':' + input.value)
          if (!next) continue
          input.disabled = !input.checked && next.disabled
          const badge = input.parentNode.querySelector('small')
          if (badge) badge.textContent = next.parentNode.querySelector('small')?.textContent || ''
        }
      } catch {
        if (!signal.aborted) for (const el of form.querySelectorAll('[data-total]')) el.textContent = '—'
      } finally {
        if (!signal.aborted) form.removeAttribute('aria-busy')
      }
    }, 320)
  })
  window.addEventListener('pageshow', e => {
    if (e.persisted) {
      stopPreview()
      if (dialog.open) dialog.close()
      else form.replaceChildren(...original.cloneNode(true).childNodes)
    }
  })
})()
