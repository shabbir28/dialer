import assert from 'node:assert/strict'
import { mkdir, writeFile } from 'node:fs/promises'
import { fileURLToPath } from 'node:url'
import { join } from 'node:path'
import { chromium } from 'playwright-core'
import { preview } from 'vite'

const frontend = fileURLToPath(new URL('../', import.meta.url))
const evidence = fileURLToPath(new URL('../../.local/workspace-ui/', import.meta.url))
await mkdir(evidence, { recursive: true })
const server = await preview({ root: frontend, preview: { host: '127.0.0.1', port: 0 } })
let browser
try {
  const origin = 'http://127.0.0.1:' + server.httpServer.address().port
  browser = await chromium.launch({ channel: 'chrome', headless: true, chromiumSandbox: true })
  const context = await browser.newContext({
    viewport: { width: 1440, height: 960 },
    reducedMotion: 'reduce',
  })
  const errors = [],
    external = [],
    probePaths = []
  let allowProbes = false
  await context.route('**/*', (route) => {
    const url = new URL(route.request().url())
    if (url.origin !== origin) {
      external.push(url.origin)
      return route.abort()
    }
    if (url.pathname.startsWith('/api/')) {
      probePaths.push(url.pathname)
      if (!allowProbes || !['/api/v1/ready', '/api/v1/health'].includes(url.pathname)) return route.abort()
    }
    return route.continue()
  })
  const page = await context.newPage()
  page.on('pageerror', (error) => errors.push(error.message))
  await page.goto(origin + '/lab', { waitUntil: 'networkidle' })
  await page.getByRole('heading', { name: 'Operations overview' }).waitFor()
  const widths = [1920, 1440, 1280, 1024, 768, 390]
  for (const width of widths) {
    await page.setViewportSize({ width, height: width <= 390 ? 844 : 960 })
    assert.ok(
      await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth),
      'Horizontal overflow at ' + width,
    )
    await page.screenshot({ path: join(evidence, 'overview-' + width + '.png'), fullPage: true })
  }
  await page.getByRole('button', { name: 'Open navigation' }).click()
  await page.getByRole('dialog').getByRole('link', { name: 'System health' }).click()
  await page.getByRole('heading', { name: 'Foundation console' }).waitFor()
  const health = page.getByRole('article', { name: 'Liveness response' }),
    ready = page.getByRole('article', { name: 'Readiness response' })
  await ready.getByText('Response body', { exact: true }).click()
  for (const name of ['PostgreSQL unavailable', 'Redis unavailable']) {
    await page.getByRole('radio', { name, exact: true }).check()
    await page.getByRole('heading', { name: 'Environment unavailable' }).waitFor()
    assert.match(await health.innerText(), /200 OK/)
    assert.equal(JSON.parse(await ready.locator('pre').textContent()).error.code, 'service_unavailable')
  }
  await page.getByRole('radio', { name: 'All services ready' }).check()
  await page.getByRole('button', { name: 'Refresh probes' }).click()
  await page.getByRole('heading', { name: 'Environment ready' }).waitFor()
  assert.equal(JSON.parse(await ready.locator('pre').textContent()).data.status, 'ready')
  assert.deepEqual(probePaths, [], 'Offline fixtures made API requests')
  if (process.argv.includes('--live')) {
    allowProbes = true
    const responseFor = (path) => page.waitForResponse((r) => new URL(r.url()).pathname === '/api/v1/' + path)
    const [l, r] = await Promise.all([
      responseFor('health'),
      responseFor('ready'),
      page.getByRole('radio', { name: 'Local Laravel API' }).check(),
    ])
    assert.equal(l.status(), 200)
    assert.ok([200, 503].includes(r.status()))
    for (const [res, article] of [
      [l, health],
      [r, ready],
    ]) {
      const body = await res.json()
      assert.equal(res.headers()['x-request-id'], body.meta.request_id)
      await article.getByText(body.meta.request_id, { exact: true }).waitFor()
    }
    console.log('Native Laravel browser probes:', l.status(), '/', r.status())
    await page.getByRole('radio', { name: 'Local fixtures' }).check()
  }
  await page.setViewportSize({ width: 1440, height: 960 })
  await page.keyboard.press('Control+k')
  await page.getByRole('textbox', { name: 'Find a page' }).fill('overview')
  await page
    .getByRole('dialog')
    .getByRole('link', { name: /Overview/ })
    .click()
  await page.getByRole('button', { name: 'View data', exact: true }).click()
  await page.getByRole('table', { name: 'Hourly call totals' }).waitFor()
  await page.getByRole('button', { name: 'Answered', exact: true }).click()
  const search = page.getByRole('textbox', { name: 'Search call history' })
  await search.fill('Welcome desk')
  assert.equal(await page.locator('.data-panel tbody tr').count(), 5)
  await search.fill('No matching synthetic record')
  await page.getByRole('heading', { name: 'No matching records' }).waitFor()
  await search.fill('')
  await page.getByRole('button', { name: 'Choose columns for call history' }).click()
  await page.getByRole('checkbox', { name: 'Duration' }).uncheck()
  await page.keyboard.press('Escape')
  assert.equal(await page.getByRole('columnheader', { name: 'Duration' }).count(), 0)
  await page.getByRole('button', { name: 'Next page' }).click()
  await page.getByText(/^6–10 of /).waitFor()
  await page.getByRole('button', { name: 'Collapse sidebar' }).click()
  await page.getByRole('button', { name: 'Expand sidebar' }).waitFor()
  assert.equal(await page.locator('html').getAttribute('data-theme'), 'dark')
  await page.getByRole('button', { name: 'Switch to light theme' }).click()
  assert.equal(await page.locator('html').getAttribute('data-theme'), 'light')
  await page.getByRole('button', { name: 'Switch to dark theme' }).click()
  assert.equal(await page.locator('html').getAttribute('data-theme'), 'dark')
  await page.screenshot({ path: join(evidence, 'overview-dark.png'), fullPage: true })
  await page.reload({ waitUntil: 'networkidle' })
  assert.equal(await page.locator('html').getAttribute('data-theme'), 'dark')
  await page.getByRole('button', { name: 'Notifications' }).click()
  await page.getByRole('heading', { name: 'No notifications' }).waitFor()
  await page.keyboard.press('Escape')
  assert.equal(await page.getByRole('link', { name: 'Users',exact:true }).count(), 0)
  assert.deepEqual(errors, [])
  assert.deepEqual(external, [])
  await writeFile(
    join(evidence, 'browser-results.json'),
    JSON.stringify(
      {
        widths,
        checkedAt: new Date().toISOString(),
        externalRequests: external.length,
        pageErrors: errors.length,
        offlineRequests: 0,
        realProbeMode: allowProbes,
      },
      null,
      2,
    ),
  )
  console.log(
    'Passed six widths, desktop/mobile navigation, search, keyboard, dark theme, fixtures, chart and table interactions.',
  )
} finally {
  await browser?.close()
  await server.close()
}
