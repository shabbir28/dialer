import assert from 'node:assert/strict'
import test from 'node:test'
import { normalisePhone, parsePasted, parseCsv, guessTarget, mapRows, customKey, partsOf, uniqueByPhone, sendParts, PARALLEL, CHUNK } from '../src/modules/leads/bulk-load.ts'

test('phone numbers are normalised like the server does', () => {
  assert.equal(normalisePhone('(352) 776-4021'), '13527764021')
  assert.equal(normalisePhone('+1 352 776 4021'), '13527764021')
  assert.equal(normalisePhone('13527764022'), '13527764022')
  assert.equal(normalisePhone('12345'), null)
})
test('pasted numbers split on lines, commas and spaces and repeats are counted', () => {
  const result = parsePasted('+18175550144\n8175550145\n(214) 555-0199\n972-555-0123, +18175550188\n8175550144 (repeat)\n123\n')
  assert.deepEqual(result.unique, ['18175550144', '18175550145', '12145550199', '19725550123', '18175550188'])
  assert.equal(result.invalid, 1)
  assert.equal(result.all.length, 6)
})
test('csv keeps quoted commas and line breaks', () => {
  assert.deepEqual(parseCsv('a,b\r\n"x, y","l1\nl2"\n'), [['a', 'b'], ['x, y', 'l1\nl2']])
})
test('columns are guessed and rows mapped', () => {
  assert.equal(guessTarget('Phone Number'), 'phone_number')
  assert.equal(guessTarget('Email Address'), 'email')
  assert.equal(guessTarget('Zip Code'), 'zip')
  assert.equal(customKey('Lead Source!'), 'lead_source')
  const sheet = { header: ['Mobile', 'Name', 'Source'], rows: [['352 776 4021', 'Mahnoor', 'web'], ['', 'None', '']] }
  assert.deepEqual(mapRows(sheet, ['phone_number', 'first_name', 'custom']), [
    { phone_number: '352 776 4021', first_name: 'Mahnoor', source: 'web' }, { phone_number: '', first_name: 'None' }])
})
test('rows are split by count and by size, so no request passes the web server limit', () => {
  const small = Array.from({ length: CHUNK * 2 + 5 }, (_, i) => ({ phone_number: String(2145550000 + i) }))
  assert.deepEqual(partsOf(small).map(p => p.length), [CHUNK, CHUNK, 5])
  const wide = Array.from({ length: 1000 }, () => ({ phone_number: '2145550000', comments: 'x'.repeat(1000) }))
  const parts = partsOf(wide)
  assert.ok(parts.length > 1)
  for (const part of parts) assert.ok(JSON.stringify(part).length < 1024 * 1024)
  assert.equal(parts.flat().length, 1000)
})
test('repeated phone numbers keep their first row', () => {
  assert.deepEqual(uniqueByPhone([{ phone_number: '(214) 555-0101', first_name: 'A' }, { phone_number: '12145550101', first_name: 'B' }, { phone_number: '' }, { phone_number: '2145550102' }]),
    [{ phone_number: '(214) 555-0101', first_name: 'A' }, { phone_number: '' }, { phone_number: '2145550102' }])
})
test('parts go up a few at a time, every part once, and a failure stops new ones', async () => {
  let running = 0, most = 0
  const seen = []
  await sendParts([[1], [2, 3], [4], [5], [6], [7]], async (part) => { running++; most = Math.max(most, running); await new Promise(r => setTimeout(r, 5)); running--; return part.length },
    (rows, result) => seen.push([rows, result]))
  assert.equal(most, PARALLEL)
  assert.equal(seen.reduce((sum, [rows]) => sum + rows, 0), 7)
  let started = 0
  await assert.rejects(sendParts([[1], [2], [3], [4], [5], [6], [7], [8]], async (part) => { started++; if (part[0] === 2) throw new Error('stop'); await new Promise(r => setTimeout(r, 5)); return 1 }, () => {}), /stop/)
  assert.ok(started < 8, 'no new part starts after a failure')
})
