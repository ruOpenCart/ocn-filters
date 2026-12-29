(() => {
  // Rebind after a storefront replaces its listing without executing scripts.
  let dispose
  // Keep the theme's own navigator in charge when it handles ocf:apply.
  let navigation
  let viewControls
  function enhance(root, options, stopPreview, loading) {
    const page = root.closest('#product-category, #product-search, #product-manufacturer, #product-special')
    if (root.dataset.categoryUrl || !page || page.matches('.ocn-catalogue') || !window.fetch || !window.DOMParser) return null
    const content = page.querySelector('#content')
    if (!content?.querySelector('h1') || !content.querySelector('[data-ocf-end]')) return null
    const status = document.getElementById('ocf-status') || document.createElement('div')
    if (!status.id) {
      status.id = 'ocf-status'
      status.className = 'visually-hidden'
      status.setAttribute('role', 'status')
      document.body.append(status)
    }
    function parts(container) {
      const end = container.querySelector(':scope > [data-ocf-end]')
      const list = container.querySelector(':scope > #product-list')
      const last = end?.previousElementSibling
      if (list && list.nextElementSibling === last && list.previousElementSibling?.querySelector('#input-sort')) {
        return [list.previousElementSibling, list, last]
      }
      if (!list && last?.matches('p')) return [last]
      if (!list && last?.matches('.text-end') && last.previousElementSibling?.matches('p')) {
        return [last.previousElementSibling, last]
      }
      return []
    }
    if (!parts(content).length) return null
    if (!history.state?.ocf) history.replaceState({ ...history.state, ocf: location.href }, '')
    async function visit(href, back = false, focus = '') {
      const url = new URL(href, document.baseURI)
      if (url.origin !== location.origin) return
      stopPreview()
      navigation?.abort()
      navigation = new AbortController()
      const { signal } = navigation
      loading(true)
      content.setAttribute('aria-busy', 'true')
      try {
        const response = await fetch(url, { signal, cache: 'no-store', headers: { Accept: 'text/html' } })
        if (!response.ok || response.redirected || !response.headers.get('content-type')?.includes('text/html')) throw Error()
        const doc = new DOMParser().parseFromString(await response.text(), 'text/html')
        if (signal.aborted || !root.isConnected) return
        const next = doc.querySelector('#' + page.id + ' #content')
        const filter = doc.querySelector('#' + page.id + ' [data-ocf]')
        const old = parts(content)
        const fresh = next && parts(next)
        if (!filter || !fresh?.length || !old.length || !next.querySelector('h1')) throw Error()
        if (old.length === 3) {
          viewControls = { layout: old[1].className, buttons: old[0].querySelectorAll('#button-list, #button-grid') }
        }
        if (fresh.length === 3 && viewControls) {
          fresh[1].className = viewControls.layout
          // Retain core handlers bound directly to the view buttons.
          for (const button of viewControls.buttons) fresh[0].querySelector('#' + button.id)?.replaceWith(button)
        } else if (fresh.length === 3) {
          // The initial document had no products, so core could not bind view buttons.
          for (const button of fresh[0].querySelectorAll('#button-list, #button-grid')) {
            button.addEventListener('click', () => {
              const list = button.id === 'button-list'
              content.querySelector('#product-list').className = list ? 'row row-cols-1 product-list' : 'row row-cols-1 row-cols-sm-2 row-cols-md-2 row-cols-lg-3'
              for (const item of content.querySelectorAll('#button-list, #button-grid')) item.classList.toggle('active', item === button)
              try { localStorage.setItem('display', list ? 'list' : 'grid') } catch {}
            })
          }
        }
        if (!back && url.href !== location.href) history.pushState({ ocf: url.href }, '', url)
        old[0].before(...fresh)
        old.forEach(node => node.remove())
        root.replaceWith(filter)
        content.querySelector('h1').replaceWith(next.querySelector('h1'))
        document.title = doc.title
        const metadata = 'link[rel="canonical"], link[rel="prev"], link[rel="next"], meta[name="description"], meta[name="keywords"], meta[name="robots"], meta[property^="og:"]'
        document.head.querySelectorAll(metadata).forEach(node => node.remove())
        document.head.append(...doc.head.querySelectorAll(metadata))
        content.removeAttribute('aria-busy')
        mount()
        const heading = content.querySelector('h1')
        heading.tabIndex = -1
        const target = focus ? page.querySelector(focus) : null
        const active = target?.getClientRects().length ? target : heading
        active.focus({ preventScroll: active !== heading })
        if (active === heading) heading.scrollIntoView({ block: 'start' })
        status.textContent = [filter.querySelector('.ocf-result')?.textContent.trim(),
          fresh[1]?.nextElementSibling?.lastElementChild?.textContent.trim()].filter(Boolean).join('. ')
      } catch {
        if (!signal.aborted) {
          content.removeAttribute('aria-busy')
          if (back) location.reload()
          else location.assign(url)
        }
      }
    }
    window.addEventListener('popstate', e => {
      if (e.state?.ocf === location.href) visit(location.href, true)
    }, options)
    page.addEventListener('click', e => {
      if (e.defaultPrevented || e.button || e.metaKey || e.ctrlKey || e.shiftKey || e.altKey) return
      const link = e.target.closest('[data-ocf] a, #product-list + .row .pagination a')
      if (!link || link.target || link.origin !== location.origin) return
      e.preventDefault()
      visit(link.href)
    }, options)
    page.addEventListener('change', e => {
      if (!e.target.matches('#input-sort, #input-limit') || !e.target.value) return
      const url = new URL(e.target.value, document.baseURI)
      if (url.origin !== location.origin) return
      e.stopPropagation()
      visit(url, false, '#' + e.target.id)
    }, { ...options, capture: true })
    return visit
  }
  document.addEventListener('ocf:mount', mount)
  mount()

  function mount() {
    const root = document.querySelector('[data-ocf]')
    if (root?.dataset.ocfMounted) return
    dispose?.()
    if (!root) return
    root.dataset.ocfMounted = 'true'
    // The header survives both AJAX navigators. Use the committed listing, never a draft.
    const redirect = document.querySelector('#form-language input[name="redirect"]')
    if (redirect && root.dataset.languageReturn) {
      redirect.value = new URL(root.dataset.languageReturn, document.baseURI).href
    }
    const lifecycle = new AbortController()
    const options = { signal: lifecycle.signal }
    dispose = () => {
      lifecycle.abort()
      themeBusy.disconnect()
      loading(false)
      stopPreview()
      if (dialog.open) dialog.close()
    }
    const form = root.querySelector('form')
    const dialog = root.querySelector('dialog')
    const open = root.querySelector('.ocf-open')
    const notice = document.createElement('div')
    notice.className = 'ocf-loading'
    notice.setAttribute('role', 'status')
    function loading(active) {
      root.toggleAttribute('data-ocf-updating', active)
      if (active) {
        // Keep the message above the modal backdrop and outside scrolling columns.
        const host = dialog.open ? dialog : document.body
        host.append(notice)
        notice.textContent = root.dataset.loading
      } else {
        notice.remove()
      }
    }
    // AI Simple handles navigation itself and releases its lock even on failure.
    const themeBusy = new MutationObserver(() => loading(root.getAttribute('aria-busy') === 'true'))
    themeBusy.observe(root, { attributes: true, attributeFilter: ['aria-busy'] })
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
      window.addEventListener('resize', place, options)
    }

    function drawPrices(bins) {
      const chart = form.querySelector('.ocf-prices')
      if (!chart) return
      const peak = Math.max(0, ...bins.map(bin => bin.count))
      chart.querySelector('small').textContent = peak ? chart.getAttribute('aria-label') : '—'
      chart.querySelector('.ocf-bars').replaceChildren(...bins.map(({count, from, to}) => {
        const bar = document.createElement('button')
        bar.type = 'button'
        bar.disabled = !count
        bar.style.setProperty('--level', count ? Math.max(6, count * 100 / peak) + '%' : '0%')
        const range = from === to ? from : from + '–' + to
        bar.title = count ? range + ' ' + chart.dataset.currency + ' · ' + count : '0'
        bar.setAttribute('aria-label', bar.title)
        bar.dataset.count = count
        if (count) {
          bar.dataset.min = from
          bar.dataset.max = to
        }
        return bar
      }))
    }
    const chart = form.querySelector('.ocf-prices')
    if (chart) {
      drawPrices(JSON.parse(chart.dataset.bins))
      const describe = event => {
        const bar = event.target.closest('.ocf-bars button')
        if (bar && !bar.disabled) form.querySelector('.ocf-prices small').textContent = bar.title
      }
      form.addEventListener('focusin', describe)
      form.addEventListener('pointerover', describe)
    }
    let timer, pending
    const original = form.cloneNode(true)
    function limitGroup(group) {
      const more = group.querySelector('.ocf-more')
      const search = group.querySelector('.ocf-search')
      const term = search?.value.trim().toLocaleLowerCase()
      const expanded = more?.getAttribute('aria-expanded') === 'true'
      if (more) {
        more.hidden = !!term
        more.textContent = expanded ? more.dataset.less : more.dataset.more
      }
      for (const label of group.querySelectorAll('.ocf-option')) {
        label.hidden = term ? !label.querySelector('span').textContent.toLocaleLowerCase().includes(term)
          : !!more && !expanded && label.hasAttribute('data-tail') && !label.querySelector(':checked')
      }
    }
    function refreshLists() {
      for (const group of form.querySelectorAll('.ocf-group')) limitGroup(group)
    }
    refreshLists()

    function stopPreview() {
      clearTimeout(timer)
      pending?.abort()
      form.removeAttribute('aria-busy')
    }

    open.addEventListener('click', () => {
      dialog.append(form)
      dialog.showModal()
      if (notice.isConnected) loading(true)
    })
    dialog.addEventListener('close', () => {
      stopPreview()
      form.replaceChildren(...original.cloneNode(true).childNodes)
      refreshLists()
      dialog.after(form)
      if (notice.isConnected) loading(true)
      open.focus()
    })
    form.addEventListener('click', e => {
      const bar = e.target.closest('.ocf-bars button')
      if (bar) {
        if (form.hasAttribute('aria-busy')) return
        for (const key of ['min', 'max']) {
          form.elements['ocf_' + key].value = bar.dataset[key]
          form.querySelector('[data-bound="' + key + '"]').value = bar.dataset[key]
        }
        form.elements.ocf_min.focus({ preventScroll: true })
        form.elements.ocf_min.dispatchEvent(new Event('input', { bubbles: true }))
        return
      }
      const more = e.target.closest('.ocf-more')
      if (more) {
        more.setAttribute('aria-expanded', String(more.getAttribute('aria-expanded') !== 'true'))
        limitGroup(more.closest('.ocf-group'))
      }
      if (e.target.closest('.ocf-close')) dialog.close()
    })

    function destination() {
      const url = new URL(root.dataset.categoryUrl || location.href, document.baseURI)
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

    const visit = enhance(root, options, stopPreview, loading)
    form.addEventListener('submit', e => {
      e.preventDefault()
      stopPreview()
      const url = destination()
      if (root.dataset.categoryUrl) {
        loading(true)
        location.assign(url)
        return
      }
      if (root.dispatchEvent(new CustomEvent('ocf:apply', {
        bubbles: true, cancelable: true, detail: { url: url.href }
      }))) {
        if (visit) visit(url, false, dialog.open ? '.ocf-open' : '.ocf-apply')
        else {
          loading(true)
          location.assign(url)
        }
      }
    })

    // A draft supersedes a still-pending apply.
    form.addEventListener('input', event => {
      if (visit && navigation && content.hasAttribute('aria-busy')) {
        navigation?.abort()
        loading(false)
        content.removeAttribute('aria-busy')
      }
      const el = event.target
      if (el.type === 'search') {
        limitGroup(el.closest('.ocf-group'))
        return
      }
      if (el.dataset.bound) {
        form.elements['ocf_' + el.dataset.bound].value = el.dataset.bound.includes('_') ? el.value : Number(el.value).toFixed(2)
      } else if (el.type === 'number') {
        const slider = form.querySelector('[data-bound="' + el.name.slice(4) + '"]')
        if (slider) slider.value = el.value || el.placeholder
      }
      stopPreview()
      for (const input of form.querySelectorAll('input[type=checkbox], input[type=radio][value]:not([value=""])')) input.disabled = false
      for (const el of form.querySelectorAll('[data-total]')) el.textContent = '…'
      form.setAttribute('aria-busy', 'true')
      timer = setTimeout(async () => {
        pending = new AbortController()
        const { signal } = pending
        try {
          const url = new URL(form.dataset.preview, document.baseURI)
          for (const [key, value] of destination().searchParams) {
            if (key.startsWith('ocf_')) url.searchParams.set(key, value)
          }
          const response = await fetch(url, { signal })
          if (!response.ok) throw Error()
          const { total, counts, bins } = await response.json()
          if (signal.aborted) return
          if (!Number.isInteger(total) || !counts) throw Error()
          drawPrices(bins || [])
          for (const el of form.querySelectorAll('[data-total]')) el.textContent = total
          for (const input of form.querySelectorAll('input[type=checkbox], input[type=radio][value]:not([value=""])')) {
            const count = counts[input.name + ':' + input.value] ?? 0
            input.disabled = !input.checked && !count
            const badge = input.parentNode.querySelector('small')
            if (badge) badge.textContent = count
          }
        } catch {
          if (!signal.aborted) drawPrices([])
          if (!signal.aborted) for (const el of form.querySelectorAll('[data-total]')) el.textContent = '—'
        } finally {
          if (!signal.aborted) form.removeAttribute('aria-busy')
        }
      }, 320)
    })
    window.addEventListener('pageshow', e => {
      if (e.persisted) {
        loading(false)
        stopPreview()
        if (dialog.open) dialog.close()
        else form.replaceChildren(...original.cloneNode(true).childNodes)
        refreshLists()
      }
    }, options)
  }
})()
