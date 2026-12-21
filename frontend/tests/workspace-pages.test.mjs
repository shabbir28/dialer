import test from 'node:test'
import assert from 'node:assert/strict'
import { readdirSync, readFileSync, existsSync } from 'node:fs'

// src/workspace-pages.ts loads every modules/*/workspace.tsx and reads its default export (the list of pages).
// A file that loses `export default` makes the whole app fail to open pages ("This page could not be loaded").
test('every module workspace file still exports its pages as the default export', () => {
  const root = new URL('../src/modules/', import.meta.url)
  for (const name of readdirSync(root)) {
    const file = new URL(name + '/workspace.tsx', root)
    if (!existsSync(file)) continue
    assert.match(readFileSync(file, 'utf8'), /^export default \[/m, name + '/workspace.tsx has no `export default [` page list')
  }
})

test('the Lists module registers Show Lists and Add A New List', () => {
  const text = readFileSync(new URL('../src/modules/leads/workspace.tsx', import.meta.url), 'utf8')
  assert.match(text, /path: '\/leads'/)
  assert.match(text, /path: '\/lists\/add'/)
})
