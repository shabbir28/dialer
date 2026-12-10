import assert from 'node:assert/strict'

// Run inside the isolated platform-access browser scenario with an assigned extension.
export async function verifyDialModes(page, origin, organizationId) {
  const root = origin + '/api/v1/organizations/' + organizationId
  const xsrf = (await page.context().cookies(origin)).find(cookie => cookie.name === 'XSRF-TOKEN')
  assert.ok(xsrf)
  async function create(path, data) {
    const response = await page.context().request.post(root + path, {
      headers: { Accept: 'application/json', 'X-XSRF-TOKEN': decodeURIComponent(xsrf.value), Referer: origin + '/' },
      data,
    })
    assert.ok(response.ok(), path + ' returned ' + response.status())
    return (await response.json()).data
  }

  const list = await create('/lead-lists', { name: 'Active mode training', fields: ['phone_number'] })
  const expires = new Date(Date.now() + 24 * 3600 * 1000).toISOString()
  for (const [name, number] of [['first', '2025550111'], ['blocked', '2025550112'], ['last', '2025550113']]) {
    await create('/lead-lists/' + list.id + '/records', {
      subject_ref: 'sub_mode_' + name, attributes: { phone_number: number }, provenance: 'lab',
    })
    await create('/compliance/consents', {
      subject_ref: 'sub_mode_' + name, scope: 'outbound', source: 'lab', evidence_ref: 'ev_mode_' + name,
      expires_at: expires, retention_review_at: expires,
    })
  }

  const picker = page.getByLabel('Dial mode', { exact: true })
  assert.deepEqual(await picker.locator('option').allTextContents(), ['Active', 'Manual', 'Pause'])
  assert.equal(await picker.inputValue(), 'manual')
  const line = await page.getByLabel('Softphone extension').boundingBox()
  const mode = await picker.boundingBox()
  assert.ok(mode.x >= line.x + line.width - 1 && Math.abs(mode.y - line.y) <= 3)
  const queueReads = []
  const dispatches = []
  function observe(request) {
    const url = new URL(request.url())
    if (url.pathname.endsWith('/softphone/auto-next')) queueReads.push(url.searchParams.get('after_id'))
    if (url.pathname.endsWith('/softphone/dial')) dispatches.push(request.method())
  }
  page.on('request', observe)
  try {
    await picker.selectOption('active')
    await page.locator('.phone-number').filter({ hasText: /^12025550111$/ }).waitFor()
    await create('/compliance/suppressions/import', { subjects: ['sub_mode_blocked'] })
    await picker.selectOption('pause')
    await picker.locator('option:checked').filter({ hasText: 'Pause' }).waitFor({ state: 'attached' })
    await page.getByRole('button', { name: 'Hang up', exact: true }).click()
    await page.getByRole('button', { name: 'Save call', exact: true }).click()
    await page.getByText('Paused', { exact: true }).waitFor()
    assert.equal(queueReads.length, 1)
    await picker.selectOption('active')
    await page.locator('.phone-number').filter({ hasText: /^12025550113$/ }).waitFor()
    await page.getByRole('button', { name: 'Hang up', exact: true }).click()
    await page.getByRole('button', { name: 'Discard', exact: true }).click()
    await page.getByText('No eligible training leads remain.', { exact: true }).waitFor()
    // Running out of leads leaves Active selected; the agent can still switch to Manual.
    assert.equal(await picker.inputValue(), 'active')
    await page.getByText('Choose Manual to dial a number yourself.').waitFor()
    assert.equal(queueReads.length, 3)
    await picker.selectOption('manual')
    assert.equal(await page.getByLabel('Number to call').inputValue(), '')
    // Switching back to Manual must also cancel a lead lookup that has not returned yet.
    let release
    const held = new Promise(resolve => { release = resolve })
    const pattern = '**/softphone/auto-next?*'
    const delayReply = async route => {
      await held
      await route.continue().catch(() => {}) // Chrome may already have cancelled the request.
    }
    await page.route(pattern, delayReply)
    try {
      await Promise.all([page.waitForRequest(pattern), picker.selectOption('active')])
      const cancelled = page.waitForEvent('requestfailed', { predicate: request => request.url().includes('/softphone/auto-next?') })
      await picker.selectOption('manual')
      release()
      await cancelled
    } finally {
      release()
      await page.unroute(pattern, delayReply)
    }
    await page.getByLabel('Number to call').waitFor()
    assert.equal(await page.locator('.phone-active').count(), 0)
    assert.deepEqual(dispatches, [])
    console.log('Verified Active, Manual and Pause, sequential wrap-up, mid-session DNC exclusion, exhaustion and zero provider dispatch requests.')
  } finally {
    page.off('request', observe)
  }
}
