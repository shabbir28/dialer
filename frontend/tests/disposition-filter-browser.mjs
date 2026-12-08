import assert from 'node:assert/strict'
import { randomUUID } from 'node:crypto'
import { fileURLToPath } from 'node:url'
import { chromium } from 'playwright-core'
import { preview } from 'vite'

const org = { id: 7, name: 'Test workspace', role: 'owner' }
const permissions = ['callbacks.read', 'campaigns.read', 'settings.read', 'identity.users.read', 'calls.read', 'reports.read', 'reports.manage']
const campaigns = ['FE', 'Medicare', 'Empty campaign'].map((name, i) => ({ id: i + 1, name, archived_at: null }))
const records = Array.from({ length: 32 }, (_, i) => ({
  id: i + 1, name: i === 31 ? 'Shared outcome' : 'Call outcome ' + (i + 1), version: 1,
  fields: { code: 'test_' + i, category: i === 30 ? 'Callback' : 'Contact', position: i + 1,
    campaign_id: i < 30 ? 1 : i === 30 ? 2 : null },
}))
const endpoints = new Map([
  ['/api/v1/auth/me', { id: 1, name: 'Reviewer', role: 'super_admin', active: true, permissions }],
  ['/api/v1/organizations', [org]],
  ['/api/v1/organizations/7/campaigns', campaigns],
  ['/api/v1/organizations/7/configuration/disposition-codes', records],
])
const server = await preview({ root: fileURLToPath(new URL('../', import.meta.url)), preview: { host: '127.0.0.1', port: 0 } })
let browser
try {
  const origin = 'http://127.0.0.1:' + server.httpServer.address().port
  browser = await chromium.launch({ channel: 'chrome', chromiumSandbox: true })
  const page = await browser.newPage({ viewport: { width: 1440, height: 900 } })
  const errors = []
  const reportPath = '/api/v1/organizations/7/disposition-activity'
  const reportCalls = []
  page.on('pageerror', error => errors.push(error.message))
  await page.route('**/*', route => {
    const url = new URL(route.request().url())
    if (url.origin !== origin || route.request().method() !== 'GET') return route.abort()
    if (!url.pathname.startsWith('/api/')) return route.continue()
    if (url.pathname === reportPath + '/export') {
      reportCalls.push(url)
      return route.fulfill({ contentType: 'text/csv', headers: { 'Content-Disposition': 'attachment; filename="call-dispositions.csv"' },
        body: 'Disposition,Campaign\r\nCall back,Medicare\r\n' })
    }
    if (url.pathname === reportPath) reportCalls.push(url)
    const chosenCampaign = campaigns.find(item => String(item.id) === url.searchParams.get('campaign'))?.name ?? 'Medicare'
    const data = url.pathname === reportPath ? [{id: 12, call_id: 12, source: 'Softphone', saved_at: new Date().toISOString(),
      disposition: 'Call back', campaign: chosenCampaign, agent: 'Reviewer', number: '+12025550107', customer_name: 'Taylor Reed', extension: '101'}] : endpoints.get(url.pathname) ?? []
    const id = randomUUID()
    return route.fulfill({ json: { data, meta: { request_id: id, page: 1, total: Array.isArray(data) ? data.length : 1 } },
      headers: { 'Content-Type': 'application/json', 'X-Request-ID': id } })
  })
  await page.goto(origin + '/admin/disposition-codes')
  const main = page.getByRole('main')
  const filter = main.getByRole('combobox', { name: 'Filter by campaign' })
  const search = main.getByRole('textbox', { name: 'Search code or label' })
  const cells = main.locator('tbody td[data-column="campaign_id"]')
  const pageSummary = main.locator('.pager-summary')
  await filter.selectOption({ label: 'FE' })
  await pageSummary.getByText('1–25 of 30 dispositions', { exact: true }).waitFor()
  assert.deepEqual(await cells.allTextContents(), Array(25).fill('FE'))
  await main.getByRole('button', { name: 'Next page' }).click()
  await pageSummary.getByText('26–30 of 30 dispositions', { exact: true }).waitFor()
  await filter.selectOption({ label: 'Medicare' })
  assert.deepEqual(await cells.allTextContents(), ['Medicare'])
  await main.getByRole('button', { name: 'Callback', exact: true }).click()
  await search.fill('test_30')
  await filter.selectOption({ label: 'FE' })
  await main.getByText('No matching records', { exact: true }).waitFor()
  assert.equal(await search.inputValue(), 'test_30')
  await filter.selectOption({ label: 'All campaigns' })
  assert.deepEqual(await cells.allTextContents(), ['Medicare'])
  await search.fill('')
  await main.getByRole('button', { name: 'All', exact: true }).click()
  await filter.selectOption({ label: 'Workspace-wide only' })
  assert.deepEqual(await cells.allTextContents(), ['All campaigns'])
  await filter.selectOption({ label: 'Empty campaign' })
  await main.getByText('No matching records', { exact: true }).waitFor()
  await page.setViewportSize({ width: 390, height: 844 })
  await filter.selectOption({ label: 'Medicare' })
  assert.deepEqual(await cells.allTextContents(), ['Medicare'])
  assert.ok(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth + 1))
  await main.getByRole('link', {name:'View Disposition', exact:true}).click()
  await main.getByRole('heading', {name:'View Disposition', level:1}).waitFor()
  await main.getByRole('cell',{name:'Call back',exact:true}).waitFor()
  await main.getByRole('columnheader', {name:'Agent name',exact:true}).waitFor()
  await main.getByRole('cell', {name:'Reviewer',exact:true}).waitFor()
  await main.getByRole('columnheader', {name:'Customer number',exact:true}).waitFor()
  await main.getByRole('cell', {name:'+12025550107',exact:true}).waitFor()
  assert.equal(await main.getByRole('cell', {name:'Taylor Reed',exact:true}).count(), 0)
  for (const name of ['Customer name', 'Call ID', 'Source']) {
    assert.equal(await main.getByRole('columnheader', {name,exact:true}).count(), 0)
  }
  assert.equal(await filter.inputValue(), '2')
  const dateFilter = main.getByRole('combobox', {name:'Show records from'})
  assert.equal(await dateFilter.inputValue(), 'today')
  for (const preset of ['yesterday', 'this-week', 'last-week', 'custom']) {
    await dateFilter.selectOption(preset)
    await main.getByRole('cell',{name:'Call back',exact:true}).waitFor()
  }
  await main.getByLabel('Start day').fill('2026-01-01')
  await main.getByLabel('End day').fill('2026-01-02')
  await main.getByRole('cell',{name:'Call back',exact:true}).waitFor()
  await filter.selectOption({label:'FE'})
  await main.getByRole('cell',{name:'FE',exact:true}).waitFor()
  assert.equal(reportCalls.at(-1).searchParams.get('campaign'), '1')
  await filter.selectOption({label:'Medicare'})
  await main.getByRole('cell',{name:'Medicare',exact:true}).waitFor()
  const exportLink = main.getByRole('button',{name:'Export CSV'})
  const download = page.waitForEvent('download')
  await exportLink.click()
  assert.equal((await download).suggestedFilename(),'call-dispositions.csv')
  const exported = reportCalls.findLast(url=>url.pathname.endsWith('/export'))
  const lastRead = reportCalls.findLast(url=>url.pathname===reportPath && url.searchParams.get('campaign')==='2')
  for (const key of ['campaign','from','to']) assert.equal(exported.searchParams.get(key),lastRead.searchParams.get(key))
  assert.equal(exported.pathname,reportPath+'/export')
  assert.ok(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth + 1))
  await main.getByRole('link',{name:'Back to dispositions'}).click()
  await main.getByRole('heading',{name:'Dispositions',level:1}).waitFor()
  assert.deepEqual(errors, [])
  console.log('Chrome passed campaign selection, pagination, combined filters, global records, empty campaigns and mobile layout.')
} finally {
  await browser?.close()
  await server.close()
}
