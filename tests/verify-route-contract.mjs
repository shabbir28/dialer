import assert from 'node:assert/strict'
import { readFile } from 'node:fs/promises'
import { readContract } from './contract.mjs'

const filename = process.argv[2]
assert.ok(filename, 'Pass the JSON file produced by php artisan route:list --json')
const routes = JSON.parse(await readFile(filename, 'utf8'))
const { raw } = await readContract()
const registered = new Set()
for (const route of routes) {
  if (!route.uri.startsWith('api/v1/')) continue
  for (const method of route.method.split('|')) {
    if (method !== 'HEAD') registered.add(method + ' /' + route.uri)
  }
}
const documented = new Set()
for (const [path, item] of Object.entries(raw.paths)) {
  for (const method of ['get', 'post', 'put', 'patch', 'delete']) {
    if (item[method]) documented.add(method.toUpperCase() + ' ' + path)
  }
}
const missing = [...registered].filter(key => !documented.has(key))
const extra = [...documented].filter(key => !registered.has(key))
assert.deepEqual({ missing, extra }, { missing: [], extra: [] }, 'Registered/documented operations differ')
console.log(`Route parity verified for ${registered.size} operations across ${Object.keys(raw.paths).length} paths.`)
