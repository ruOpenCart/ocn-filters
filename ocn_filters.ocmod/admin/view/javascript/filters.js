(() => {
  'use strict'

  const root = document.getElementById('ocn-filters-editor')
  if (!root) return
  const form = root.querySelector('#form-module')
  const message = form.querySelector('[data-message]')
  const history = form.querySelector('[data-settings-history]')
  const copies = form.querySelector('[data-settings-backups]')
  const reset = root.querySelector('[data-settings-reset]')
  const storefrontStatus = root.querySelector('.filters-status')
  const unsaved = root.querySelector('[data-unsaved]')
  const store = form.querySelector('[data-store]')
  store.onchange = () => { location.assign(store.value) }
  const scope = form.querySelector('[data-scope]')
  const copy = form.querySelector('[data-copy]')
  const summary = form.querySelector('[data-defaults]')
  const input = form.elements.profiles
  const profiles = { ...JSON.parse(input.value) }
  const sources = new Map([...scope.options].map(o => [o.value, o]))
  const controls = [...form.querySelectorAll('[data-field]')]
  const group = form.querySelector('[data-group]')
  const requires = form.querySelector('[data-prop=requires]')
  requires.append(...[...group.options].map(o=>o.cloneNode(true)))
  const props = [...form.querySelectorAll('[data-prop]')]
  const original = form.querySelector('[data-original]').dataset.original
  const locked = new Set(JSON.parse(scope.dataset.locked))
  const targets = form.querySelector('[data-targets]')
  const bulk = form.querySelector('[data-bulk]')
  const policy = form.querySelector('[data-policy]')
  const kind = form.querySelector('[data-history-kind]')
  const roles = [...form.querySelectorAll('[data-role]')]
  const rules = policy ? JSON.parse(form.elements.access_rules.value) : {}
  const preview = form.querySelector('[data-preview]')
  const result = form.querySelector('[data-result]')
  let sample, pending
  for (const [key, option] of sources) {
    policy?.append(option.cloneNode(true))
    if (locked.has(key)) continue
    if (key.startsWith('c')) targets?.append(option.cloneNode(true))
    kind?.append(new Option(option.text, 'filters_' + key))
  }
  if (policy) {
    const displayRoles = () => roles.forEach(el => { el.checked = (rules[policy.value] || []).includes(Number(el.dataset.role)) })
    policy.onchange = displayRoles
    displayRoles()
    for (const el of roles) el.onchange = () => {
      const ids = roles.filter(r => r.checked).map(r => Number(r.dataset.role))
      if (ids.length) rules[policy.value] = ids
      else delete rules[policy.value]
      form.elements.access_rules.value = JSON.stringify(rules)
    }
  }
  if (kind) {
    history.dataset.kind = kind.value
    kind.onchange = () => {
      history.dataset.kind = kind.value
      history.dispatchEvent(new Event('ocn:settings-saved'))
    }
  }
  copy.append(...[...scope.options].map(o => o.cloneNode(true)))
  function resolve(id, key) {
    const seen = new Set()
    while (sources.has(id) && !seen.has(id)) {
      seen.add(id)
      const option = sources.get(id)
      if (profiles[id]?.[key] != null) return [option.text, profiles[id][key]]
      id = option.dataset.parent
    }
    if (key.includes('.')) return [original, '']
    return [summary.dataset.defaults, form.querySelector('#input-' + key)?.checked ? '1' : '0']
  }
  const appearance = form.querySelector('[data-appearance]')
  const orderBox = form.querySelector('[data-group-order]')
  const orderList = form.querySelector('[data-order-list]')
  const list = appearance.querySelector('[data-items-list]')
  const status = appearance.querySelector('[data-items-status]')
  const find = appearance.querySelector('[data-find-item]')
  const inherited = prop => resolve(scope.value, group.value + '.' + prop)[1]
  const items = () => JSON.parse(inherited('items') || '{}')
  let lastItems
  let loadingItems, context, catalog, dragged

  function movable(row, container, save) {
    const handle = document.createElement('span')
    handle.className = 'ocfv-handle fa-solid fa-grip-vertical'
    handle.draggable = true
    handle.ondragstart = event => {
      dragged = row
      event.dataTransfer.setData('text/plain', row.dataset.key)
    }
    handle.ondragend = () => { dragged = null }
    row.ondragover = event => {
      if (dragged?.parentNode === container) event.preventDefault()
    }
    row.ondrop = event => {
      if (!dragged || dragged === row || dragged.parentNode !== container) return
      event.preventDefault()
      if (dragged.compareDocumentPosition(row) & Node.DOCUMENT_POSITION_FOLLOWING) row.after(dragged)
      else row.before(dragged)
      dragged = null
      save()
    }
    const buttons = ['up','down'].map(direction => {
      const button = document.createElement('button')
      button.className = 'btn btn-sm btn-outline-secondary'
      button.type = 'button'
      button.title = appearance.dataset[direction]
      button.setAttribute('aria-label', button.title + ' · ' + row.dataset.key)
      button.textContent = direction === 'up' ? '↑' : '↓'
      button.onclick = () => {
        const prev = direction === 'up'
        const sibling = prev ? 'previousElementSibling' : 'nextElementSibling'
        let target = row[sibling]
        while (target?.hidden) target = target[sibling]
        if (!target) return
        if (prev) target.before(row)
        else target.after(row)
        save()
        button.focus()
      }
      return button
    })
    row.prepend(handle,...buttons)
  }
  function drawOrder() {
    if (!orderBox.open) return
    const order = key => Number(resolve(scope.value,key + '.order')[1] || 500)
    const options = [...group.options].sort((a,b)=>order(a.value)-order(b.value))
    if (options.every((o,i)=>orderList.children[i]?.dataset.key===o.value)) return
    orderList.replaceChildren()
    for (const option of options) {
      const row = document.createElement('div')
      row.className = 'ocfv-row'
      row.dataset.key = option.value
      const button = document.createElement('button')
      button.className = 'btn btn-link'
      button.type = 'button'
      button.textContent = option.text
      button.onclick = () => {
        group.value = option.value
        group.dispatchEvent(new Event('change',{bubbles:true}))
        orderBox.open = false
        group.focus()
      }
      row.append(button)
      movable(row,orderList,()=>{
        const fields = {...profiles[scope.value]}
        const rows = [...orderList.children]
        rows.forEach((item,i)=>{fields[item.dataset.key+'.order']=String(Math.floor(1000*i/rows.length))})
        update(fields)
      })
      orderList.append(row)
    }
  }
  orderBox.ontoggle = drawOrder
  function saveItems(data) {
    const fields = {...profiles[scope.value]}
    const key = group.value + '.items'
    if (data) {
      fields[key] = JSON.stringify(data)
      if (new TextEncoder().encode(fields[key]).length > 48000 || Object.keys(data).length>500) {
        window.alert(appearance.dataset.error)
        drawItems()
        return
      }
    } else delete fields[key]
    lastItems = fields[key]
    update(fields)
  }
  find.oninput = () => {
    const term = find.value.trim().toLocaleLowerCase()
    for (const row of list.children) row.hidden = ![row.dataset.key,row.querySelector('strong').textContent,
      ...[...row.querySelectorAll('[data-item]')].map(el=>el.value)].join(' ').toLocaleLowerCase().includes(term)
  }
  function drawItems() {
    if (!catalog) return
    const data = items()
    lastItems = JSON.stringify(data)
    const pins = inherited('pins').split('|').map(s=>s.trim())
    const rank = item => Number(data[item.id]?.rank ?? (pins.includes(item.name) ? 1000+pins.indexOf(item.name) : 2000))
    const values = [...catalog.values].sort((a,b)=>rank(a)-rank(b))
    list.replaceChildren()
    status.textContent = catalog.limited ? appearance.dataset.limit : values.length ? '' : appearance.dataset.empty
    for (const item of values) {
      const row = appearance.querySelector('template').content.firstElementChild.cloneNode(true)
      row.dataset.key = item.id
      row.querySelector('strong').textContent = item.name + ' · ' + item.id
      movable(row,list,()=>{
        const next = items()
        Array.from(list.children).forEach((el,i)=>{(next[el.dataset.key] ??= {}).rank = String(i)})
        saveItems(next)
      })
      const picker = row.querySelector('[data-palette]')
      const color = row.querySelector('[data-item=color]')
      picker.setAttribute('aria-label',picker.parentElement.parentElement.firstChild.textContent+' · '+item.name)
      picker.value = data[item.id]?.color || '#229ac8'
      picker.classList.toggle('ocfv-unset', !data[item.id]?.color)
      picker.onchange = () => { color.value = picker.value; color.onchange() }
      for (const el of row.querySelectorAll('[data-item]')) {
        const prop = el.dataset.item
        if (prop==='hidden') el.checked = data[item.id]?.hidden === '1'
        else el.value = data[item.id]?.[prop] || ''
        el.onchange = () => {
          const next = items()
          const entry = next[item.id] ??= {}
          const value = prop==='hidden' ? (el.checked ? '1' : '') : el.value.trim()
          if (value) entry[prop] = value
          else delete entry[prop]
          if (!Object.keys(entry).length) delete next[item.id]
          if (el===color) {
            picker.value = value || '#229ac8'
            picker.classList.toggle('ocfv-unset', !value)
          }
          saveItems(next)
        }
      }
      list.append(row)
    }
    find.oninput()
  }
  async function loadItems() {
    loadingItems?.abort()
    catalog = null
    list.replaceChildren()
    status.textContent = ''
    if (!appearance.open || appearance.hidden || locked.has(scope.value)) return
    const url = new URL(appearance.dataset.url,document.baseURI)
    url.searchParams.set('scope',scope.value)
    url.searchParams.set('group',group.value)
    const rule = {}
    if (/^a\d+$/.test(group.value)) for (const key of ['convert','numeric','aliases','unit','separator']) {
      if (inherited(key)) rule[key] = inherited(key)
    }
    loadingItems = new AbortController()
    const { signal } = loadingItems
    status.textContent = preview.dataset.loading
    try {
      const result = await fetch(url,{method:'POST',body:new URLSearchParams({rule:JSON.stringify(rule)}),signal})
      const data = await result.json()
      if (signal.aborted) return
      if (!result.ok || !Array.isArray(data.values)) throw Error()
      catalog = data
      drawItems()
    } catch {
      if (!signal.aborted) status.textContent = form.dataset.failure
    }
  }
  appearance.ontoggle = loadItems
  appearance.querySelector('[data-reload-items]').onclick = loadItems
  appearance.querySelector('[data-reset-items]').onclick = () => { saveItems(null); drawItems() }
  function refreshEditor() {
    drawOrder()
    appearance.hidden = ['weight','length','width','height'].includes(group.value) || inherited('mode')==='range'
    const next = JSON.stringify([scope.value,group.value,appearance.hidden,...['separator','convert','numeric','aliases','unit'].map(inherited)])
    if (context!==next) {
      context = next
      find.value = ''
      loadItems()
    }
  }
  function render() {
    refreshEditor()
    form.querySelector('[data-options]').disabled = locked.has(scope.value)
    form.querySelector('[data-locked-note]').hidden = !locked.has(scope.value)
    form.querySelector('[data-preview-box]').hidden = !scope.value.startsWith('c')
    const attribute = /^a\d+$/.test(group.value)
    form.querySelector('[data-parser]').hidden = !attribute
    form.querySelector('[data-fresh-days]').hidden = group.value !== 'fresh'
    form.querySelector('[data-list-controls]').hidden = ['weight','length','width','height'].includes(group.value)
    const mode = form.querySelector('[data-prop=mode]')
    mode.querySelector('[value=logo]').hidden = group.value !== 'brand'
    mode.querySelector('[value=range]').hidden = !attribute
    for (const option of requires.options) option.disabled = option.value===group.value
    if (sample) showPreview()
    for (const el of props) {
      const key = group.value + '.' + el.dataset.prop
      el.value = profiles[scope.value]?.[key] ?? ''
      const [source, value] = resolve(scope.value, key)
      const label = el.options ? [...el.options].find(o => o.value === value)?.text : value
      el.nextElementSibling.textContent = value ? source + ' · ' + label : original
    }
    const visible = []
    for (const el of controls) {
      const key = el.dataset.field
      el.value = profiles[scope.value]?.[key] ?? ''
      const [source, value] = resolve(scope.value, key)
      el.nextElementSibling.textContent = source + ' · ' + el.options[value === '1' ? 1 : 2].text
      if (value === '1') visible.push(el.parentElement.firstChild.textContent.trim())
    }
    summary.textContent = visible.join('   ·   ')
  }
  function update(fields, ids = [scope.value]) {
    for (const id of ids) {
      if (locked.has(id)) continue
      if (Object.keys(fields).length) profiles[id] = { ...fields }
      else delete profiles[id]
    }
    const undo = form.querySelector('[data-bulk-undo]')
    if (undo) undo.hidden = true
    input.value = JSON.stringify(profiles)
    input.dispatchEvent(new Event('change', { bubbles: true }))
  }
  form.addEventListener('change', e => {
    if (e.target.matches('[data-field],[data-prop]')) {
      const key = e.target.dataset.field || group.value + '.' + e.target.dataset.prop
      const fields = { ...profiles[scope.value] }
      if (e.target.value.trim()) fields[key] = e.target.value.trim()
      else delete fields[key]
      update(fields)
    } else if (!appearance.contains(e.target)) {
      render()
      if (e.target===input && catalog && JSON.stringify(items())!==lastItems) drawItems()
    }
  })
  form.querySelector('[data-inherit]').onclick = () => update({})
  function resolvedFields(source) {
    const keys = new Set(controls.map(el => el.dataset.field))
    for (const fields of Object.values(profiles)) {
      for (const key of Object.keys(fields)) keys.add(key)
    }
    const fields = {}
    for (const key of keys) {
      const value = resolve(source, key)[1]
      if (value !== '') fields[key] = value
    }
    return fields
  }
  form.querySelector('[data-clone]').onclick = () => update(resolvedFields(copy.value))
  function showPreview() {
    const key = scope.value
    const box = form.querySelector('[data-sample]')
    box.hidden = true
    const enabled = k => resolve(key, k)[1] === '1'
    if (!form.querySelector('#input-status').checked) {
      result.textContent = result.dataset.disabled
      return
    }
    const locale = document.documentElement.lang.startsWith('ru') ? 'ru-ru' : 'en-gb'
    const names = ['price','stock'].filter(enabled).map(k => form.querySelector('label[for="input-' + k + '"]').textContent.trim())
    let groups = sample.groups.filter(g => enabled(g === 'deal' ? 'offers' : /^[aof]\d+$/.test(g) ? ({ a:'attributes',o:'options',f:'native' })[g[0]] : g) &&
      resolve(key, g + '.visible')[1] !== '0')
    const order = g => Number(resolve(key, g + '.order')[1] || 500)
    groups.sort((a, b) => order(a) - order(b))
    const remaining = new Set(groups)
    const ordered = []
    for (let g of groups) {
      const path = []
      while (remaining.delete(g)) {
        path.push(g)
        g = resolve(key,g+'.requires')[1]
      }
      ordered.push(...path.reverse())
    }
    groups = ordered
    for (const g of groups) names.push(resolve(key, g + '.' + locale)[1] || [...group.options].find(o => o.value === g)?.text || g)
    const cards = []
    for (const key of groups) {
      const values = (sample.examples?.[key] || []).filter(Boolean)
      const parent = resolve(scope.value,key+'.requires')[1]
      const depends = groups.includes(parent)
      if (!values.length && !depends) continue
      const card = document.createElement('div')
      card.className = 'col-md-6 text-break'
      const heading = document.createElement('strong')
      heading.textContent = resolve(scope.value,key+'.'+locale)[1] || [...group.options].find(o=>o.value===key)?.text || key
      card.append(heading)
      if (depends) {
        const hint = document.createElement('div')
        hint.className = 'text-primary'
        const name = resolve(scope.value,parent+'.'+locale)[1] || [...group.options].find(o=>o.value===parent)?.text || parent
        hint.textContent = requires.parentElement.firstChild.textContent.trim()+' · '+name
        card.append(hint)
      }
      if (values.length) card.append(document.createElement('br'),values.join(' · '))
      cards.push(card)
    }
    box.querySelector('[data-examples]').replaceChildren(...cards)
    box.hidden = !cards.length
    result.textContent = [result.dataset.products + ' ' + sample.total, ...names].join(' · ')
  }
  preview.onclick = async () => {
    pending?.abort()
    pending = new AbortController()
    const { signal } = pending
    sample = null
    form.querySelector('[data-sample]').hidden = true
    result.textContent = preview.dataset.loading
    try {
      const url = new URL(preview.dataset.preview, document.baseURI)
      url.searchParams.set('category_id', scope.value.slice(1))
      const response = await fetch(url, { signal })
      const data = await response.json()
      if (signal.aborted) return
      if (!response.ok || !Array.isArray(data.groups)) throw Error()
      sample = data
      showPreview()
    } catch {
      if (!signal.aborted) result.textContent = form.dataset.failure
    }
  }
  scope.onchange = () => {
    pending?.abort()
    sample = null
    form.querySelector('[data-sample]').hidden = true
    result.textContent = ''
    if (targets) {
      for (const option of targets.options) {
        option.selected = false
        option.disabled = option.value === scope.value
      }
      targets.onchange()
    }
  }
  if (targets) {
    const selected = () => [...targets.selectedOptions].map(o => o.value)
    targets.onchange = () => {
      const direct = new Set(selected())
      const affected = []
      for (const [id, option] of sources) {
        let cursor = id
        const seen = new Set()
        while (sources.has(cursor) && !seen.has(cursor)) {
          if (direct.has(cursor)) {
            const item = document.createElement('li')
            item.textContent = option.text
            affected.push(item)
            break
          }
          seen.add(cursor)
          cursor = sources.get(cursor).dataset.parent
        }
      }
      form.querySelector('[data-affected]').replaceChildren(...affected)
      bulk.disabled = !direct.size
    }
    const mode = form.querySelector('[data-bulk-mode]')
    const undo = form.querySelector('[data-bulk-undo]')
    const source = form.querySelector('[data-bulk-source]')
    function syncMode() {
      for (const label of form.querySelectorAll('[data-bulk-setting]')) label.hidden = mode.value!=='flag'
      source.textContent = mode.value==='flag' ? '' : [scope.selectedOptions[0].text,
        ...(mode.value==='group' ? [group.selectedOptions[0]?.text] : [])].join(' · ')
    }
    for (const el of [scope,mode,group]) el.addEventListener('change',syncMode)
    syncMode()
    bulk.onclick = () => {
      const ids = selected()
      if (ids.length && confirm(bulk.dataset.confirm + '\n\n' + ids.map(id => sources.get(id).text).join('\n'))) {
        const previous = JSON.parse(input.value)
        const template = resolvedFields(scope.value)
        const prefix = group.value+'.'
        for (const id of ids) {
          const next = {...profiles[id]}
          if (mode.value==='flag') {
            const key = form.querySelector('[data-bulk-field]').value
            const value = form.querySelector('[data-bulk-value]').value
            if (value==='') delete next[key]
            else next[key] = value
          } else if (mode.value==='group') {
            for (const key of Object.keys(next)) if (key.startsWith(prefix)) delete next[key]
            for (const [key,value] of Object.entries(template)) if (key.startsWith(prefix)) next[key] = value
          } else {
            profiles[id] = {...template}
            continue
          }
          if (Object.keys(next).length) profiles[id] = next
          else delete profiles[id]
        }
        update(profiles[scope.value] || {})
        undo.hidden = false
        undo.onclick = () => {
          for (const id of ids) {
            if (previous[id]) profiles[id] = previous[id]
            else delete profiles[id]
          }
          update(profiles[scope.value] || {})
        }
        scope.onchange()
      }
    }
  }
  render()
  if (!reset) return
  const snapshot = () => new URLSearchParams(new FormData(form)).toString()
  let saved = snapshot()
  let leaving = false

  form.addEventListener('shown.bs.tab', () => {
    for (const panel of [history, copies]) panel.hidden = !panel.classList.contains('active')
    form.querySelector('[data-history-scope]').hidden = history.hidden && copies.hidden
  })
  const updateDraft = () => {
    unsaved.hidden = saved === snapshot()
    message.hidden = true
  }
  form.addEventListener('change', updateDraft)
  storefrontStatus.addEventListener('change', updateDraft)
  form.addEventListener('ocn:settings-reload', () => { leaving = true })
  window.addEventListener('beforeunload', event => {
    if (!leaving && !unsaved.hidden) {
      event.preventDefault()
      event.returnValue = ''
    }
  })
  reset.addEventListener('click', () => {
    if (form.hasAttribute('aria-busy') || !confirm(reset.dataset.confirm)) return
    leaving = true
    location.reload()
  })

  form.addEventListener('submit', async event => {
    event.preventDefault()
    if (form.hasAttribute('aria-busy')) return
    const data = new FormData(form)
    const close = event.submitter?.value === 'save_close'
    message.hidden = true
    form.setAttribute('aria-busy', 'true')
    form.inert = true
    storefrontStatus.inert = true
    try {
      const send = () => fetch(form.action, { method: 'POST', body: data })
      let response = await send()
      let result = await response.json()
      if (result.review) {
        if (!confirm(form.dataset.review + '\n\n' + result.examples.join('\n\n'))) return
        data.set('review', result.review)
        response = await send()
        result = await response.json()
      }
      if (response.ok && result.success) {
        form.elements.revision.value = result.revision
        saved = snapshot()
        unsaved.hidden = true
        if (close) {
          leaving = true
          return location.assign(root.querySelector('[data-back]').href)
        }
        history.dispatchEvent(new Event('ocn:settings-saved'))
        message.className = 'alert alert-success'
        message.textContent = result.success
      } else {
        message.className = 'alert alert-danger'
        message.textContent = result.error?.warning || form.dataset.failure
      }
    } catch {
      message.className = 'alert alert-danger'
      message.textContent = form.dataset.failure
    } finally {
      form.inert = false
      storefrontStatus.inert = false
      form.removeAttribute('aria-busy')
      if (!leaving) {
        message.hidden = false
        message.scrollIntoView({ block: 'nearest' })
      }
    }
  })
})()
