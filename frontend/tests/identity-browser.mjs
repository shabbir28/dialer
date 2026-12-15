import assert from 'node:assert/strict'
import { spawn, spawnSync } from 'node:child_process'
import { randomBytes } from 'node:crypto'
import { once } from 'node:events'
import { mkdir } from 'node:fs/promises'
import { existsSync } from 'node:fs'
import { createServer } from 'node:net'
import { get as httpGet } from 'node:http'
import { join } from 'node:path'
import { setTimeout as wait } from 'node:timers/promises'
import { fileURLToPath } from 'node:url'
import { chromium } from 'playwright-core'
import { preview } from 'vite'

const backend = fileURLToPath(new URL('../../backend/', import.meta.url))
const frontend = fileURLToPath(new URL('../', import.meta.url))
const localPhp = join(process.env.USERPROFILE ?? '', '.config', 'herd', 'bin', 'php85', 'php.exe')
const php = process.env.DIALER_TEST_PHP ?? (existsSync(localPhp) ? localPhp : 'php')
const env = { ...process.env, APP_ENV: 'testing', CACHE_STORE: 'file', QUEUE_CONNECTION: 'sync', TELEPHONY_PROVIDER: 'mock', DIALER_CALL_PROVIDER: 'mock' }
const run = randomBytes(16).toString('hex')
const password = randomBytes(24).toString('base64url')
const email = (prefix) => prefix + '-' + run + '@goconnectivo.com'
const ua = 'DialerBrowserTest/' + run
const conferenceOnly = process.argv.includes('--conference')
const reports = process.argv.includes('--reports')
const platformAccess = process.argv.includes('--platform-access')
const refreshProbe = process.argv.includes('--refresh')
const agentPortal = process.argv.includes('--agent-portal')
const assistant = process.argv.includes('--assistant')
const monitoring = process.argv.includes('--monitoring'),
  domains = conferenceOnly || process.argv.includes('--domains'),
  routes = process.argv.includes('--routes'),
  dashboard = process.argv.includes('--dashboard')
const fixture = fileURLToPath(new URL('./identity-fixture.php', import.meta.url))
function seed(stage) {
  const res = spawnSync(php, [fixture, stage], {
    cwd: backend,
    env,
    input: JSON.stringify({ run, password, scoped: monitoring || domains || routes || dashboard || reports || platformAccess || agentPortal || refreshProbe, domains: domains || platformAccess || agentPortal || assistant, dashboard, agentPortal }),
    encoding: 'utf8',
    windowsHide: true,
  })
  assert.equal(res.status, 0, 'Isolated ' + stage + ' operation failed. Private configuration withheld.')
  return JSON.parse(res.stdout).organization_id
}
async function availablePort() {
  const reservation = createServer()
  reservation.listen(0, '127.0.0.1')
  await once(reservation, 'listening')
  const port = reservation.address().port
  await new Promise((resolve) => reservation.close(resolve))
  return port
}
const port = await availablePort()
const upstream = 'http://127.0.0.1:' + port
let child,
  server,
  browser,
  reverb,
  prepared = false
if (monitoring)
  Object.assign(env, {
    REVERB_APP_KEY: randomBytes(16).toString('hex'),
    REVERB_APP_ID: randomBytes(8).toString('hex'),
    REVERB_APP_SECRET: randomBytes(32).toString('hex'),
    REVERB_PORT: String(await availablePort()),
  })
async function verifyPortalHeader(page, view) {
  const header = page.locator('.station-head')
  const original = page.viewportSize()
  const capture = process.env.DIALER_UI_CAPTURE
  await header.waitFor()
  await page.evaluate(() => document.fonts.ready)
  for (const width of [1440, 768, 390, 320]) {
    await page.setViewportSize({ width, height: 844 })
    if (capture === 'portal-header-before' || capture === 'portal-header-after') {
      const folder = new URL('../../.local/run/' + capture + '/', import.meta.url)
      await mkdir(folder, { recursive: true })
      await header.screenshot({ path: fileURLToPath(new URL(view + '-' + width + '.png', folder)) })
    }
    const problem = await header.evaluate(bar => {
      const bounds = bar.getBoundingClientRect()
      const glyph = bar.querySelector('.brand-glyph').getBoundingClientRect()
      const name = bar.querySelector('.brand-name').getBoundingClientRect()
      if (name.left < glyph.right || Math.abs((glyph.top + glyph.bottom) - (name.top + name.bottom)) > 3)
        return 'wordmark is not aligned beside the logo'
      const items = [...bar.querySelectorAll('.brand-glyph, .brand-name, strong, a, button')].map(el => el.getBoundingClientRect())
      for (const [i, a] of items.entries()) {
        if (a.width <= 0 || a.left < 0 || a.right > innerWidth + 1 || a.top < bounds.top - 1 || a.bottom > bounds.bottom + 1)
          return 'header item outside the header'
        if (items.slice(i + 1).some(b => a.left < b.right && a.right > b.left && a.top < b.bottom && a.bottom > b.top))
          return 'header items overlap'
      }
      return null
    })
    assert.equal(problem, null, view + ' at ' + width + 'px: ' + problem)
  }
  await page.setViewportSize(original)
}

