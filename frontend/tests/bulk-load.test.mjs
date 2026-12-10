import assert from 'node:assert/strict'
import test from 'node:test'
import { normalisePhone, parsePasted, parseCsv, guessTarget, mapRows, customKey } from '../src/modules/leads/bulk-load.ts'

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
