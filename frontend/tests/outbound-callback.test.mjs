import assert from 'node:assert/strict'
import test from 'node:test'
import { isOutboundCallback } from '../src/modules/management/outbound-callback.ts'

test('only the expected outbound leg can auto-answer while an inbound caller is waiting', () => {
  const target = '+12025550111'
  assert.equal(isOutboundCallback(target, 50, '12025550111', 'Dialer', 10), true)
  assert.equal(isOutboundCallback(target, 50, '12025550112', 'Caller', 10), false)
  assert.equal(isOutboundCallback(target, 50, '12025550111', 'Customer', 10), false)
  assert.equal(isOutboundCallback(target, 50, '12025550111', 'Dialer', 50), false)
  assert.equal(isOutboundCallback(null, 50, '12025550111', 'Dialer', 10), false)
})

test('a ten-digit number typed by the agent matches the server-normalized caller ID', () => {
  assert.equal(isOutboundCallback('2092592594', 50, '12092592594', 'Dialer', 10), true)
  assert.equal(isOutboundCallback('(209) 259-2594', 50, '12092592594', 'Dialer', 10), true)
  assert.equal(isOutboundCallback('12092592594', 50, '12092592594', 'Dialer', 10), true)
  assert.equal(isOutboundCallback('2092592594', 50, '12092592595', 'Dialer', 10), false)
})

