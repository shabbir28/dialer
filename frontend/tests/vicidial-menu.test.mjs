import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import test from 'node:test'
import { fileURLToPath } from 'node:url'

// menu.ts is plain data, so its literal text is checked without a TypeScript loader.
const source = readFileSync(fileURLToPath(new URL('../src/modules/vicidial/menu.ts', import.meta.url)), 'utf8')
const labels = [...source.matchAll(/'([^']+)'/g)].map(match => match[1])

test('every VICIdial rail section from the admin exists', () => {
  for (const id of ['reports', 'users', 'campaigns', 'lists', 'scripts', 'filters', 'inbound', 'groups', 'remote', 'admin']) {
    assert.match(source, new RegExp(`id: '${id}'`))
  }
})

test('the sub-menus carry the VICIdial item names', () => {
  for (const label of ['Show Users', 'Copy User', 'Time Sheet', 'Campaigns Main', 'HotKeys', 'AC-CID', 'Show Lists', 'Add-Delete DNC Number',
    'Show Scripts', 'Show Filters', 'Show In-Groups', 'Add-Delete FPG Number', 'Bulk Group Change', 'Show Extension Groups', 'Queue Groups', 'IP Lists',
    'Phone Alias List', 'Add A New Group Alias', 'Copy A Carrier', 'Show State Call Times', 'Status Categories', 'QC Status Codes', 'List Custom Fields']) {
    assert.ok(labels.includes(label), label + ' is missing')
  }
})

test('inbound card actions all match a sub-menu item', () => {
  const cards = source.slice(source.indexOf('export const inboundCards'), source.indexOf('/** The Reports home'))
  for (const action of [...cards.matchAll(/'([^']+)'/g)].map(match => match[1]).filter(text => !/^Inbound|^Call Menus$|^Filter Phone Groups$/.test(text) || labels.includes(text))) {
    assert.ok(labels.includes(action), action + ' has no menu item')
  }
})

test('native listing views are only the seven that have a table', () => {
  const views = new Set([...source.matchAll(/view: '([a-z]+)'/g)].map(match => match[1]))
  assert.deepEqual([...views].sort(), ['campaigns', 'groups', 'lists', 'remote', 'scripts', 'filters', 'users'].sort())
})
