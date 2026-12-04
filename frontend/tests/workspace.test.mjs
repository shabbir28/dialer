import assert from 'node:assert/strict'
import test from 'node:test'
import { randomUUID } from 'node:crypto'
import { csrfHeader, apiRequest, ApiError } from '../src/workspace-api.ts'
import { fixtureDates, summarizeCalls } from '../src/operations-fixture.ts'
import { pageNumbers, pageRows, projectRows } from '../src/table-data.ts'

test('chart, answered rate, campaign and roster metrics reconcile to their selected fixture day', () => {
  const first = summarizeCalls(fixtureDates[0])
  for (const date of fixtureDates) {
    const stats = summarizeCalls(date)
    assert.ok(stats.rows.every((row) => row.date === date))
    assert.equal(
      stats.rows.length,
      stats.hours.reduce((sum, h) => sum + h.answered + h.unanswered, 0),
    )
    assert.equal(
      stats.answered,
      stats.hours.reduce((sum, h) => sum + h.answered, 0),
    )
    assert.equal(stats.rate, Math.round((stats.answered * 100) / stats.rows.length))
    assert.equal(stats.agents, new Set(stats.rows.map((r) => r.agent)).size)
  }
  assert.notEqual(first.rows.length, summarizeCalls(fixtureDates[1]).rows.length)
})
test('page buttons keep the ends and current page visible', () => {
  assert.deepEqual(pageNumbers(1, 1), [1])
  assert.deepEqual(pageNumbers(3, 7), [1, 2, 3, 4, 5, 6, 7])
  assert.deepEqual(pageNumbers(1, 20), [1, 2, 3, 4, 5, null, 20])
  assert.deepEqual(pageNumbers(10, 20), [1, null, 9, 10, 11, null, 20])
  assert.deepEqual(pageNumbers(20, 20), [1, null, 16, 17, 18, 19, 20])
})
test('browser table search, natural ordering and page-clamping retain valid pages', () => {
  const source = [{ value: 'Agent 10' }, { value: 'Queue' }, { value: 'Agent 2' }]
  const result = projectRows(
    source,
    'aGENT',
    (r) => [r.value],
    (r) => r.value,
    'asc',
  )
  assert.deepEqual(
    result.map((r) => r.value),
    ['Agent 2', 'Agent 10'],
  )
  assert.deepEqual(pageRows(result, 9, 1), { rows: [source[0]], page: 2, last: 2 })
  assert.equal(source[0].value, 'Agent 10')
})
test('CSRF token is read by exact cookie name and invalid encoding is refused', () => {
  assert.equal(csrfHeader('other=x; XSRF-TOKEN=some%2Bsafe%3D'), 'some+safe=')
  assert.equal(csrfHeader('prefix-XSRF-TOKEN=something'), null)
  assert.equal(csrfHeader('XSRF-TOKEN=%ZZ'), null)
})
test('authenticated API client restricts destinations, correlates responses and supplies decoded CSRF only for mutations', async (t) => {
  const previous = ['location', 'document'].map((key) => [
    key,
    Object.getOwnPropertyDescriptor(globalThis, key),
  ])
  Object.defineProperty(globalThis, 'location', { value: { hostname: '127.0.0.1' }, configurable: true })
  Object.defineProperty(globalThis, 'document', {
    value: { cookie: 'XSRF-TOKEN=fixture%2Btoken' },
    configurable: true,
  })
  t.after(() => {
    for (const [key, prop] of previous) {
      if (prop) Object.defineProperty(globalThis, key, prop)
      else delete globalThis[key]
    }
  })
  const req = t.mock.method(globalThis, 'fetch', async (_, options) => {
    assert.equal(options.credentials, 'same-origin')
    assert.equal(options.redirect, 'error')
    assert.equal(options.headers.get('X-XSRF-TOKEN'), options.method === 'POST' ? 'fixture+token' : null)
    const id = randomUUID()
    return Response.json(
      { data: { ok: true }, meta: { request_id: id } },
      { headers: { 'X-Request-ID': id } },
    )
  })
  for (const path of [
    'https://example.invalid/path',
    '/api/v1/private/%2e%2e/root',
    '//example.invalid/path',
    '/api/v1/../../outside',
  ])
    await assert.rejects(apiRequest(path), ApiError)
  assert.equal(req.mock.callCount(), 0)
  await apiRequest('/api/v1/auth/me')
  await apiRequest('/api/v1/auth/logout', { method: 'POST', body: '{}' })
  assert.equal(req.mock.callCount(), 2)
})
