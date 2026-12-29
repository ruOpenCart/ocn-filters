(() => {
  'use strict'

  const root = document.getElementById('ocn-filters-editor')
  if (!root) return
  const form = root.querySelector('#form-module')
  const message = form.querySelector('[data-message]')
  const history = form.querySelector('[data-settings-history]')
  const copies = form.querySelector('[data-settings-backups]')
  const reset = root.querySelector('[data-settings-reset]')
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
  function render() {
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
    } else render()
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
    const enabled = k => resolve(key, k)[1] === '1'
    if (!form.querySelector('#input-status').checked) {
      result.textContent = result.dataset.disabled
      return
    }
    const locale = document.documentElement.lang.startsWith('ru') ? 'ru-ru' : 'en-gb'
    const names = ['price','stock'].filter(enabled).map(k => form.querySelector('label[for="input-' + k + '"]').textContent.trim())
    const groups = sample.groups.filter(g => enabled(g === 'deal' ? 'offers' : /^[aof]\d+$/.test(g) ? ({ a:'attributes',o:'options',f:'native' })[g[0]] : g) &&
      resolve(key, g + '.visible')[1] !== '0')
    const order = g => Number(resolve(key, g + '.order')[1] || 500)
    groups.sort((a, b) => order(a) - order(b))
    for (const g of groups) names.push(resolve(key, g + '.' + locale)[1] || [...group.options].find(o => o.value === g)?.text || g)
    result.textContent = [result.dataset.products + ' ' + sample.total, ...names].join(' · ')
  }
  preview.onclick = async () => {
    pending?.abort()
    pending = new AbortController()
    const { signal } = pending
    sample = null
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
    bulk.onclick = () => {
      const ids = selected()
      if (ids.length && confirm(bulk.dataset.confirm + '\n\n' + ids.map(id => sources.get(id).text).join('\n'))) {
        update(resolvedFields(scope.value), ids)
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
  form.addEventListener('change', () => {
    unsaved.hidden = saved === snapshot()
    message.hidden = true
  })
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
    const close = event.submitter?.hasAttribute('data-close')
    message.hidden = true
    form.setAttribute('aria-busy', 'true')
    form.inert = true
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
      form.removeAttribute('aria-busy')
      if (!leaving) {
        message.hidden = false
        message.scrollIntoView({ block: 'nearest' })
      }
    }
  })
})()
