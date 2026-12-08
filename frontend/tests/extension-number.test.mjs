import { test } from 'node:test'
import assert from 'node:assert/strict'
import { nextExtensionNumber } from '../src/modules/configuration-review/nextExtensionNumber.ts'

test('suggests the next workspace extension using profiles and reserved inventory codes', () => {
  assert.equal(nextExtensionNumber([], []), '1001')
  assert.equal(nextExtensionNumber(['1001'], []), '1002')
  assert.equal(nextExtensionNumber(['109','9'], ['EXT-112','EP1']), '113')
  assert.equal(nextExtensionNumber(['0009'], []), '0010')
})

test('handles sixteen-digit extensions without rounding or suggesting an invalid length', () => {
  assert.equal(nextExtensionNumber(['9007199254740992'], []), '9007199254740993')
  assert.equal(nextExtensionNumber(['9999999999999999','1001'], ['EXT-1002']), '1003')
})
