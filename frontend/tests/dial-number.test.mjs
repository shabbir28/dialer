import { test } from 'node:test'
import assert from 'node:assert/strict'
import { dialable } from '../src/modules/management/dialNumber.ts'

test('a number is dialed the same however it was typed or pasted', () => {
  for (const text of ['(205)947-8503', '(205) 947-8503', '205-947-8503', '205.947.8503', '205 947 8503', ' 2059478503 ', '205\u2013947\u20138503']) assert.equal(dialable(text), '2059478503', text)
  for (const text of ['+1 (205) 947-8503', '+1-205-947-8503', '+1 205 947 8503', 'tel:+12059478503', '001 205 947 8503']) assert.equal(dialable(text), '+12059478503', text)
})

test('extension references, star and hash keep their form; letters stay invalid', () => {
  assert.equal(dialable('ext_support_1'), 'ext_support_1')
  assert.equal(dialable('*72 205 947 8503'), '*722059478503')
  assert.equal(dialable('call me'), 'callme')
})
