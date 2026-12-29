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
        if (!back && url.href !== location.href) history.pushState({ ocf: url.href, ocnFolded: history.state?.ocnFolded }, '', url)
        old[0].before(...fresh)
        old.forEach(node => node.remove())
        // A mobile filter may temporarily live outside its layout column.
        const slot = page.querySelector('[data-ocf-slot]')
        if (slot) {
          slot.replaceWith(filter)
          root.remove()
        } else root.replaceWith(filter)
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
    const share = root.querySelector('.ocf-share')
    if (share) {
      const field = root.querySelector('.ocf-share-url')
      const status = root.querySelector('.ocf-share-status')
      let resetMessage
      share.hidden = false
      share.addEventListener('click', async () => {
        clearTimeout(resetMessage)
        status.textContent = ''
        field.hidden = true
        try {
          await navigator.clipboard.writeText(field.value)
          status.textContent = share.dataset.copied
          resetMessage = setTimeout(() => { status.textContent = '' }, 3000)
        } catch {
          if (options.signal.aborted) return
          status.textContent = share.dataset.manual
          field.hidden = false
          field.focus()
          field.select()
        }
      }, options)
      lifecycle.signal.addEventListener('abort', () => clearTimeout(resetMessage))
    }
    const form = root.querySelector('form')
    // A theme may copy the previous draft into the incoming document.
    // The server-rendered defaults match this URL, including Back and Forward.
    form.reset()
    const dialog = root.querySelector('dialog')
    const open = root.querySelector('.ocf-open')
    const notice = document.createElement('div')
    notice.className = 'ocf-loading'
    notice.classList.toggle('ocf-basic-loading', root.hasAttribute('data-ocf-basic'))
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
      const anchor = document.createElement('span')
      anchor.hidden = true
      anchor.dataset.ocfSlot = ''
      root.before(anchor)
      const place = () => {
        if (getComputedStyle(column).display === 'none') {
          if (column.contains(root)) content.prepend(root)
        } else if (!column.contains(root)) anchor.after(root)
      }
      place()
      window.addEventListener('resize', place, options)
    }

    // AI Simple supplies its own button and uses the same history flag.
    function fold(collapsed) {
      const button = form.querySelector('.ocf-fold')
      root.classList.toggle('ocn-folded', collapsed)
      button.setAttribute('aria-expanded', String(!collapsed))
      button.querySelector('span').textContent = collapsed ? button.dataset.unfold : button.dataset.fold
    }
    fold(!!history.state?.ocnFolded)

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
    // The same form drives both modes, including hidden steps and their counts.
    const toolbar = form.querySelector('.ocf-wizard')
    if (toolbar && form.querySelector('.ocf-grid').children.length > 1) toolbar.hidden = false
    const autoKey = 'ocn.filters.auto'
    function syncAuto() {
      try {
        form.querySelector('[data-auto-apply]').setAttribute('aria-pressed', String(sessionStorage.getItem(autoKey) === '1'))
      } catch {}
    }
    syncAuto()
    function automatic() {
      const button = form.querySelector('[data-auto-apply]')
      return !dialog.open && button?.getAttribute('aria-pressed') === 'true' && button.getClientRects().length > 0
    }
    const usesDependencies = !!form.querySelector('[data-requires]')
    // Only reconsider choices inherited from a previous parent selection.
    // An explicit child edit or an untouched deep link must keep its meaning.
    const recheck = new Set()
    function trackChildren(el) {
      if (!usesDependencies) return
      recheck.delete(el)
      const affected = new Set([el.closest('[data-group]')?.dataset.group])
      for (const group of form.querySelectorAll('[data-requires]')) {
        if (!affected.has(group.dataset.requires)) continue
        affected.add(group.dataset.group)
        for (const input of group.querySelectorAll('input:checked')) {
          if (input.value) recheck.add(input)
        }
      }
      for (const input of recheck) if (!input.checked) recheck.delete(input)
    }
    function pruneChildren(counts) {
      // Counts exclude the facet itself. Recalculate after clearing a deeper
      // group so its stale selection cannot invalidate a compatible ancestor.
      for (const group of [...form.querySelectorAll('[data-requires]')].reverse()) {
        let removed = false
        for (const input of group.querySelectorAll('input:checked')) {
          if (!recheck.has(input) || counts[input.name + ':' + input.value]) continue
          input.checked = false
          recheck.delete(input)
          removed = true
        }
        if (!removed) continue
        const any = group.querySelector('input[type=radio][value=""]')
        if (any) any.checked = true
        summary(group)
        return true
      }
      recheck.clear()
      return false
    }
    const availableSteps = grid => [...grid.children].filter(group=>!group.hasAttribute('data-waiting'))
    function syncDependencies() {
      if (!usesDependencies) return
      const grid = form.querySelector('.ocf-grid')
      const current = grid.querySelector('[data-group]:not([hidden])')
      const selected = new Set()
      const blocked = new Set()
      for (const group of grid.children) {
        const key = group.dataset.group
        const parent = group.dataset.requires
        const hasValue = [...group.querySelectorAll('input:checked, input[type=number]')].some(input=>input.value!=='')
        if (hasValue) selected.add(key)
        const waiting = !!parent && !hasValue && !selected.has(parent)
        group.toggleAttribute('data-waiting',waiting)
        if (waiting) blocked.add(key)
        group.hidden = waiting
      }
      // The bar outside a modal reflects the applied URL, never the temporary mobile draft.
      if (!dialog.open) {
        for (const button of root.querySelectorAll('[data-jump]')) button.hidden = blocked.has(button.dataset.jump)
      }
      if (grid.classList.contains('ocf-guided')) {
        stepTo(Math.max(0,availableSteps(grid).indexOf(current)),false)
      } else {
        const search = form.querySelector('.ocf-lookup')
        if (search.value) lookup(search)
      }
    }
    function stepTo(index, focus=true) {
      const grid = form.querySelector('.ocf-grid')
      const steps = availableSteps(grid)
      const guided = index >= 0
      clearLookup()
      form.querySelector('.ocf-lookup').hidden = guided
      form.querySelector('[data-auto-apply]').hidden = guided
      const guide = form.querySelector('[data-guide]')
      const progress = form.querySelector('[data-progress]')
      guide.setAttribute('aria-pressed', String(guided))
      guide.textContent = guided ? guide.dataset.end : guide.dataset.start
      grid.classList.toggle('ocf-guided', guided)
      steps.forEach((group, i) => { group.hidden = guided && i !== index })
      form.querySelector('[data-prev]').hidden = index <= 0
      form.querySelector('[data-next]').hidden = !guided || index === steps.length - 1
      progress.textContent = guided ? progress.dataset.step + ' ' + (index+1) + ' / ' + steps.length : ''
      if (guided && focus) {
        grid.scrollTop = 0
        const heading = steps[index].querySelector('strong') || steps[index]
        heading.tabIndex = -1
        heading.focus({ preventScroll: true })
      }
    }
    // Remember only group keys. Never persist draft values or search terms.
    const scope = ['ocf-groups', location.pathname, ...['route','path','manufacturer_id','module_id']
      .map(key => form.elements.namedItem(key)?.value || '')].join(':')
    let folded = new Set()
    try {
      const keys = JSON.parse(sessionStorage.getItem(scope))
      if (Array.isArray(keys)) folded = new Set(keys)
    } catch {}
    function summary(group) {
      const label = group?.querySelector('.ocf-selection')
      if (!label) return
      const choices = []
      for (const input of group.querySelectorAll('input:checked, input[type=number]')) {
        if (!input.value) continue
        choices.push(input.type === 'number'
          ? input.closest('label').textContent.trim() + ' ' + input.value
          : input.closest('label').querySelector('span').textContent.trim())
      }
      label.textContent = choices.join(', ')
      label.title = label.textContent
      group.querySelector('.ocf-clear-group').hidden = !choices.length
    }
    function displayGroup(group) {
      const button = group.querySelector('.ocf-section')
      if (!button) return
      const closed = folded.has(group.dataset.group)
      group.classList.toggle('ocf-collapsed', closed)
      button.setAttribute('aria-expanded', String(!closed))
      summary(group)
    }
    function changeGroup(group, closed) {
      if (closed) folded.add(group.dataset.group)
      else folded.delete(group.dataset.group)
      try { sessionStorage.setItem(scope, JSON.stringify([...folded])) } catch {}
      displayGroup(group)
    }
    for (const group of form.querySelectorAll('[data-group]')) {
      const title = group.querySelector('strong')
      if (!title) continue
      const button = document.createElement('button')
      button.type = 'button'
      button.className = 'ocf-section'
      const name = document.createElement('span')
      name.textContent = title.textContent
      const selected = document.createElement('small')
      selected.className = 'ocf-selection'
      const icon = document.createElement('i')
      icon.className = 'fa-solid fa-chevron-down'
      icon.setAttribute('aria-hidden','true')
      button.append(name,icon,selected)
      const reset = document.createElement('button')
      reset.type = 'button'
      reset.className = 'ocf-clear-group'
      reset.textContent = form.dataset.resetGroup
      const stock = group.querySelector('[name=ocf_stock] + span')
      reset.setAttribute('aria-label', [form.dataset.resetGroup, name.textContent, stock?.textContent].filter(Boolean).join(' · '))
      title.after(reset)
      group.prepend(button)
      displayGroup(group)
    }
    form.addEventListener('invalid', event => {
      const group = event.target.closest('[data-group]')
      if (!group) return
      clearLookup()
      if (group.hidden) stepTo(availableSteps(group.parentElement).indexOf(group))
      if (group.classList.contains('ocf-collapsed')) changeGroup(group,false)
    }, true)
    const original = form.cloneNode(true)
    const fields = 'input[name^="ocf_"], input[data-bound]'
    const applied = original.querySelectorAll(fields)
    let draft = null
    function forgetDraft() {
      draft = null
      form.querySelector('.ocf-redo').hidden = true
    }
    function changed() {
      return Array.from(form.querySelectorAll(fields)).some((input, i) =>
        input.checked !== applied[i].checked || (input.type === 'number' &&
          (input.validity.badInput || input.value !== applied[i].value)))
    }
    function undoChanges() {
      // A partially typed number cannot be read back through input.value.
      const inputs = [...form.querySelectorAll(fields)]
      draft = inputs.some(input => input.validity.badInput) ? null :
        inputs.map(input => ({checked: input.checked, value: input.value, recheck: recheck.has(input)}))
      restoreApplied()
      const redo = form.querySelector('.ocf-redo')
      redo.hidden = !draft
      const target = draft ? redo : form.querySelector('.ocf-apply')
      target.focus({preventScroll:true})
    }
    function redoChanges() {
      if (!draft) return
      form.querySelectorAll(fields).forEach((input, i) => {
        if (input.type === 'checkbox' || input.type === 'radio') input.checked = draft[i].checked
        else input.value = draft[i].value
        if (draft[i].recheck) recheck.add(input)
      })
      forgetDraft()
      for (const group of form.querySelectorAll('[data-group]')) summary(group)
      // Restoring a draft must not start automatic navigation.
      preview()
      form.querySelector('.ocf-undo').focus({preventScroll:true})
    }
    function restoreApplied() {
      recheck.clear()
      stopPreview()
      // Keep the live controls, wizard step and theme-specific search widgets.
      form.querySelectorAll(fields).forEach((input, i) => {
        const saved = applied[i]
        if (input.type === 'checkbox' || input.type === 'radio') {
          input.checked = saved.checked
          const badge = input.parentNode.querySelector('small')
          if (badge) badge.textContent = saved.parentNode.querySelector('small').textContent
        } else input.value = saved.value
        input.disabled = saved.disabled
      })
      const price = form.querySelector('.ocf-prices')
      if (price) drawPrices(JSON.parse(price.dataset.bins))
      for (const el of form.querySelectorAll('[data-total]')) el.textContent = original.querySelector('[data-total]').textContent
      for (const group of form.querySelectorAll('[data-group]')) summary(group)
      syncDependencies()
      form.querySelector('.ocf-undo').hidden = true
    }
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
    // Search only the current panel. Hidden controls still belong to the draft.
    const normalize = text => text.trim().toLocaleLowerCase().replace(/ё/g, 'е').replace(/\s+/g,' ')
    const names = new WeakMap()
    function matches(node, term) {
      if (!node) return false
      if (!names.has(node)) names.set(node, normalize(node.textContent))
      return names.get(node).includes(term)
    }
    function lookup(field) {
      const term = normalize(field.value)
      const grid = form.querySelector('.ocf-grid')
      grid.classList.toggle('ocf-filtering', !!term)
      let found = false
      for (const group of grid.children) {
        if (group.hasAttribute('data-waiting')) continue
        const whole = !term || matches(group.querySelector('strong'), term)
        let show = whole
        if (term) {
          for (const option of group.querySelectorAll('.ocf-option')) {
            const hit = matches(option.querySelector('span'), term)
            option.hidden = !whole && !hit
            if (hit) show = true
          }
          if (show) {
            group.classList.remove('ocf-collapsed')
            group.querySelector('.ocf-section')?.setAttribute('aria-expanded','true')
          }
        } else {
          limitGroup(group)
          displayGroup(group)
        }
        group.hidden = !show
        if (show) found = true
      }
      form.querySelector('.ocf-no-groups').hidden = found || !term
      grid.scrollTop = 0
    }
    function clearLookup() {
      const field = form.querySelector('.ocf-lookup')
      if (field?.value) {
        field.value = ''
        lookup(field)
      }
    }
    form.addEventListener('keydown', event => {
      if (!event.target.matches('.ocf-lookup') || event.isComposing) return
      if (event.key === 'Enter') event.preventDefault()
      if (event.key === 'Escape' && event.target.value) {
        event.preventDefault()
        clearLookup()
      }
    })
    function resetGroup(group) {
      for (const input of group.querySelectorAll('input')) {
        if (input.type === 'checkbox') input.checked = false
        else if (input.type === 'radio') input.checked = input.value === ''
        else if (input.type === 'range') input.value = /(_to|^max)$/.test(input.dataset.bound) ? input.max : input.min
        else if (input.type === 'number' || input.type === 'search') input.value = ''
      }
      if (!group.closest('.ocf-filtering')) limitGroup(group)
      const target = group.closest('.ocf-guided') ? group.querySelector('strong') : group.querySelector('.ocf-section')
      target.focus({preventScroll:true})
      group.querySelector('input[name]').dispatchEvent(new Event('input', {bubbles:true}))
    }
    function refreshLists() {
      for (const group of form.querySelectorAll('.ocf-group')) limitGroup(group)
      for (const group of form.querySelectorAll('[data-group]')) displayGroup(group)
      syncDependencies()
    }

    function stopPreview() {
      clearTimeout(timer)
      pending?.abort()
      form.removeAttribute('aria-busy')
    }

    let trigger = open
    const quick = root.querySelector('.ocf-quick')
    function density(compact) {
      root.classList.toggle('ocf-dense', compact)
      form.querySelector('.ocf-compact').setAttribute('aria-pressed',String(compact))
    }
    try { density(sessionStorage.getItem('ocf-compact')==='1') } catch {}
    form.addEventListener('click', event => {
      if (!event.target.closest('.ocf-compact')) return
      const dense = !root.classList.contains('ocf-dense')
      density(dense)
      try { sessionStorage.setItem('ocf-compact',dense?'1':'0') } catch {}
    })
    quick.replaceChildren()
    for (const group of form.querySelectorAll('[data-group]')) {
      const title = group.querySelector('.ocf-section span, [name=ocf_stock] + span')
      if (!title || group.hidden) continue
      const button = document.createElement('button')
      button.type = 'button'
      button.dataset.jump = group.dataset.group
      button.textContent = title.textContent
      button.setAttribute('aria-haspopup','dialog')
      button.onclick = () => {
        open.click()
        trigger = button
        const current = [...form.querySelectorAll('[data-group]')].find(el=>el.dataset.group===button.dataset.jump)
        if (!current) return
        changeGroup(current,false)
        const control = current.querySelector('.ocf-section, input:not([type=hidden])')
        control?.focus({preventScroll:true})
        current.scrollIntoView({block:'start'})
      }
      quick.append(button)
    }
    refreshLists()
    open.addEventListener('click', () => {
      trigger = open
      dialog.append(form)
      density(root.classList.contains('ocf-dense'))
      dialog.showModal()
      if (notice.isConnected) loading(true)
    })
    dialog.addEventListener('close', () => {
      recheck.clear()
      forgetDraft()
      stopPreview()
      form.replaceChildren(...original.cloneNode(true).childNodes)
      syncAuto()
      refreshLists()
      dialog.after(form)
      fold(!!history.state?.ocnFolded)
      if (notice.isConnected) loading(true)
      trigger.focus()
    })
    form.addEventListener('click', e => {
      if (e.target.closest('.ocf-redo')) return redoChanges()
      if (e.target.closest('.ocf-undo')) return undoChanges()
      const clear = e.target.closest('.ocf-clear-group')
      if (clear) {
        resetGroup(clear.closest('[data-group]'))
        return
      }
      const section = e.target.closest('.ocf-section')
      if (section) {
        changeGroup(section.closest('[data-group]'), section.getAttribute('aria-expanded') === 'true')
        return
      }
      if (e.target.closest('.ocf-fold')) {
        const collapsed = !root.classList.contains('ocn-folded')
        fold(collapsed)
        history.replaceState({ ...history.state, ocnFolded: collapsed }, '')
        return
      }
      const control = e.target.closest('.ocf-wizard button')
      if (control) {
        if (control.hasAttribute('data-auto-apply')) {
          const on = control.getAttribute('aria-pressed') !== 'true'
          control.setAttribute('aria-pressed', String(on))
          try { sessionStorage.setItem(autoKey, on ? '1' : '0') } catch {}
          return
        }
        const grid = form.querySelector('.ocf-grid')
        const index = availableSteps(grid).findIndex(group => !group.hidden)
        if (control.hasAttribute('data-guide')) stepTo(grid.classList.contains('ocf-guided') ? -1 : 0)
        else stepTo(index + (control.hasAttribute('data-next') ? 1 : -1))
        return
      }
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
      if (recheck.size) return preview(null, true)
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
        if (visit) {
          const active = document.activeElement
          let focus = dialog.open ? '.ocf-open' : '.ocf-apply'
          if (automatic() && form.contains(active) && active.matches('input[name], input[data-bound]')) {
            focus = active.dataset.bound ? '[data-bound="' + CSS.escape(active.dataset.bound) + '"]'
              : 'input[name="' + CSS.escape(active.name) + '"]' + (active.type === 'number' ? '' : '[value="' + CSS.escape(active.value) + '"]')
          }
          visit(url, false, focus)
        }
        else {
          loading(true)
          location.assign(url)
        }
      }
    })

    // A draft supersedes a still-pending apply.
    form.addEventListener('input', event => {
      if (event.target.matches('.ocf-lookup')) {
        lookup(event.target)
        return
      }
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
      forgetDraft()
      if (!changed()) return restoreApplied()
      trackChildren(el)
      summary(el.closest('[data-group]'))
      preview(el)
    })
    function preview(el, submit = false) {
      syncDependencies()
      form.querySelector('.ocf-undo').hidden = false
      stopPreview()
      for (const input of form.querySelectorAll('input[type=checkbox], input[type=radio][value]:not([value=""])')) input.disabled = false
      for (const el of form.querySelectorAll('[data-total]')) el.textContent = '…'
      form.setAttribute('aria-busy', 'true')
      const auto = el && automatic()
      const delay = submit ? 0 : auto ? (el.type === 'number' ? 850 : 420) : 320
      timer = setTimeout(async () => {
        const apply = submit || (auto && automatic() && !form.querySelector(':invalid'))
        if (apply && !recheck.size) {
          form.requestSubmit()
          return
        }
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
          if (recheck.size && pruneChildren(counts)) {
            syncDependencies()
            if (!apply || recheck.size) return preview(null, apply)
          }
          if (apply) return form.requestSubmit()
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
      }, delay)
    }
    window.addEventListener('pageshow', e => {
      if (e.persisted) {
        recheck.clear()
        forgetDraft()
        loading(false)
        stopPreview()
        if (dialog.open) dialog.close()
        else if (!form.querySelector('.ocn-facet-toggle')) {
          form.replaceChildren(...original.cloneNode(true).childNodes)
          syncAuto()
          fold(!!history.state?.ocnFolded)
        }
        refreshLists()
      }
    }, options)
  }
})()
