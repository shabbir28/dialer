import assert from 'node:assert/strict'
import { mkdir, writeFile } from 'node:fs/promises'
import { fileURLToPath } from 'node:url'
import { readContract, assertValid } from '../../tests/contract.mjs'

const uuid = /^[a-f\d]{8}-[a-f\d]{4}-[1-8][a-f\d]{3}-[89ab][a-f\d]{3}-[a-f\d]{12}$/i
const phase = process.env.DIALER_UI_CAPTURE
const widths = phase === 'design-final' ? [1920,1440,1366,1280,1024,768,390] : [1920,1440,1280,1024,768,390]
if (phase && !['before', 'after', 'navigation', 'compact', 'modules', 'operations','reference','design-before','design-pass1','design-pass2','design-final'].includes(phase)) throw new Error('Unknown capture set')
const evidence = new URL(
  phase ? '../../.local/phase02/' + phase + '/' : '../../.local/workspace-ui/',
  import.meta.url,
)

export async function observeContracts() {
  const { raw, resolved } = await readContract()
  const endpoints = Object.entries(resolved.paths)
    .map(([template, methods]) => ({
      template,
      methods,
      pattern: template.split('/').map((v) => (/^\{.*\}$/.test(v) ? null : v)),
    }))
    .sort((a, b) => a.pattern.filter((x) => x === null).length - b.pattern.filter((x) => x === null).length)
  const counts = new Map(),
    failures = [],
    pending = new Set()
  const check = (request, response, chunks) => {
    const url = new URL(request.url, 'http://127.0.0.1')
    const segments = url.pathname.split('/')
    const route = endpoints.find(
      (e) =>
        e.pattern.length === segments.length && e.pattern.every((v, i) => v === null || segments[i] === v),
    )
    const method = request.method.toLowerCase()
    const status = response.statusCode
    const label = method.toUpperCase() + ' ' + (route?.template ?? 'unregistered API route') + ' ' + status
    try {
      const operation = route?.methods[method]
      assert.ok(operation, 'Missing OpenAPI operation')
      const contract = operation.responses[String(status)] ?? operation.responses.default
      assert.ok(contract, 'Undocumented response status')
      assert.ok(
        status < 400 ||
          (route.template === '/api/v1/auth/me' && status === 401) ||
          (route.template === '/api/v1/ready' && status === 503),
        'Unexpected HTTP failure',
      )
      const requestId = response.headers['x-request-id']
      const body = JSON.parse(Buffer.concat(chunks).toString('utf8'))
      assert.match(requestId ?? '', uuid, 'Missing response request ID')
      const media = contract.content?.['application/json']
      assert.ok(media?.schema, 'Response schema unavailable')
      if (route.template === '/api/v1/openapi.json' && method === 'get' && status === 200) {
        assert.deepEqual(body, raw, 'Served OpenAPI document differs from source')
      } else {
        assert.equal(body.meta?.request_id, requestId, 'Response correlation mismatch')
      }
      assertValid(media.schema, body, 'OpenAPI schema mismatch')
      counts.set(label, (counts.get(label) ?? 0) + 1)
    } catch (error) {
      // Keep request URLs, bodies, identities, signing responses and cookies out of diagnostics.
      const raw = String(error.message).split('\n')[0]
      const detail = raw.startsWith('OpenAPI schema mismatch')
        ? raw.replace(/[^a-zA-Z\d /:.,\-\[\]]/g, '').slice(0, 240)
        : raw.startsWith('response.')
          ? 'Response body was unavailable'
          : raw.slice(0, 120)
      failures.push(label + ' — ' + (error instanceof SyntaxError ? 'Invalid JSON response' : detail))
    }
  }
  return {
    // Observe the loopback proxy bytes before Chromium releases a response during navigation.
    capture(response, request) {
      if (request.headers['x-lab-contract-check'] !== 'main-page') return
      const chunks = []
      let complete
      const task = new Promise(resolve => {complete = resolve})
      pending.add(task)
      response.on('data', chunk => chunks.push(chunk))
      response.once('end', () => check(request, response, chunks))
      response.once('close', () => {
        if (!response.complete) failures.push('Incomplete local API response')
        pending.delete(task)
        complete()
      })
    },
    async drain() {
      await Promise.all([...pending])
    },
    async finish(paths) {
      await this.drain()
      const result = {
        checkedAt: new Date().toISOString(),
        screens: paths,
        widths,
        viewportScreenChecks: paths.length * widths.length,
        singlePageScrollChecks: paths.length * widths.length,
        operations: Object.fromEntries(counts),
        failures,
      }
      await mkdir(evidence, { recursive: true })
      await writeFile(new URL('authenticated-routes.json', evidence), JSON.stringify(result, null, 2))
      if (failures.length) throw new Error([...new Set(failures)].join('\n'))
      console.log(
        'Validated ' +
          paths.length +
          ' authenticated screens and ' +
          [...counts.values()].reduce((a, b) => a + b, 0) +
          ' local HTTP responses against OpenAPI (' +
          counts.size +
          ' operation/status combinations).',
      )
    },
  }
}

