(() => {
  const panel = document.getElementById('ocf-batch')
  const find = selector => panel.querySelector(selector)
  const form = find('form')
  const kind = form.elements.kind
  const review = find('[data-review-batch]')
  const ack = find('[type=checkbox]')
  const apply = find('[data-apply]')
  const status = find('[role=status]')
  const list = find('[data-results]')
  const complete = find('[data-complete]')
  let pending
  let busy = false

  function reset() {
    status.classList.remove('text-danger')
    pending = null
    ack.checked = false
    apply.disabled = true
    review.hidden = true
    status.textContent = ''
    list.replaceChildren()
  }

  function rows(data) {
    for (const [code, text, title] of data.rows) {
      const row = document.createElement('li')
      row.className = 'list-group-item'
      if (['batch_draft','batch_add','batch_ok'].includes(code)) row.classList.add('list-group-item-success')
      else if (!['batch_skip','batch_index'].includes(code)) row.classList.add('list-group-item-warning')
      const label = document.createElement('strong')
      label.textContent = title
      row.append(label, ' ', text)
      list.append(row)
    }
  }

  async function request(params) {
    const response = await fetch(panel.dataset.url, {method: 'POST', body: new URLSearchParams(params)})
    if (!response.ok) throw new Error(panel.dataset.fail)
    const result = await response.json()
    if (result.error) throw new Error(result.error.warning)
    return result
  }

  async function run(action) {
    if (busy) return
    busy = true
    const payload = pending
    reset()
    panel.setAttribute('aria-busy','true')
    status.textContent = panel.dataset.wait
    const controls = [...panel.querySelectorAll('button, select, input, textarea')].filter(el => !el.matches(':disabled'))
    const params = Object.fromEntries(new FormData(form))
    controls.forEach(el => { el.disabled = true })
    try {
      if (action === 'inspect') {
        const data = await request({kind:action})
        rows(data)
        let i = 0
        if (!data.busy) {
          for (const page of data.ids) {
            status.textContent = panel.dataset.wait + ' ' + (++i) + '/' + data.ids.length
            rows(await request({kind:action, page}))
          }
        }
        status.textContent = ''
      } else if (action === 'export') {
        const {csv} = await request({kind:action})
        const link = document.createElement('a')
        link.href = URL.createObjectURL(new Blob([csv], {type:'text/csv;charset=utf-8'}))
        link.download = 'ocn-filters.csv'
        link.click()
        setTimeout(() => URL.revokeObjectURL(link.href), 10000)
        status.textContent = ''
      } else if (action === 'history') {
        const select = form.elements.undo
        select.replaceChildren(new Option(panel.dataset.none,''))
        const data = await request({kind:action})
        if (data.history.length) select.replaceChildren(new Option('—',''))
        for (const item of data.history) {
          const option = new Option('#' + item.id + ' · ' + item.created + ' · ' + item.label + (item.undone ? ' · ' + panel.dataset.done : ''),item.id)
          option.disabled = !!item.undone
          select.add(option)
        }
        status.textContent = ''
      } else if (action === 'apply') {
        if (!payload || !(await request({...payload, ack:'1'})).success) throw new Error(panel.dataset.fail)
        complete.hidden = false
        status.textContent = ''
        if (kind.value === 'undo') form.elements.undo.value = ''
      } else {
        if (['import','assign'].includes(params.kind)) {
          const file = find('[type=file]').files[0]
          if (!file || file.size > 1048576) throw new Error(panel.dataset.format)
          params.csv = new TextDecoder('utf-8',{fatal:true}).decode(await file.arrayBuffer())
        }
        const result = await request(params)
        rows(result)
        status.textContent = panel.dataset.count + ' · ' + result.count
        if (result.count) {
          pending = {...params, ticket:result.ticket}
          review.hidden = false
        }
      }
    } catch (e) {
      status.textContent = e instanceof SyntaxError ? panel.dataset.fail : e.message
      status.classList.add('text-danger')
    } finally {
      controls.forEach(el => { el.disabled = false })
      apply.disabled = true
      busy = false
      panel.removeAttribute('aria-busy')
    }
  }

  function change() {
    reset()
    for (const field of form.querySelectorAll('fieldset')) {
      field.hidden = field.disabled = !field.dataset.kind.split(' ').includes(kind.value)
    }
    find('[data-shared]').hidden = kind.value !== 'assign'
    find('[data-header]').textContent = kind.value === 'assign' ? 'product_id;filter_id' : 'category;language;slug;source;h1;title;meta;body;image;popular'
    if (kind.value === 'undo') run('history')
  }
  panel.querySelectorAll('[data-read]').forEach(b => b.addEventListener('click', () => run(b.dataset.read)))
  kind.addEventListener('change',change)
  form.addEventListener('input',reset)
  form.addEventListener('submit',e => { e.preventDefault(); run('preview') })
  ack.addEventListener('change',() => { apply.disabled = !pending || !ack.checked })
  apply.addEventListener('click',() => { if (ack.checked && pending) run('apply') })
  complete.querySelector('button').addEventListener('click',() => {
    history.replaceState(null,'','#ocf-batch')
    location.reload()
  })
  document.querySelector('[data-tools]').addEventListener('click', () => { panel.open = true })
  if (location.hash === '#ocf-batch') panel.open = true
  change()
})()
