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

  const stats = document.getElementById('ocf-stats')
  const toggle = stats.querySelector('[data-toggle-stats]')
  const note = stats.querySelector('[role=status]')
  const table = stats.querySelector('[data-stats-table]')
  const axis = find('[data-axis]')
  const names = new Map([...axis.options].map(o=>[o.value,o.text]))
  const report = stats.querySelector('[data-report]')
  const category = stats.querySelector('[data-stats-category]')
  const days = stats.querySelector('[data-stats-days]')
  const download = stats.querySelector('[data-stats-csv]')
  const labels = report.dataset
  names.set('price',labels.price)
  function describe(key,values) {
    if (!key.startsWith('ocf_')) return names.get(key) || key
    return key.split(' & ').map(part=>{
      const [raw,value] = part.slice(4).split('=')
      const group = raw.replace(/_(from|to)$/,'')
      const lower = raw==='min' || raw.endsWith('_from')
      const upper = raw==='max' || raw.endsWith('_to')
      const name = ['min','max'].includes(group) ? labels.price : names.get(group) || group
      if (lower || upper) return name+' '+(lower ? labels.from : labels.to)+' *'
      if (['stock','fresh','reviews','deal'].includes(group) && value==='1') return name
      const type = group.replace(/\d+$/,'')
      return name+' · '+value.split(',').map(id=>{
        const title = values[type]?.[id]
        return title ? title+' (#'+id+')' : id
      }).join(', ')
    }).join(' + ')
  }
  function exportReport(rows) {
    const field = value => {
      let text = String(value)
      if (/^\s*[=+@-]/.test(text) || /^[\t\r\n]/.test(text)) text = "'"+text
      return '"'+text.replaceAll('"','""')+'"'
    }
    const csv = rows.map(row=>row.map(field).join(';')).join('\r\n')
    const link = document.createElement('a')
    link.href = URL.createObjectURL(new Blob(['\uFEFF',csv],{type:'text/csv;charset=utf-8'}))
    link.download = 'ocn-filter-report-'+category.value+'-'+days.value+'.csv'
    link.click()
    setTimeout(()=>URL.revokeObjectURL(link.href),10000)
  }
  async function loadReport(change=false) {
    if (toggle.disabled) return
    toggle.disabled = category.disabled = days.disabled = download.disabled = true
    table.hidden = true
    for (const total of report.querySelectorAll('[data-stat]')) total.textContent='—'
    note.textContent = panel.dataset.wait
    try {
      const result = await request({category:category.value,days:days.value,...(change ? {kind:'stats_toggle',enabled:toggle.value} : {kind:'stats'})})
      toggle.hidden = false
      toggle.value = result.enabled ? '0' : '1'
      toggle.textContent = result.enabled ? stats.dataset.off : stats.dataset.on
      report.hidden = table.hidden = !result.enabled
      note.textContent = ''
      if (!result.enabled) return
      const rows = [[category.parentElement.firstChild.textContent.trim(),days.parentElement.firstChild.textContent.trim(),labels.metric,labels.label,labels.count]]
      const add = (...cells)=>rows.push([category.selectedOptions[0].text,days.value,...cells])
      for (const total of report.querySelectorAll('[data-stat]')) {
        total.textContent = result.report[total.dataset.stat]
        add(total.parentElement.firstChild.textContent.trim(),'',total.textContent)
      }
      for (const list of table.querySelectorAll('[data-metric]')) {
        const entries = Object.entries(result.report[list.dataset.metric] || {})
        list.replaceChildren()
        for (const [key,count] of entries) {
          const row = document.createElement('li')
          row.className = 'list-group-item d-flex justify-content-between gap-2 text-break'
          const total = document.createElement('strong')
          total.textContent = count
          const label = describe(key,result.labels)
          row.append(label,total)
          add(list.previousElementSibling.textContent,label,count)
          list.append(row)
        }
        if (!entries.length) list.textContent = '—'
      }
      download.onclick = ()=>exportReport(rows)
      download.disabled = false
    } catch {
      note.textContent = panel.dataset.fail
    } finally {
      toggle.disabled = category.disabled = days.disabled = false
    }
  }
  category.onchange = days.onchange = ()=>loadReport()
  stats.ontoggle = () => { if (stats.open) loadReport() }
  toggle.onclick = () => loadReport(true)
  find('[data-add-axis]').onclick = () => {
    const input = form.elements.axes
    const text = input.value.trim()
    input.value = (text ? text + '\n' : '') + 'ocf_' + axis.value + '=*'
    input.dispatchEvent(new Event('input',{bubbles:true}))
    input.focus()
  }

  const matches = find('[data-matches]')
  function options(select, items) {
    select.replaceChildren(new Option('—',''))
    for (const item of items) select.add(new Option(item.name + ' (#' + item.id + ')',item.id))
  }

  function renderMatches({targets, values}) {
    for (const item of values) {
      const row = document.createElement('label')
      row.className = 'row align-items-center border-top py-2 mx-0'
      const text = document.createElement('span')
      text.className = 'col-md-6 text-break'
      text.textContent = item.name + ' (' + item.count + ')'
      const select = document.createElement('select')
      select.name = item.key
      select.className = 'form-select'
      options(select,targets)
      select.options[0].textContent = matches.dataset.skip
      select.value = item.suggest
      const cell = document.createElement('span')
      cell.className = 'col-md-6'
      cell.append(select)
      row.append(text,cell)
      matches.append(row)
    }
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
      if (action === 'map_options' || action === 'map_values') {
        const result = await request({...params,kind:action})
        status.textContent = ''
        if (action === 'map_options') {
          options(form.elements.map_attribute, result.attributes)
          options(form.elements.map_group, result.groups)
          if (!result.attributes.length || !result.groups.length) status.textContent = matches.dataset.empty
        } else renderMatches(result)
      } else if (action === 'inspect') {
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
    const automatic = kind.value === 'rules'
    find('[data-rules]').hidden = !automatic
    for (const input of find('[data-rules]').querySelectorAll('input,select')) input.disabled = !automatic
    find('[data-manual-help]').hidden = automatic
    form.elements.axes.placeholder = automatic ? 'ocf_brand=*\\nocf_o804=8201,8202'.replace('\\n','\n') : 'ocf_brand=1:A,2:B'
    const slug = form.elements.slug
    if (automatic && slug.value === 'pick-{id}') slug.value = '{category}-{name}-{id}'
    else if (!automatic && slug.value === '{category}-{name}-{id}') slug.value = 'pick-{id}'
    find('[data-shared]').hidden = kind.value !== 'assign'
    find('[data-header]').textContent = kind.value === 'assign' ? 'product_id;filter_id' : 'category;language;slug;source;h1;title;meta;body;image;popular'
    if (kind.value === 'undo') run('history')
  }
  panel.querySelectorAll('[data-read]').forEach(b => b.addEventListener('click', () => run(b.dataset.read)))
  kind.addEventListener('change',change)
  form.addEventListener('input',reset)
  form.addEventListener('change', event => {
    if (!event.target.name.startsWith('map_')) return
    matches.replaceChildren()
    if (['map_category','map_language'].includes(event.target.name)) {
      options(form.elements.map_attribute, [])
      options(form.elements.map_group, [])
      if (form.elements.map_category.value) run('map_options')
    } else if (form.elements.map_attribute.value && form.elements.map_group.value) run('map_values')
  })
  form.addEventListener('submit',e => { e.preventDefault(); run('preview') })
  ack.addEventListener('change',() => { apply.disabled = !pending || !ack.checked })
  apply.addEventListener('click',() => { if (ack.checked && pending) run('apply') })
  complete.querySelector('button').addEventListener('click',() => {
    history.replaceState(null,'','#ocf-batch')
    location.reload()
  })
  document.querySelector('[data-tools]').addEventListener('click', event => {
    event.preventDefault()
    panel.open = true
    panel.querySelector('summary').focus()
    panel.scrollIntoView({block:'start'})
  })
  if (location.hash === '#ocf-batch') panel.open = true
  change()
})()