export async function verifyDashboard(page) {
  for (const name of ['Live calls', 'Live activity', 'Agent status']) {
    await page.getByRole('heading', { name, exact: true }).waitFor()
  }
  await page.getByLabel('Key metrics').waitFor()
  await page.getByText('Active calls', { exact: true }).waitFor()
  await page.getByText('API healthy').or(page.getByText('API unavailable')).waitFor()
}

export async function inspectRoutes({ page, origin, observer }) {
  await page.waitForLoadState('networkidle')
  await observer.drain()
  await page.goto(origin + '/admin')
  await page.getByRole('heading', { name: 'Dashboard',exact:true }).waitFor()
  await page.waitForLoadState('networkidle')
  const nav = page.getByRole('navigation', {name:'Workspace navigation',exact:true})
  await page.setViewportSize({ width:1280, height:640 })
  for (const [group, links] of Object.entries({
    'Lists & DNC':['Lead Lists','Do Not Call','Blacklist'],
    Outbound:['Caller ID Sources','Transfer Destinations','Remote Agents','SIP Trunks','Extensions'],
    Inbound:['Numbers','IVR','Queues','Conferences','Voicemail'],
    Access:['Users','Roles','API Keys','User Groups','Security'],
    Settings:['Dial Patterns','Audio Library','Soundboards','Time Conditions','Scripts','Dispositions','Pause Codes','Custom Fields','Lead Filters','Softphone','Global Settings'],
  })) {
    const section = nav.locator('section').filter({has:page.getByRole('button',{name:group,exact:true})})
    // The sidebar is an accordion: open this group (which closes the others) before checking it.
    const toggle = section.getByRole('button',{name:group,exact:true})
    if (await toggle.getAttribute('aria-expanded') === 'false') await toggle.click()
    assert.equal(await nav.locator('button[aria-expanded="true"]').count(),1,'Only the selected navigation group expands')
    for(const link of links) assert.equal(await section.getByRole('link',{name:link,exact:true}).count(),1,group+' / '+link)
  }
  const paths = await nav.locator('a[href]')
    .evaluateAll((items) => [...new Set(items.map((item) => new URL(item.href).pathname))])
  assert.equal(paths.length,34,'Expected the reference administration destinations')
  const symbols = await nav.locator('a[href]').evaluateAll(links =>
    links.map(link => link.querySelector('svg[aria-hidden="true"]')?.innerHTML))
  assert.ok(symbols.every(Boolean), 'Each sidebar destination needs a decorative icon')
  assert.equal(new Set(symbols).size, paths.length, 'Each destination has a distinct symbol')
  assert.equal(await page.locator('.sidebar .org-switch, .sidebar .side-foot, .topbar .top-lab').count(), 0)
  for (const label of ['Dashboard','Reports','Campaigns','Search Lead','Lead Vendors']) {
    assert.equal(await nav.getByRole('link',{name:label,exact:true}).count(),1)
  }
  await page.setViewportSize({width:390,height:844})
  await page.getByRole('button',{name:'Open navigation'}).click()
  const mobile = page.getByRole('navigation',{name:'Mobile workspace navigation'})
  assert.equal(await page.locator('.mobile-nav .org-switch, .mobile-nav .side-foot').count(), 0)
  assert.equal(await page.evaluate(()=>getComputedStyle(document.documentElement).overflowY),'hidden','Opening the drawer must lock background scrolling')
  if (['operations','reference','design-final'].includes(phase)) {
    await mkdir(evidence, { recursive: true })
    await page.screenshot({ path: fileURLToPath(new URL('mobile-navigation-390.png', evidence)) })
  }
  const mobileDialog = page.getByRole('dialog')
  await mobileDialog.getByRole('button',{name:'Switch to light theme'}).click()
  await page.keyboard.press('Escape')
  await page.setViewportSize({width:1440,height:960})
  assert.equal(await page.getByRole('button',{name:'Switch to light theme'}).getAttribute('aria-pressed'),'true')
  await page.getByRole('button',{name:'Switch to dark theme'}).click()
  await page.setViewportSize({width:390,height:844})
  await page.getByRole('button',{name:'Open navigation'}).click()
  const outbound = mobile.getByRole('button',{name:'Outbound',exact:true})
  if (await outbound.getAttribute('aria-expanded') === 'false') await outbound.click()
  await mobile.getByRole('link',{name:'SIP Trunks',exact:true}).click()
  await page.getByRole('heading',{name:'SIP Trunks',exact:true}).first().waitFor()
  assert.equal(await page.getByRole('dialog').count(),0)
  await page.setViewportSize({width:1440,height:960})
  await page.getByRole('button',{name:'Search workspace'}).click()
  const searchResults = await page.getByRole('dialog').getByRole('link').evaluateAll(
    items => items.map(item=>new URL(item.href).pathname))
  for (const path of [...searchResults,'/supervisor/reports']) if (!paths.includes(path)) paths.push(path)
  await page.keyboard.press('Escape')
  assert.ok(
    ['/admin/monitoring', '/admin/leads', '/admin/reports', '/agent', '/supervisor'].every((path) =>
      paths.includes(path),
    ),
    'Expected protected routes in admin navigation',
  )
  const seen = []
  const openedForms = {}
  const layoutFailures = []
  await mkdir(evidence, { recursive: true })
  for (const path of paths) {
    await page.waitForLoadState('networkidle')
    await observer.drain()
    await page.goto(origin + path)
    await page.locator('main h1').first().waitFor()
    await page.waitForLoadState('networkidle')
    assert.equal(new URL(page.url()).pathname, path, 'Unexpected route redirect: ' + path)
    assert.equal(await page.locator('main .skeleton').count(), 0, 'Pending workspace read: ' + path)
    assert.deepEqual(
      await page.locator('main [role=alert]').allTextContents(),
      [],
      'Workspace page displayed an error: ' + path,
    )
    if (path === '/admin/dashboard') await verifyDashboard(page)
    if (path === '/admin/dialplan-entries') {
      const preview = page.getByRole('region', {name:'Route simulation'})
      await preview.getByLabel('Dialplan context').fill('unused_test')
      await preview.getByLabel('Test extension').fill('820')
      await preview.getByRole('button',{name:'Preview route'}).click()
      await preview.getByText('No enabled entry matches this context and extension.').waitFor()
    }
    if (path === '/admin/reports') {
      assert.equal(await page.locator('.report-list button').count(),32)
      await page.getByRole('button',{name:'Performance',exact:true}).click()
      assert.equal(await page.locator('.report-list button').count(),16)
      await page.getByRole('searchbox',{name:'Search reports'}).fill('timesheet')
      await page.locator('.report-list button').click()
      await page.getByText('No closed agent intervals in this period',{exact:true}).or(page.locator('.data-panel tbody tr').first()).first().waitFor()
      await page.getByRole('button',{name:'All reports',exact:true}).click()
      await page.getByRole('searchbox',{name:'Search reports'}).fill('')
      await page.getByRole('button',{name:'All',exact:true}).click()
      await page.getByRole('button',{name:/^Inbound SLA /}).click()
      // Inbound SLA reads saved workspace observations; it no longer offers a replay selector.
      await page.getByRole('heading',{name:'Inbound SLA',level:1,exact:true}).waitFor()
      await page.getByLabel('SLA target').waitFor()
      await page.waitForLoadState('networkidle')
      assert.equal(await page.locator('main [role=alert]').count(),0,'Inbound SLA report error')
      if (phase==='reference') await page.screenshot({path:fileURLToPath(new URL('inbound-sla.png',evidence))})
      await page.getByRole('button',{name:'All reports',exact:true}).click()
    }
    if (path === '/agent') {
      await page.getByLabel('Call-state preview').selectOption('Connected')
      await page.getByLabel('Training notes').fill('Synthetic exercise')
      await page.getByLabel('Disposition preview').selectOption('Information provided')
      await page.getByRole('button', { name: 'Reset exercise' }).click()
      assert.equal(await page.getByLabel('Training notes').inputValue(), '')
    }
    for (const tabs of await page.locator('main .tabs').all()) {
      const initial = await tabs.locator('[aria-pressed=true]').textContent()
      for (const tab of await tabs.getByRole('button').all()) {
        try {
          await tab.click()
        } catch (cause) {
          throw new Error('Tab interaction failed on '+path+' at '+page.viewportSize().width+'px: '+await tab.textContent(), {cause})
        }
        await page.waitForLoadState('networkidle')
        await observer.drain()
        assert.equal(await page.locator('main [role=alert]').count(),0,'Tab error on '+path)
      }
      if(initial) await tabs.getByRole('button',{name:initial,exact:true}).click()
      await page.waitForLoadState('networkidle')
    }
    const formActions = page.locator('main .page-intro').getByRole('button', {
      name: /^(New .+|Add user|Register agent|Add campaign|Add asset|Create list|Add destination|Create policy|Record request|Record outcome|Register sample|Issue credential|Add rate version|Record consent|Date range|Add organization)$/,
    })
    for (const action of await formActions.all()) {
      if (!(await action.isEnabled())) continue
      const label = (await action.textContent()).trim()
      await action.click()
      const form = page.getByRole('dialog').or(page.getByRole('region',{name:'Record editor'}))
      const prerequisite = path === '/admin/recordings' && label === 'Register sample'
        ? page.locator('main .panel').filter({hasText:'Replay a synthetic call before registering its sample.'}).last()
        : page.getByRole('status').filter({hasText:'Add an authorized lead'})
      await form.or(prerequisite).waitFor()
      const evidence = openedForms[path] ??= []
      if (await prerequisite.isVisible()) {
        assert.ok(['/admin/callbacks','/admin/dispositions','/admin/recordings'].includes(path))
        await prerequisite.getByRole('button',{name:'Close'}).click()
        evidence.push(label + ' (missing prerequisite)')
      } else {
        assert.ok(await form.locator('button').count(), 'Missing dialog controls on ' + path)
        if (path === '/admin/ivr' && label === 'New menu') {
          await form.getByRole('button', {name:'Digits',exact:true}).click()
          assert.equal(await form.getByRole('combobox', {name:/^Digit [0-9]$/}).count(),10)
          await form.getByRole('button', {name:'When nothing works',exact:true}).click()
          await form.getByLabel('Unrecognized digit or no input').selectOption('')
          await form.getByRole('button', {name:'Caller’s view',exact:true}).click()
          await form.getByText('Otherwise — End the menu',{exact:true}).waitFor()
        }
        await page.keyboard.press('Escape')
        await form.waitFor({state:'hidden'})
        evidence.push(label)
      }
    }
    for (const panel of await page.locator('main .data-panel').all()) {
      const search = panel.locator('.table-toolbar input').first()
      await search.fill('no-matching-synthetic-record-34859')
      await panel.getByRole('heading', { name: 'No matching records' }).waitFor()
      await search.fill('')
      const filter = panel.locator('.table-toolbar .select-wrap select')
      if(await filter.count() && await filter.locator('option').count()>1) {
        await filter.selectOption({index:1})
        await filter.selectOption({index:0})
      }
      const next = panel.getByRole('button',{name:'Next page'})
      if(await next.count() && await next.isEnabled()) {
        await next.click()
        await panel.getByRole('button',{name:'Previous page'}).click()
      }
      await panel.getByRole('button', { name: /Choose columns/ }).click()
      const dialog = page.getByRole('dialog', { name: 'Visible columns' })
      const column = dialog.getByRole('checkbox').first()
      if (await column.isEnabled()) {
        await column.uncheck()
        await column.check()
      }
      await page.keyboard.press('Escape')
      const sort = panel.locator('th button').first()
      if (await sort.count()) await sort.click()
    }
    await page.locator('main h1').first().click()
    for (const width of widths) {
      const designHeights = {1920:1080,1440:900,1366:768}
      await page.setViewportSize({ width, height: width === 390 ? 844 : (phase === 'design-final' && designHeights[width]) || 960 })
      await page.evaluate(
        () => new Promise((done) => requestAnimationFrame(() => requestAnimationFrame(done))),
      )
      const measurements = await page.evaluate(() => {
        const limit = document.documentElement.clientWidth
        const headings = [...document.querySelectorAll('main h1')]
        const controls = [...document.querySelectorAll('.topbar button, .topbar a, .station-context select, .station-context label, .station-head a, .station-head button')].filter(
          (element) => element.getBoundingClientRect().width > 0,
        )
        const clipped = [...headings, ...controls]
          .filter((element) => {
            const bounds = element.getBoundingClientRect()
            return bounds.left < -0.5 || bounds.right > limit + 1
          })
          .map(
            (element) =>
              element.tagName + ' ' + (element.getAttribute('aria-label') ?? 'heading or navigation'),
          )
        // Report element types/classes only. Exclude content inside deliberately scrollable tables.
        const overflowing = [...document.querySelectorAll('main *')].filter(
          (el) => !el.closest('.table-scroll') && el.getBoundingClientRect().right > limit + 1,
        )
        return {
          width: limit,
          documentWidth: document.documentElement.scrollWidth,
          clipped,
          verticalScrollers: [...document.querySelectorAll('body *')].filter(el =>
            el.clientHeight > 0 && el.scrollHeight > el.clientHeight + 1 &&
            !el.matches('textarea,select,input') && ['auto','scroll'].includes(getComputedStyle(el).overflowY)
          ).map(el => el.tagName + '.' + el.className).slice(0,5),
          overflowing: overflowing.slice(0, 4).map((el) => el.tagName + '.' + el.className),
        }
      })
      if (measurements.documentWidth > width + 1 || measurements.clipped.length || measurements.verticalScrollers.length)
        layoutFailures.push(path + ' ' + width + ' ' + JSON.stringify(measurements))
      if (
        (phase && (width === 1440 || width === 390)) ||
        (path === '/admin/dashboard' && (width === 1440 || width === 390)) ||
        (['/admin/leads', '/admin/dnc', '/admin/blacklist', '/admin/campaigns', '/admin/load-balancing', '/admin/sip-profiles', '/admin/dialplan-entries'].includes(path) && (width === 1440 || width === 390)) ||
        (width === 1440 && ['/admin/reports', '/admin/monitoring'].includes(path))
      ) {
        const slug = path === '/' ? 'overview' : path.slice(1).replaceAll('/', '-')
        await page.evaluate(() => window.scrollTo({ top: 0, behavior: 'instant' }))
        await page.screenshot({
          path: fileURLToPath(new URL('authenticated-' + slug + '-' + width + '.png', evidence)),
          fullPage: !phase,
        })
        if (['compact','operations','reference'].includes(phase) && path === '/admin/dashboard' && width === 1440) {
          await page.getByRole('button', { name: 'Switch to light theme' }).click()
          await page.locator('html[data-theme="light"]').waitFor()
          await page.screenshot({ path: fileURLToPath(new URL('dashboard-light-1440.png', evidence)) })
          await page.getByRole('button', { name: 'Switch to dark theme' }).click()
        }
      }
    }
    seen.push(path)
  }
  await page.setViewportSize({ width: 1280, height: 900 })
  await page.waitForLoadState('networkidle')
  await observer.drain()
  await page.goto(origin + '/admin')
  await page.getByRole('heading', { name: 'Dashboard',exact:true }).waitFor()
  assert.deepEqual(layoutFailures, [], 'Responsive layout failures')
  await writeFile(new URL('dialog-checks.json', evidence), JSON.stringify(openedForms, null, 2))
  return seen
}