function startReverb() {
  const proc = spawn(
    php,
    ['artisan', 'reverb:start', '--host=127.0.0.1', '--port=' + env.REVERB_PORT, '--no-interaction'],
    { cwd: backend, env, windowsHide: true, stdio: 'ignore' },
  )
  proc.on('error', () => {})
  return proc
}
try {
  let fakeAi
  if (assistant) {
    fakeAi = await (await import('./fake-openai.mjs')).startFakeOpenAi()
    env.OPENAI_API_KEY = 'test-key-' + run
    env.OPENAI_BASE_URL = fakeAi.url
  }
  const organizationId = seed('prepare')
  prepared = true
  if (monitoring) reverb = startReverb()
  child = spawn(php, ['-S', '127.0.0.1:' + port, '-t', 'public', 'public/index.php'], {
    cwd: backend,
    env,
    windowsHide: true,
    stdio: 'ignore',
  })
  child.on('error', () => {})
  let up = false
  for (let i = 0; i < 50; i++) {
    if (child.exitCode !== null) break
    try {
      up = (await fetch(upstream + '/api/v1/health', { signal: AbortSignal.timeout(3000) })).ok
    } catch {}
    if (up) break
    await wait(100)
  }
  assert.ok(up, 'The isolated Laravel HTTP process did not start')
  const routeTools = routes ? await import('./route-browser.mjs') : null
  const observer = routeTools ? await routeTools.observeContracts() : null
  server = await preview({
    root: frontend,
    preview: {
      host: '127.0.0.1',
      port: 0,
      proxy: { '^/api/v1/': { target: upstream, changeOrigin: true, followRedirects: false,
        configure: proxy => { if (observer) proxy.on('proxyRes',observer.capture) } } },
    },
  })
  const origin = 'http://127.0.0.1:' + server.httpServer.address().port
  browser = await chromium.launch({ channel: 'chrome', headless: true, chromiumSandbox: true })
  const context = await browser.newContext({ userAgent: ua, viewport: { width: 1280, height: 900 } })
  const errors = [],
    external = []
  await context.route('**/*', (route) => {
    const u = new URL(route.request().url())
    if (u.origin !== origin) {
      external.push(u.origin)
      return route.abort()
    }
    return route.continue()
  })
  const page = await context.newPage()
  if (observer) await page.setExtraHTTPHeaders({'X-Lab-Contract-Check':'main-page'})
  let routePaths = []
  page.setDefaultTimeout(12000)
  let intentionalSocketOutage = false
  page.on('pageerror', () => errors.push('uncaught page exception'))
  page.on('console', (message) => {
    if (message.type() !== 'error') return
    const warning = message.text()
    if (/^Failed to load resource: the server responded with a status of (401|503)\b/.test(warning)) return
    if (
      intentionalSocketOutage &&
      (warning === 'WebSocket is already in CLOSING or CLOSED state.' ||
        (warning.startsWith('WebSocket connection to ') && warning.includes('127.0.0.1:')))
    )
      return
    const category = [
      'WebSocket',
      'Pusher',
      'resource',
      'CLOSING',
      'CLOSED',
      'favicon',
      'Warning',
      'permission',
      'blocked',
      'Unhandled',
      'React',
      'aria-',
      'network',
      'server responded',
      'Content Security Policy',
      'registered',
      'form',
      'username',
      'password',
      'invalid',
      'unique',
      'deprecated',
      'frame',
      'dialog',
      'focus',
      'key',
      'response',
      'hydration',
    ]
      .filter((tag) => warning.toLowerCase().includes(tag.toLowerCase()))
      .join(',')
    const code = warning.match(/(?:status of |ERR_)([\dA-Z_]+)/)?.[1] ?? 'none'
    errors.push(
      'unexpected browser console error (' +
        category +
        '; code ' +
        code +
        ', controlled outage ' +
        intentionalSocketOutage +
        ')',
    )
  })
  page.on('requestfailed', (request) => {
    if (request.failure()?.errorText === 'net::ERR_ABORTED') return
    errors.push('failed request to local ' + request.resourceType() + ' resource')
  })
  await page.goto(origin + '/identity/users')
  await page.getByRole('heading', { name: 'Sign in', exact: true }).waitFor()
  assert.equal(new URL(page.url()).pathname, '/sign-in')
  assert.equal(await page.locator('aside, .topbar, .breadcrumbs, .org-switch').count(), 0)
  assert.equal(await page.getByRole('link', { name: 'Open lab preview' }).count(), 0)
  assert.equal(await page.getByText('Simulated telephony', { exact: true }).count(), 0)
  await page.getByRole('button',{name:'Show password'}).click()
  assert.equal(await page.getByLabel('Password',{exact:true}).getAttribute('type'),'text')
  await page.getByRole('button',{name:'Hide password'}).click()
  if (process.env.DIALER_UI_CAPTURE === 'signin-update') {
    const folder = new URL('../../.local/signin-update/', import.meta.url)
    await mkdir(folder, { recursive: true })
    await page.getByRole('heading', { name: 'Sign in', exact: true }).click()
    for (const [width, height] of [[1440, 900], [390, 844]]) {
      await page.setViewportSize({ width, height })
      assert.ok(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth && document.documentElement.scrollHeight <= innerHeight))
      await page.screenshot({ path: fileURLToPath(new URL('login-' + width + '.png', folder)) })
    }
    await page.getByRole('button', { name: 'Switch to light theme' }).click()
    await page.getByRole('heading', { name: 'Sign in', exact: true }).click()
    await page.screenshot({ path: fileURLToPath(new URL('login-light-390.png', folder)) })
    await page.getByRole('button', { name: 'Switch to dark theme' }).click()
    await page.setViewportSize({ width: 1280, height: 900 })
  }
  const designCapture = ['design-before','design-pass1','design-pass2','design-final'].includes(process.env.DIALER_UI_CAPTURE)
  const designSizes = [[1920,1080],[1440,900],[1366,768],[390,844]]
  if ((routes && ['after','compact','operations','reference'].includes(process.env.DIALER_UI_CAPTURE)) || designCapture) {
    const folder = new URL('../../.local/phase02/'+process.env.DIALER_UI_CAPTURE+'/',import.meta.url)
    await mkdir(folder,{recursive:true})
    for(const [width,height] of designCapture ? designSizes : [[1440,960],[390,844]]) {
      await page.setViewportSize({width,height})
      assert.ok(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth))
      await page.screenshot({path:fileURLToPath(new URL('login-'+width+'.png',folder))})
    }
    await page.setViewportSize({width:1280,height:900})
  }
  await page.getByRole('button',{name:'Sign in',exact:true}).click()
  await page.getByText('Enter a valid email address.').waitFor()
  await page.getByLabel('Email address').fill(email('reviewer'))
  await page.getByLabel('Password', { exact: true }).fill(password)
  await page.getByRole('button', { name: 'Sign in', exact: true }).click()
  await page.getByRole('heading', { name: 'Users', level:1, exact:true }).waitFor()
  if (process.argv.includes('--security')) {
    await page.goto(origin+'/admin/security')
    await page.getByRole('heading',{name:'Security',exact:true}).waitFor()
    const savePolicy = page.getByRole('button',{name:'Save changes',exact:true})
    const toggle = page.getByLabel('Restrict access to listed IPs')
    const current = page.getByRole('button',{name:'Allow my IP'})
    const request = () => page.waitForResponse(r => r.url().endsWith('/security/ip-allowlist') && r.request().method()==='PUT')
    const initial = (await (await context.request.get(origin+'/api/v1/security/ip-allowlist')).json()).data
    assert.equal(initial.enabled,false)
    assert.deepEqual(initial.addresses,[])
    assert.equal(initial.current_ip,'127.0.0.1')
    let savedRevision
    try {
      await toggle.check()
      assert.equal(await savePolicy.isDisabled(),true)
      await current.click()
      const added = request()
      await savePolicy.click()
      const reply = await added
      assert.equal(reply.status(),200)
      savedRevision = (await reply.json()).data.revision
      // The PHP listener sees a different real loopback peer without relying on forwarding headers.
      const excluded = await new Promise((resolve, reject) => {
        const req = httpGet(upstream+'/api/v1/auth/csrf', {localAddress:'127.0.0.2', timeout:5000}, res => {
          res.resume()
          res.once('end', () => resolve(res.statusCode))
        })
        req.on('error', reject)
        req.on('timeout', () => req.destroy(new Error('Local network policy check timed out')))
      })
      assert.equal(excluded,403)
      await page.reload()
      await page.getByText('Enforced',{exact:true}).waitFor()
      await page.getByLabel('IPv4 or IPv6 address').fill('invalid')
      await page.getByRole('button',{name:'Add IP',exact:true}).click()
      await page.getByText(/Enter one IPv4 or IPv6 address/).waitFor()
      await page.getByLabel('IPv4 or IPv6 address').fill('')
      const evidence = new URL('../../.local/run/security-ui/',import.meta.url)
      await mkdir(evidence,{recursive:true})
      for(const width of [1440,390]) {
        await page.setViewportSize({width,height:900})
        assert.ok(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth))
        await page.screenshot({path:fileURLToPath(new URL('allowlist-'+width+'.png',evidence))})
      }
      await page.setViewportSize({width:1280,height:900})
      await toggle.uncheck()
      await page.getByRole('button',{name:'Remove 127.0.0.1'}).click()
      const removed = request()
      await savePolicy.click()
      assert.equal((await removed).status(),200)
      savedRevision = undefined
      await page.getByText('Off',{exact:true}).waitFor()
    } finally {
      // Restore only the policy revision this isolated browser run wrote.
      if (savedRevision) {
        const csrf = (await context.cookies()).find(c=>c.name==='XSRF-TOKEN')
        const restored = await context.request.put(origin+'/api/v1/security/ip-allowlist',{
          headers:{'X-XSRF-TOKEN':decodeURIComponent(csrf.value),Accept:'application/json'},
          data:{enabled:false,addresses:[],expected_revision:savedRevision},
        })
        assert.equal(restored.status(),200)
      }
    }
    console.log('Verified IP enrollment, self-lockout prevention, activation, reload and removal in desktop and mobile Chrome.')
    await page.goto(origin+'/admin/identity/users')
    await page.getByRole('heading',{name:'Users',exact:true}).waitFor()
  }
  if (refreshProbe) {
    let releaseEntry, releaseSession
    const entryGate = new Promise(resolve => { releaseEntry = resolve })
    const sessionGate = new Promise(resolve => { releaseSession = resolve })
    await page.route('**/assets/index-*.js', async route => { await entryGate; await route.continue() })
    await page.route('**/api/v1/auth/me', async route => { await sessionGate; await route.continue() })
    const reload = page.reload({waitUntil:'domcontentloaded'})
    const loader = page.getByRole('status').filter({hasText:'Loading workspace…'})
    try {
      await page.waitForRequest('**/assets/index-*.js')
      await loader.waitFor()
      const bootstrap = page.waitForRequest('**/api/v1/auth/me')
      releaseEntry()
      await bootstrap
      await loader.waitFor()
    } finally { releaseEntry(); releaseSession() }
    await reload
    await page.getByRole('heading', {name:'Users', exact:true}).waitFor()
    await loader.waitFor({state:'detached'})
    await page.unroute('**/assets/index-*.js')
    await page.unroute('**/api/v1/auth/me')
    for (const [path, ready] of [['dashboard','Active calls'], ['softphone','My recent calls']]) {
      await page.goto(origin + '/admin/' + path)
      const content = page.getByText(ready, {exact:true}).first()
      await content.waitFor()
      for (let i=0; i<3; i++) {
        await page.reload({waitUntil:'domcontentloaded'})
        await content.waitFor()
        const readyMs = await page.evaluate(() => Math.round(performance.now()))
        await page.waitForLoadState('networkidle')
        const requests = await page.evaluate(() => performance.getEntriesByType('resource')
          .filter(r => new URL(r.name).pathname.startsWith('/api/'))
          .map(r => [new URL(r.name).pathname.replace(/\/organizations\/\d+/,'/organizations/:id'), Math.round(r.duration)]))
        console.log(JSON.stringify({path, readyMs, requests}))
        if (path === 'dashboard') {
          assert.ok(!requests.some(([url]) => /\/(campaigns|inbound\/history|dialing\/simulations)$/.test(url)))
          assert.ok(!await page.evaluate(() => performance.getEntriesByType('resource').some(r => /\/Softphone-[^/]+\.js/.test(r.name))))
        } else {
          assert.ok(await page.evaluate(() => performance.getEntriesByType('resource').some(r => {
            const url = new URL(r.name)
            return url.pathname.endsWith('/softphone/calls') && url.searchParams.has('from') && url.searchParams.has('to')
          })))
        }
      }
    }
    await page.goto(origin + '/admin/identity/users')
  }
  await page.getByRole('button', { name: 'Add user', exact:true }).click()
  const dialog = page.getByRole('dialog')
  const sections = dialog.getByRole('group', { name: 'User sections' })
  assert.deepEqual(await sections.getByRole('button').allTextContents(), ['Profile', 'Access', 'Extension'])
  assert.equal(await sections.getByRole('button', { name: 'Profile' }).getAttribute('aria-pressed'), 'true')
  const role = dialog.getByLabel('Platform role')
  assert.equal(await role.isVisible(), false)
  await dialog.getByLabel('Name', { exact: true }).fill('Browser member')
  await dialog.getByLabel('Email', { exact: true }).fill(email('member'))
  const memberPassword = randomBytes(24).toString('base64url')
  await dialog.getByLabel('Password', { exact: true }).fill(memberPassword)
  await sections.getByRole('button', { name: 'Extension' }).click()
  if (organizationId) {
    await dialog.getByLabel('Workspace').selectOption(String(organizationId))
    await dialog.getByRole('option', { name: 'No available extensions' }).waitFor({ state: 'attached' })
  } else {
    await dialog.getByText('Choose a workspace to see its available extensions.').waitFor()
  }
  await sections.getByRole('button', { name: 'Access' }).click()
  await role.waitFor()
  assert.deepEqual((await role.locator('option').allTextContents()).slice(0, 2), ['Admin', 'Super Admin'])
  await role.selectOption('admin')
  await sections.getByRole('button', { name: 'Profile' }).click()
  assert.equal(await dialog.getByLabel('Name', { exact: true }).inputValue(), 'Browser member')
  await dialog.getByRole('button', { name: 'Save user' }).click()
  await dialog.waitFor({ state: 'hidden' })
  const row = page.getByRole('row').filter({ hasText: email('member') })
  async function signInAs(context, account, secret, path) {
    await context.route('**/*', route => new URL(route.request().url()).origin === origin ? route.continue() : route.abort())
    const signedIn = await context.newPage()
    await signedIn.goto(origin + path)
    await signedIn.getByLabel('Email address').fill(email(account))
    await signedIn.getByLabel('Password', { exact: true }).fill(secret)
    await signedIn.getByRole('button', { name: 'Sign in', exact: true }).click()
    return signedIn
  }
  if (routes) {
    const memberContext = await browser.newContext({ userAgent: ua })
    try {
      const member = await signInAs(memberContext, 'member', memberPassword, '/admin')
      await member.waitForURL(origin + '/admin/dashboard')
      await member.getByRole('heading', { name: 'Dashboard', exact: true }).waitFor()
      await member.goto(origin + '/admin/identity/users')
      await member.getByRole('button', { name: 'Add user', exact: true }).waitFor()
    } finally { await memberContext.close() }
  }
  if (platformAccess) {
    await page.goto(origin + '/tools/softphone?from=tools')
    await page.waitForURL(origin + '/admin/softphone?from=tools')
    await page.getByRole('heading', { name: 'Softphone', exact: true }).waitFor()
    await page.getByRole('navigation', { name: 'Workspace navigation', exact: true }).waitFor()
    await page.setViewportSize({ width: 390, height: 844 })
    await page.getByRole('button', { name: 'Open navigation' }).click()
    await page.getByRole('navigation', { name: 'Mobile workspace navigation' }).waitFor()
    await page.keyboard.press('Escape')
    await page.setViewportSize({ width: 1280, height: 900 })
    if (process.argv.includes('--incoming')) await (await import('./incoming-browser.mjs')).verifyUnassignedLayout(page)
    const roleName = 'Softphone ' + run
    await page.goto(origin + '/admin/phones')
    await page.getByRole('button', { name: 'New extension', exact: true }).click()
    const extensionEditor = page.getByRole('region', { name: 'Record editor' })
    assert.equal(await extensionEditor.getByLabel('Extension number').inputValue(), '1001')
    await extensionEditor.getByLabel(/^Name/).fill('Training desk')
    await extensionEditor.getByLabel('Extension number').fill('109')
    await extensionEditor.getByRole('switch', { name: 'Enable Softphone rehearsal' }).check()
    await extensionEditor.getByRole('button', { name: 'Create extension' }).click()
    await page.getByRole('row').filter({ hasText: 'Training desk' }).waitFor()
    for (const number of ['1001','1002']) {
      await page.getByRole('button', {name:'New extension', exact:true}).click()
      const field = extensionEditor.getByLabel('Extension number')
      if (number === '1001') await field.fill(number)
      else assert.equal(await field.inputValue(), number)
      await extensionEditor.getByLabel(/^Name/).fill('Desk ' + number)
      await extensionEditor.getByRole('switch',{name:'Enable Softphone rehearsal'}).setChecked(number === '1001')
      await extensionEditor.getByRole('button',{name:'Create extension'}).click()
      await page.getByRole('row').filter({hasText:'Desk ' + number}).waitFor()
    }
    await page.goto(origin + '/admin/softphone')
    const line = page.getByLabel('Softphone extension')
    for (const number of ['1001','1002']) {
      // Active is the default and locks the extension picker, so switch to Manual before changing lines.
      const picker = page.getByLabel('Dial mode', {exact:true})
      await picker.waitFor()
      if (await picker.inputValue() === 'active') await picker.selectOption('manual')
      await line.selectOption({label:'Desk ' + number + ' · ' + number})
      await page.getByRole('button',{name:'Use extension'}).click()
      await page.getByRole('region',{name:'Confirm extension change'}).waitFor({state:'hidden'})
      await page.reload()
      await line.locator('option:checked').filter({hasText:'Desk ' + number}).waitFor({state:'attached'})
    }
    await page.getByLabel('Dial mode', {exact:true}).selectOption('pause')
    await page.getByText('Paused',{exact:true}).waitFor()
    await page.reload()
    await page.getByLabel('Dial mode', {exact:true}).locator('option:checked').filter({hasText:'Pause'}).waitFor({state:'attached'})
    assert.equal(await page.getByLabel('Number to call').count(),0)
    await page.getByLabel('Dial mode', {exact:true}).selectOption('manual')
    await page.getByLabel('Number to call').waitFor()
    if (process.argv.includes('--incoming')) await (await import('./incoming-browser.mjs')).verifyIncomingQueue(page)
    if (process.argv.includes('--auto-dial')) {
      const { verifyDialModes } = await import('./auto-dial-browser.mjs')
      await verifyDialModes(page, origin, organizationId)
    }
    await page.getByLabel('Number to call').fill('109')
    await page.getByRole('button',{name:'Call',exact:true}).click()
    assert.equal(await line.isDisabled(),true)
    assert.equal(await page.getByLabel('Dial mode', {exact:true}).isDisabled(),true)
    await page.getByRole('button',{name:'Hang up',exact:true}).click()
    await page.getByRole('button',{name:'Discard',exact:true}).click()
    if (process.env.DIALER_UI_CAPTURE === 'softphone-controls') {
      const folder = new URL('../../.local/run/softphone-controls/', import.meta.url)
      await mkdir(folder, {recursive:true})
      await page.screenshot({path:fileURLToPath(new URL('softphone.png',folder))})
      const previousSize = page.viewportSize()
      await page.setViewportSize({width:390,height:844})
      assert.ok(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth))
      await page.screenshot({path:fileURLToPath(new URL('softphone-mobile.png',folder))})
      await page.setViewportSize(previousSize)
    }
    console.log('Verified extension numbering, confirmed line switching, pause persistence and control locking during a simulated call.')
    await page.goto(origin + '/admin/roles')
    await page.getByRole('button', { name: 'Add role', exact: true }).click()
    await dialog.getByLabel('Role name').fill(roleName)
    await dialog.getByRole('button', { name: 'Add role', exact: true }).click()
    const customRow = page.getByRole('row').filter({ has: page.getByRole('link', { name: roleName, exact: true }) })
    await customRow.getByRole('button', { name: 'Actions for ' + roleName }).click()
    await customRow.getByRole('button', { name: 'Edit', exact: true }).click()
    const renamed = roleName + ' renamed'
    await dialog.getByLabel('Role name').fill(renamed)
    await dialog.getByRole('button', {name: 'Save changes'}).click()
    await page.getByRole('link', { name: renamed, exact: true }).click()
    await page.getByRole('heading', { name: renamed, exact: true }).waitFor()
    await page.getByRole('button', { name: 'Delete', exact: true }).click()
    await dialog.getByRole('button', { name: 'Cancel' }).click()
    await page.getByRole('button', { name: 'Delete', exact: true }).click()
    await dialog.getByRole('button', { name: 'Delete role' }).click()
    await page.getByRole('heading', { name: 'Platform roles' }).waitFor()
    await page.getByRole('link', { name: renamed, exact: true }).waitFor({state:'detached'})
    await page.getByRole('button', { name: 'Add role', exact: true }).click()
    await dialog.getByLabel('Role name').fill(roleName)
    await dialog.getByRole('button', { name: 'Add role', exact: true }).click()
    await customRow.waitFor()
    await page.getByRole('link', { name: 'Manage assignments' }).click()
    await page.getByRole('textbox', { name: 'Search name or email' }).fill(email('member'))
    await row.getByRole('button', { name: 'Actions for Browser member' }).click()
    await row.getByRole('button', { name: 'Edit', exact: true }).click()
    await dialog.getByRole('button', { name: 'Access', exact: true }).click()
    await dialog.getByRole('option', { name: roleName, exact: true }).waitFor({ state: 'attached' })
    await dialog.getByLabel('Organization role').selectOption('manager')
    await dialog.getByRole('button', { name: 'Add to organization' }).click()
    await dialog.getByRole('button', { name: 'Save workspace access' }).waitFor()
    await dialog.getByRole('button', { name: 'Cancel' }).click()

    const memberContext = await browser.newContext({ userAgent: ua })
    const phoneContext = await browser.newContext({ userAgent: ua })
    try {
      const member = await signInAs(memberContext, 'member', memberPassword, '/admin/identity/users')
      await member.getByRole('button', { name: 'Add user', exact: true }).click()
      const editor = member.getByRole('dialog')
      const phonePassword = randomBytes(24).toString('base64url')
      await editor.getByLabel('Name', { exact: true }).fill('Softphone lab user')
      await editor.getByLabel('Email', { exact: true }).fill(email('phone'))
      await editor.getByLabel('Password', { exact: true }).fill(phonePassword)
      await editor.getByRole('button', { name: 'Access', exact: true }).click()
      const choices = editor.getByLabel('Platform role')
      await choices.getByRole('option', { name: roleName }).waitFor({ state: 'attached' })
      assert.ok(!(await choices.locator('option').allTextContents()).some(label => ['Admin', 'Super Admin'].includes(label)))
      await choices.selectOption({ label: roleName })
      await editor.getByLabel('Workspace').selectOption(String(organizationId))
      await editor.getByRole('button', { name: 'Extension', exact: true }).click()
      await editor.getByLabel('Available extension').selectOption({ label: 'Training desk · 109' })
      if (process.env.DIALER_UI_CAPTURE === 'signin-update') {
        await member.screenshot({ path: fileURLToPath(new URL('../../.local/signin-update/extension-picker.png', import.meta.url)) })
      }
      await editor.getByRole('button', { name: 'Save user' }).click()
      await member.getByRole('row').filter({ hasText: email('phone') }).getByText(roleName).waitFor()
      assert.equal(await member.getByRole('button', { name: 'Actions for Softphone lab user' }).count(), 0)
      await member.goto(origin + '/admin/roles')
      const viewOnly = member.getByRole('row').filter({ has: member.getByRole('link', { name: roleName, exact: true }) })
      await viewOnly.getByRole('button', { name: 'Actions for ' + roleName }).click()
      await viewOnly.getByRole('link', { name: 'View', exact: true }).waitFor()
      assert.equal(await viewOnly.getByRole('button', { name: /^(Edit|Delete)$/ }).count(), 0)
      await page.goto(origin + '/admin/roles')
      await customRow.getByRole('button', { name: 'Actions for ' + roleName }).click()
      assert.equal(await customRow.getByRole('button', { name: 'Edit', exact: true }).isEnabled(), true)
      assert.equal(await customRow.getByRole('button', { name: 'Delete', exact: true }).isDisabled(), true)
      await member.goto(origin + '/admin/disposition-codes')
      await member.getByRole('heading', { name: 'Dispositions', level: 1, exact: true }).waitFor()
      await member.goto(origin + '/admin/global-settings')
      await member.getByText('You do not have permission to open this page.').waitFor()
      await member.goto(origin + '/tools/softphone')
      await member.waitForURL(origin + '/admin/softphone')
      await member.getByRole('navigation', { name: 'Workspace navigation', exact: true }).waitFor()
      await member.getByText('You do not have permission to open this page.').waitFor()

      const phone = await signInAs(phoneContext, 'phone', phonePassword, '/admin/identity/users')
      await phone.waitForURL(origin + '/tools/softphone')
      await phone.getByRole('heading', { name: 'Softphone', exact: true }).waitFor()
      await verifyPortalHeader(phone, 'user')
      await phone.getByRole('button', { name: /Switch to (light|dark) theme/ }).click()
      await verifyPortalHeader(phone, 'user-alternate-theme')
      assert.equal(await phone.getByRole('navigation', { name: 'Workspace navigation', exact: true }).count(), 0)
      const ownLine = phone.getByLabel('Softphone extension')
      await ownLine.locator('option:checked').filter({hasText:'Training desk · 109'}).waitFor({state:'attached'})
      assert.equal(await ownLine.locator('option').count(), 1)
      assert.equal(await ownLine.isDisabled(), true)
      assert.equal(await phone.getByRole('link', { name: 'Permitted modules' }).count(), 0)
      await phone.goto(origin + '/admin/reports')
      await phone.waitForURL(origin + '/tools/softphone')
      await phone.getByRole('heading', { name: 'Softphone', exact: true }).waitFor()
    } finally {
      await memberContext.close()
      await phoneContext.close()
    }
    console.log('Verified role creation, rename, deletion, assignment protection, Admin view-only actions, extension assignment and Softphone navigation.')
  }
  if (agentPortal) {
    const csrf = (await context.cookies()).find(cookie => cookie.name === 'XSRF-TOKEN')
    const disposition = await context.request.post(origin + '/api/v1/organizations/' + organizationId + '/configuration/disposition-codes', {
      headers: { Accept: 'application/json', 'X-XSRF-TOKEN': decodeURIComponent(csrf.value) },
      data: { name: 'Training contact', fields: { code: 'TRAIN_CONTACT', position: 1, category: 'Contact' } },
    })
    assert.equal(disposition.status(), 201)
    // Legacy custom names can match the Agent role on installations that predate it.
    const legacyRole = 'custom:777000'
    const rolesEndpoint = '**/api/v1/identity/roles?*'
    await page.route(rolesEndpoint, async route => {
      const response = await route.fetch()
      const envelope = await response.json()
      envelope.data.push({ role: legacyRole, name: 'agent', active_users: 1, can_delete: false })
      envelope.meta.total++
      await route.fulfill({ response, json: envelope })
    })
    await page.goto(origin + '/admin/roles')
    const roleRow = label => page.getByRole('row').filter({has: page.getByRole('link', { name: label, exact: true })})
    const legacyLabel = 'agent (custom Softphone)'
    await roleRow(legacyLabel).getByText('Softphone only', { exact: true }).click()
    await page.getByRole('heading', { name: legacyLabel, exact: true }).waitFor()
    assert.equal(new URL(page.url()).searchParams.get('role'), legacyRole)
    await page.getByRole('link', { name: 'View built-in Agent role' }).click()
    await page.getByRole('region', {name: 'Overview permissions'}).getByText('Agent portal').waitFor()
    await page.getByRole('link', { name: 'All roles' }).click()
    await roleRow('Agent').getByText('Agent portal', { exact: true }).click()
    for (const tab of ['Pages & menu', 'Reports', 'Campaigns', 'Data']) {
      await page.getByRole('button', { name: tab, exact: true }).click()
      await page.getByRole('region', { name: tab + ' permissions' }).waitFor()
    }
    await page.reload()
    await page.getByText('Users, leads, recordings and API keys').waitFor()
    await page.goBack()
    await roleRow('Agent').getByRole('button', {name: 'Actions for Agent', exact:true}).press('Enter')
    assert.equal(await roleRow('Agent').getByRole('button', {name: 'Edit', exact:true}).isDisabled(), true)
    assert.equal(await roleRow('Agent').getByRole('button', {name: 'Delete', exact:true}).isDisabled(), true)
    await roleRow('Agent').getByRole('link', {name: 'View', exact:true}).press('Enter')
    await page.getByRole('heading', {name: 'Agent', exact: true}).waitFor()
    const mobile = await browser.newContext({ userAgent: ua, viewport: { width: 390, height: 844 } })
    try {
      const direct = await signInAs(mobile, 'reviewer', password, '/admin/roles?role=agent&tab=Reports')
      await direct.getByRole('region', { name: 'Reports permissions' }).waitFor()
      assert.ok(await direct.evaluate(() => document.documentElement.scrollWidth <= innerWidth))
      await direct.getByRole('link', { name: 'All roles' }).click()
      await direct.getByRole('link', { name: 'Agent', exact: true }).click()
      await direct.getByRole('region', { name: 'Overview permissions' }).waitFor()
      const capture = new URL('../../.local/agent-portal/', import.meta.url)
      await mkdir(capture, { recursive: true })
      await direct.screenshot({ path: fileURLToPath(new URL('role-mobile.png', capture)), animations: 'disabled' })
      await page.screenshot({ path: fileURLToPath(new URL('role-desktop.png', capture)), animations: 'disabled' })
    } finally {
      await mobile.close()
    }
    await page.getByRole('link', { name: 'Manage user groups' }).click()
    await page.getByRole('button', { name: 'New group', exact: true }).click()
    await dialog.getByLabel('Name', { exact: true }).fill('Inbound desk')
    await dialog.getByLabel('What it is for').fill('Synthetic inbound training')
    await dialog.getByLabel('Branch').selectOption({ label: 'Training branch' })
    await dialog.getByRole('button', { name: 'Dialer permissions' }).click()
    await dialog.getByRole('switch', { name: 'Manual dial', exact: true }).uncheck()
    await dialog.getByRole('switch', { name: 'Transfer', exact: true }).uncheck()
    await dialog.getByRole('button', { name: 'Create group', exact: true }).click()
    await page.getByRole('row').filter({ hasText: 'Inbound desk' }).getByText('2 enforced').waitFor()

    await page.goto(origin + '/admin/phones')
    await page.getByRole('button', { name: 'New extension', exact: true }).click()
    const phoneForm = page.getByRole('region', { name: 'Record editor' })
    await phoneForm.getByLabel(/^Name/).fill('Training headset')
    await phoneForm.getByLabel('Extension number').fill('116')
    await phoneForm.getByRole('switch', { name: 'Enable Softphone rehearsal' }).check()
    await phoneForm.getByRole('button', { name: 'Create extension' }).click()
    await page.getByRole('row').filter({ hasText: 'Training headset' }).waitFor()

    await page.goto(origin + '/admin/identity/users')
    await page.getByRole('button', { name: 'Add user', exact: true }).click()
    const agentPassword = randomBytes(24).toString('base64url')
    await dialog.getByLabel('Name', { exact: true }).fill('Browser Agent')
    await dialog.getByLabel('Email', { exact: true }).fill(email('agent'))
    await dialog.getByLabel('Password', { exact: true }).fill(agentPassword)
    await dialog.getByRole('button', { name: 'Access', exact: true }).click()
    await dialog.getByLabel('Platform role').getByRole('option', {name: legacyLabel, exact: true}).waitFor({state:'attached'})
    await page.unroute(rolesEndpoint)
    await dialog.getByLabel('Platform role').selectOption('agent')
    await dialog.getByLabel('Workspace').selectOption(String(organizationId))
    await dialog.getByLabel('User group').selectOption({ label: 'Inbound desk' })
    await dialog.getByRole('button', { name: 'Extension', exact: true }).click()
    await dialog.getByLabel('Available extension').selectOption({ label: 'Training headset · 116' })
    await dialog.getByRole('button', { name: 'Save user', exact: true }).click()
    await dialog.waitFor({state:'hidden'})
    await page.getByRole('textbox',{name:'Search name or email'}).fill(email('agent'))
    await page.getByRole('row').filter({ hasText: email('agent') }).waitFor()

    const agentContext = await browser.newContext({ userAgent: ua, viewport: { width: 1280, height: 900 } })
    try {
      let livePhoneRequests = 0
      agentContext.on('request', (request) => { if (/\/softphone\/(dial|webrtc)$/.test(new URL(request.url()).pathname)) livePhoneRequests++ })
      const agent = await signInAs(agentContext, 'agent', agentPassword, '/admin/roles')
      agent.on('pageerror', () => errors.push('uncaught Agent portal exception'))
      await agent.waitForURL(origin + '/agent')
      await agent.getByRole('heading', { name: 'Agent', exact: true }).waitFor()
      await agent.getByText('Inbound desk', { exact: true }).waitFor()
      await verifyPortalHeader(agent, 'agent')
      assert.equal(await agent.getByRole('navigation', { name: 'Workspace navigation', exact: true }).count(), 0)
      await agent.getByLabel('Softphone extension').locator('option:checked').filter({hasText:'Training headset · 116'}).waitFor({state:'attached'})
      await agent.getByText('Manual dial is disabled for your group.').waitFor()
      assert.equal(await agent.getByRole('link', { name: 'Administration' }).count(), 0)
      assert.equal(await agent.request.get(origin + '/api/v1/identity/users').then(response => response.status()), 403)
      await agent.getByRole('button', { name: 'Pause availability', exact: true }).click()
      await agent.getByText('Paused', { exact: true }).waitFor()
      await agent.getByRole('button', { name: 'Resume availability', exact: true }).click()
      await agent.getByRole('button', { name: 'Simulate incoming call' }).waitFor()

      const screenshots = new URL('../../.local/agent-portal/', import.meta.url)
      await mkdir(screenshots, { recursive: true })
      for (const [width, height] of [[1280, 900], [390, 844]]) {
        await agent.setViewportSize({ width, height })
        assert.ok(await agent.evaluate(() => document.documentElement.scrollWidth <= innerWidth))
        await agent.screenshot({ path: fileURLToPath(new URL(`agent-${width}.png`, screenshots)), fullPage: true })
      }

      await page.goto(origin + '/admin/user-groups')
      const group = page.getByRole('row').filter({ hasText: 'Inbound desk' })
      await group.getByRole('button', { name: 'Actions for Inbound desk' }).click()
      await group.getByRole('button', { name: 'Edit', exact: true }).click()
      await dialog.getByRole('button', { name: 'Members', exact: true }).click()
      await dialog.getByRole('button', { name: 'Remove Browser Agent', exact: true }).click()
      await dialog.getByText('No group members', { exact: true }).waitFor()
      await agent.getByRole('button', { name: 'Refresh access', exact: true }).click()
      await agent.getByLabel('Number to call').waitFor()
      await agent.getByLabel('Number to call').fill('2025550116')
      await agent.getByRole('button', { name: 'Call', exact: true }).click()
      await agent.getByRole('button', { name: 'Hang up', exact: true }).click()
      await agent.getByRole('radio', { name: /Training contact/ }).click()
      await agent.getByRole('button', { name: 'Save call', exact: true }).click()
      await agent.getByRole('row').filter({ hasText: '2025550116' }).waitFor()
      assert.equal(livePhoneRequests, 0)
      await dialog.getByLabel('Unassigned agent').selectOption({ label: 'Browser Agent' })
      await dialog.getByRole('button', { name: 'Add agent', exact: true }).click()
      await dialog.getByRole('button', { name: 'Remove Browser Agent', exact: true }).waitFor()
      await dialog.getByRole('button', { name: 'Dialer permissions' }).click()
      await page.screenshot({ path: fileURLToPath(new URL('group-permissions.png', screenshots)) })
      await dialog.getByRole('button', { name: 'Cancel', exact: true }).click()
      await agent.getByRole('button', { name: 'Refresh access', exact: true }).click()
      await agent.getByText('Manual dial is disabled for your group.').waitFor()
    } finally {
      await agentContext.close()
    }
    console.log('Verified Agent sign-in, group assignment and removal, enforced dialer permissions, pause/resume and private simulated call history in Chrome.')
  }
  if (platformAccess || agentPortal) await page.goto(origin + '/admin/identity/users')
  await page.getByRole('textbox', { name: 'Search name or email' }).fill(email('member'))
  await row.waitFor()
  const memberActions=row.getByRole('button',{name:'Actions for Browser member',exact:true})
  await memberActions.click()
  await row.getByRole('button', { name: 'Edit', exact: true }).click()
  await dialog.getByRole('button',{name:'Access',exact:true}).click()
  await dialog.getByLabel('Platform role').selectOption('super_admin')
  await dialog.getByRole('button', { name: 'Save user' }).click()
  await row.getByText('Super Admin', { exact: true }).waitFor()
  await memberActions.click()
  await row.getByRole('button', { name: 'Revoke sessions' }).click()
  await dialog.getByRole('button', { name: 'Confirm' }).click()
  await dialog.waitFor({ state: 'hidden' })
  await memberActions.click()
  assert.equal(await row.getByRole('button', { name: 'Deactivate' }).count(), 0)
  await row.getByRole('button', { name: 'Edit', exact: true }).click()
  await dialog.getByRole('button', { name: 'Access', exact: true }).click()
  await dialog.getByLabel('Platform role').selectOption('admin')
  await dialog.getByRole('button', { name: 'Save user' }).click()
  await row.getByText('Admin', { exact: true }).waitFor()
  await memberActions.click()
  await row.getByRole('button', { name: 'Deactivate' }).click()
  await dialog.getByRole('button', { name: 'Confirm' }).click()
  await row.getByText('Inactive', { exact: true }).waitFor()
  await page.getByRole('button', { name: 'Search workspace' }).click()
  await page.getByRole('textbox', { name: 'Find a page' }).fill('Admin Change Log')
  await page.getByRole('dialog').getByRole('link', { name: /Admin Change Log/ }).click()
  await page.getByRole('heading', { name: 'Audit events' }).waitFor()
  await page.getByRole('textbox', { name: 'Search audit events' }).fill('identity.user.deactivated')
  assert.ok((await page.locator('tbody tr').count()) > 0)
  if (domains) {
    const { verifyDomains } = await import('./domain-browser.mjs')
    await verifyDomains({ page, context, origin, run, organizationId, observer, conferenceOnly })
  }
  if (reports) {
    const directory=origin+'/admin/reports'
    await page.goto(directory)
    const cards=page.locator('.report-card')
    await cards.first().waitFor()
    assert.equal(await cards.count(),28)
    const folder=new URL('../../.local/workspace-ui/',import.meta.url)
    await mkdir(folder,{recursive:true})
    const original=page.viewportSize()
    const captureReport=async name=>{
      for(const width of [1440,390]){
        await page.setViewportSize({width,height:width===390?844:900})
        assert.ok(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth+1),name+' overflows')
        await page.screenshot({path:fileURLToPath(new URL(name+'-'+width+'.png',folder))})
      }
      if(original)await page.setViewportSize(original)
    }
    await captureReport('reports-directory-cards')
    await page.getByRole('group',{name:'Report category'}).getByRole('button',{name:'Inbound',exact:true}).click()
    assert.equal(await cards.count(),3)
    await page.getByRole('searchbox',{name:'Search reports'}).fill('SLA')
    assert.equal(await cards.count(),1)
    assert.match(await cards.first().innerText(),/Inbound SLA[\s\S]+Workspace/)
    await page.getByRole('searchbox',{name:'Search reports'}).fill('No such report')
    await page.getByText('No matching reports',{exact:true}).waitFor()
    await page.getByRole('button',{name:'Clear filters',exact:true}).click()
    assert.equal(await cards.count(),28)
    const realtimeCard=page.getByRole('button',{name:/^Realtime Report/})
    await realtimeCard.focus()
    await page.keyboard.press('Enter')
    await page.getByRole('heading',{name:/^Real-Time Main Report/}).waitFor()
    await page.getByText('Agents Time On Calls',{exact:false}).waitFor()
    await page.getByRole('combobox',{name:'Auto refresh'}).selectOption('0')
    await page.getByRole('combobox',{name:'Campaign',exact:true}).selectOption({index:0})
    await page.getByRole('button',{name:'HIDE PAUSED AGENTS',exact:true}).click()
    await page.getByRole('button',{name:'SHOW PAUSED AGENTS',exact:true}).waitFor()
    await captureReport('realtime-report')
    await page.goto(directory)
    for(const title of ['Campaign Performance','Remote Agent Performance','Transfers','Fronting & Closing','Transfer Performance',
      'AMD Report','Schedule Adherence','Skipped Leads','Caller ID Sources','IVR Analytics','Call-Control Audit','API Audit','Lead Journey','SIP Report']){
      await page.getByRole('button',{name:new RegExp('^'+title+' ')}).click()
      await page.getByRole('heading',{name:'Simulation results',exact:true}).waitFor()
      if(title==='Transfer Performance'){
        await page.getByRole('combobox',{name:'Group by',exact:true}).selectOption('amd')
        await page.getByRole('columnheader',{name:'AMD result',exact:true}).waitFor()
      }
      if(title==='Campaign Performance'){
        await page.getByRole('combobox',{name:'Campaign',exact:true}).selectOption('Service')
        await page.getByRole('button',{name:'Charts',exact:true}).click()
        await page.getByRole('combobox',{name:'Chart metric',exact:true}).selectOption('Sales')
        await captureReport('campaign-performance-report')
      }
      await page.getByRole('button',{name:'All reports',exact:true}).click()
    }
    const inboundStatus=await page.evaluate(async org=>{
      const csrf=decodeURIComponent(document.cookie.split('; ').find(value=>value.startsWith('XSRF-TOKEN=')).slice(11))
      const response=await fetch('/api/v1/organizations/'+org+'/calls/fixture-replays',{
        method:'POST',credentials:'same-origin',headers:{Accept:'application/json','Content-Type':'application/json','X-XSRF-TOKEN':csrf},
        body:JSON.stringify({scenario:'recovered'}),
      })
      return response.status
    },organizationId)
    assert.equal(inboundStatus,200)
    for(const title of ['Disposition Summary','Disposition Report','Callbacks','Inbound SLA','Inbound Calls',
      'Call History','Call Recordings','Admin Activity','Billing & Usage']){
      await page.getByRole('button',{name:new RegExp('^'+title+' ')}).click()
      await page.getByRole('heading',{name:title+' results',exact:true}).waitFor()
      assert.equal(await page.locator('main h1').innerText(),title)
      if(title==='Inbound SLA'){
        await page.getByRole('button',{name:'Date range',exact:true}).click()
        const period=page.getByRole('dialog',{name:'Report period',exact:true})
        await period.getByLabel('Reporting timezone').fill('Invalid/Zone')
        await period.getByRole('button',{name:'Apply',exact:true}).click()
        await period.getByText('Enter a valid time zone such as UTC or Asia/Karachi.',{exact:true}).waitFor({timeout:3000})
        await period.getByLabel('Reporting timezone').fill('UTC')
        await period.getByLabel('Start date').fill('2026-12-01')
        await period.getByLabel('End date').fill('2026-12-01')
        await period.getByRole('button',{name:'Apply',exact:true}).click()
        await period.waitFor({state:'hidden'})
        await page.getByRole('combobox',{name:'SLA target',exact:true}).selectOption('30')
        await page.getByText('SLA 30s',{exact:true}).waitFor()
        await page.getByRole('cell',{name:'service-desk',exact:true}).waitFor()
        const download=page.waitForEvent('download')
        await page.getByRole('button',{name:'Export page CSV',exact:true}).click()
        assert.equal((await download).suggestedFilename(),'inbound-sla-page-1.csv')
        await captureReport('inbound-sla-report')
      }
      if(title==='Call History'){
        await page.getByLabel('Search call ID, reference or queue',{exact:true}).fill('case-02')
        await page.getByRole('button',{name:'Search',exact:true}).click()
        await page.getByRole('cell',{name:'case-02',exact:true}).waitFor()
        await captureReport('call-history-report')
        await page.getByRole('link',{name:'View timeline',exact:true}).click()
        await page.getByRole('dialog',{name:'Call timeline',exact:true}).getByText(/^case-02 ·/).waitFor()
        await page.goto(directory)
      }else await page.getByRole('button',{name:'All reports',exact:true}).click()
    }
    await page.goto(directory)
    for(const title of ['Agent Performance','Agent Report','Agent Timesheet','Agent Time Detail']){
      await page.getByRole('button',{name:new RegExp('^'+title+' ')}).click()
      await page.getByRole('heading',{name:title,exact:true}).first().waitFor()
      await page.getByRole('button',{name:'Date range',exact:true}).waitFor()
      await page.getByRole('button',{name:'All reports',exact:true}).click()
    }
    console.log('Verified 28 report destinations, nine workspace reports, 14 samples, filtered CSV and call timeline drill-down.')
  }
  if (assistant) {
    const api = (path) => page.evaluate(async ([p]) => (await (await fetch(p, { credentials: 'same-origin', headers: { Accept: 'application/json' } })).json()), [path])
    const campaigns = '/api/v1/organizations/' + organizationId + '/campaigns?per_page=50'
    const before = (await api(campaigns)).data.length
    await page.goto(origin + '/assistant')
    await page.getByRole('heading', { name: 'AI Assistant', exact: true }).waitFor()
    await page.getByLabel('Message').fill('Create a campaign named FE')
    await page.getByLabel('Message').press('Enter')
    const card = page.getByRole('group', { name: 'Proposed change' })
    await card.waitFor({ timeout: 30000 })
    await card.getByText('Create the FE campaign (Active, Manual dialing)').waitFor()
    await page.getByText('Kripya Confirm karein.').waitFor()
    if (process.env.DIALER_UI_SHOT) await page.screenshot({ path: process.env.DIALER_UI_SHOT + '-light.png' })
    assert.equal((await api(campaigns)).data.length, before, 'nothing changes before Confirm')
    assert.deepEqual(fakeAi.requests[0].toolNames, ['find_api', 'get_api', 'change_api'])
    assert.equal(fakeAi.requests[0].authorization, 'Bearer ' + env.OPENAI_API_KEY)
    await card.getByRole('button', { name: 'Confirm' }).click()
    await page.getByText('campaign ban gayi aur Active hai.').waitFor({ timeout: 30000 })
    await page.locator('.ai-action.ai-done').waitFor({ timeout: 5000 }).catch(async (e) => { console.log('ACTION:', await page.locator('.ai-action').allTextContents()); throw e })
    const after = (await api(campaigns)).data
    assert.equal(after.length, before + 1)
    assert.ok(after.some((c) => c.name === 'FE'))
    // The conversation is still there after a reload, and the list shows it.
    await page.reload()
    await page.getByText('campaign ban gayi aur Active hai.').waitFor()
    await page.getByRole('list', { name: 'Conversations' }).getByText('Create a campaign named FE').waitFor()
    // Phones fit a narrow screen without sideways scrolling.
    await page.setViewportSize({ width: 390, height: 800 })
    assert.ok(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth + 1), 'assistant overflows at 390px')
    await page.setViewportSize({ width: 1280, height: 900 })
    await page.getByLabel('Delete Create a campaign named FE').click()
    await page.getByText('No chats yet').waitFor()
    fakeAi.close()
    console.log('Verified the assistant: read-only lookups, staged change, Confirm, real campaign created through the normal API, reload and delete.')
  }
  if (monitoring) {
    let frameSeen
    page.on('websocket', (socket) =>
      socket.on('framereceived', (frame) => {
        try {
          const message = JSON.parse(String(frame.payload))
          if (message.event === 'monitoring.changed') frameSeen?.(JSON.parse(message.data))
        } catch {}
      }),
    )
    await page.goto(origin + '/monitoring')
    await page.locator('.rt-count i.on').waitFor({ state: 'attached', timeout: 25000 })
    await page.getByRole('combobox', { name: 'Auto refresh' }).selectOption('0')
    const changed = page.waitForResponse(
      (r) => r.url().includes('/monitoring/realtime') && r.status() === 200,
    )
    const invalidation = new Promise((resolve) => {
      frameSeen = resolve
    })
    const status = await page.evaluate(async (org) => {
      const xsrf = decodeURIComponent(
        document.cookie
          .split('; ')
          .find((v) => v.startsWith('XSRF-TOKEN='))
          .slice(11),
      )
      const r = await fetch('/api/v1/organizations/' + org + '/calls/fixture-replays', {
        method: 'POST',
        credentials: 'same-origin',
        headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-XSRF-TOKEN': xsrf },
        body: JSON.stringify({ scenario: 'complete' }),
      })
      return r.status
    }, organizationId)
    assert.equal(status, 200)
    const deadline = new AbortController()
    try {
      assert.deepEqual(await Promise.race([invalidation, wait(8000, null, { signal: deadline.signal })]), {
        version: 1,
      })
    } finally {
      deadline.abort()
    }
    await changed
    const exited = once(reverb, 'exit')
    intentionalSocketOutage = true
    reverb.kill()
    await exited
    await page.locator('.rt-count i.warn').waitFor({ state: 'attached' })
    const recovery = page.waitForResponse(
      (r) => r.url().includes('/monitoring/realtime') && r.status() === 200,
      { timeout: 40000 },
    )
    reverb = startReverb()
    await page.locator('.rt-count i.on').waitFor({ state: 'attached', timeout: 25000 })
    await recovery
    intentionalSocketOutage = false
    // The dashboard uses the same private stream instead of polling.
    await page.goto(origin + '/admin/dashboard')
    await page.locator('.live-status[data-state="live"]').waitFor({ timeout: 25000 })
    await page.waitForLoadState('networkidle')
    let reportRequests = 0
    const countReports = (request) => { if (request.url().includes('/monitoring/report')) reportRequests++ }
    page.on('request', countReports)
    await wait(7000)
    assert.equal(reportRequests, 0, 'The connected dashboard must not poll the live report')
    const pushed = page.waitForResponse((r) => r.url().includes('/monitoring/report') && r.status() === 200, { timeout: 10000 })
    const replay = await page.evaluate(async (org) => {
      const xsrf = decodeURIComponent(document.cookie.split('; ').find((v) => v.startsWith('XSRF-TOKEN=')).slice(11))
      const r = await fetch('/api/v1/organizations/' + org + '/calls/fixture-replays', {
        method: 'POST', credentials: 'same-origin',
        headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-XSRF-TOKEN': xsrf },
        body: JSON.stringify({ scenario: 'partial' }), // a scenario not replayed yet, so new records are committed
      })
      return r.status
    }, organizationId)
    assert.equal(replay, 200)
    await pushed
    page.off('request', countReports)
    console.log(
      'Passed actual private Echo/Reverb subscription, committed call invalidation, socket loss and reconnect snapshot, and a push-driven dashboard with no polling.',
    )
  }
  if (dashboard) {
    const { verifyDashboard } = await import('./route-browser.mjs')
    await page.goto(origin + '/')
    await verifyDashboard(page)
    const folder = fileURLToPath(new URL(designCapture ? '../../.local/phase02/'+process.env.DIALER_UI_CAPTURE+'/' : '../../.local/command-center/', import.meta.url))
    await mkdir(folder, { recursive: true })
    await page.getByRole('heading', {name:'Agent status'}).waitFor()
    await page.evaluate(() => scrollTo(0, 0))
    await page.getByText('API healthy').waitFor()
    await page.screenshot({path: join(folder, 'empty.png')})
    seed('dashboard')
    await page.reload({waitUntil:'networkidle'})
    await page.getByRole('heading', {name:'Live calls', exact:true}).waitFor()
    assert.equal(await page.locator('.stat-grid .stat-card').count(), 6)
    const callsTable = page.locator('.calls-table')
    await callsTable.getByText('Customer', { exact:true }).waitFor()
    assert.ok((await callsTable.innerText()).includes('••• 0187'))
    assert.ok(!(await callsTable.innerText()).includes('+12025550187'))
    assert.equal(await page.locator('.stat-card').filter({hasText:'Agents online'}).locator('.stat-value').innerText(), '3 / 5')
    assert.equal(await page.locator('.agent-donut-label strong').innerText(), '3/5')
    await page.getByRole('img', {name:'Live call activity over time'}).waitFor()
    for (const [width,height] of designCapture ? designSizes : [[1440,900],[1280,800],[1024,768],[390,844]]) {
      await page.setViewportSize({width,height})
      await page.evaluate(() => { document.activeElement?.blur(); window.scrollTo(0, 0) })
      assert.ok(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth))
      const nested = await page.evaluate(() => [...document.querySelectorAll('body *')].filter(
        el => el.clientHeight > 0 && el.scrollHeight > el.clientHeight + 1 &&
          ['auto','scroll'].includes(getComputedStyle(el).overflowY)).length)
      assert.equal(nested,0,'Nested vertical scrolling at '+width)
      await page.screenshot({path:join(folder,'dashboard-'+width+'.png')})
    }
    await page.setViewportSize({width:1440,height:900})
    await page.getByRole('button', {name:'Switch to light theme'}).click()
    await page.screenshot({path:join(folder,'dashboard-light.png')})
    await page.getByRole('button', {name:'Switch to dark theme'}).click()
    console.log(
      'Verified the signed-in live dashboard: six KPIs, live activity, agent status, live calls and service health.',
    )
  }
  if (routeTools) {
    routePaths = await routeTools.inspectRoutes({page,origin,observer})
    const recovery = await browser.newContext({userAgent:ua, storageState:await context.storageState()})
    try {
      let release
      const gate = new Promise(resolve => {release=resolve})
      let first = true
      await recovery.route('**/*',async route=>{
        const url = new URL(route.request().url())
        if(url.origin !== origin) return route.abort()
        if(first && url.pathname === '/api/v1/organizations') {
          first=false
          await gate
          return route.abort()
        }
        return route.continue()
      })
      const retry = await recovery.newPage()
      await retry.goto(origin+'/admin/agents')
      await retry.getByText('Loading memberships',{exact:true}).waitFor({state:'attached'})
      release()
      await retry.getByRole('alert').getByText('Organization memberships could not be loaded.').waitFor()
      await retry.getByRole('button',{name:'Try again'}).click()
      await retry.locator('main h1').waitFor()
      assert.equal(await retry.getByRole('alert').count(),0)
      console.log('Verified Admin landing, membership loading, failure and retry.')
    } finally {await recovery.close()}
  }
  await page.getByRole('button', { name: 'User profile' }).click()
  await dialog.getByRole('button', { name: 'Sign out' }).click()
  await page.getByRole('heading', { name: 'Sign in', exact: true }).waitFor()
  assert.equal(await page.locator('aside, .topbar').count(), 0)
  assert.equal(await page.getByRole('link', { name: 'Users',exact:true }).count(), 0)
  if (observer) await observer.finish(routePaths)
  assert.deepEqual(errors, [])
  assert.deepEqual(external, [])
  console.log(
    'Passed actual Laravel CSRF/session login, permission-aware navigation, create/edit/revoke/deactivate, audit search and logout on isolated PostgreSQL.',
  )
} finally {
  try {
    await browser?.close()
    await server?.close()
  } finally {
    if (reverb && reverb.exitCode === null) reverb.kill()
    if (child && child.exitCode === null) child.kill()
    if (prepared) seed('clean')
  }
}
