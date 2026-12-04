import assert from 'node:assert/strict'
import test from 'node:test'
import { dialPatternPreview, openingHours, renderScript } from '../src/modules/management/settings-model.ts'

test('opening hours honor overnight windows, specific dates and holidays in the configured zone', () => {
  const fields = {
    zone: 'Asia/Karachi', open_type: 'Extension', open_destination: '110', closed_type: 'None',
    schedule: [
      {kind:'Weekly', days:[1,2,3,4,5], opens:'22:00', closes:'04:00'},
      {kind:'Holiday', date:'2026-12-08'},
      {kind:'Custom', date:'2026-12-09', opens:'14:00', closes:'15:00'},
    ],
  }
  const at = (stamp) => openingHours(fields, new Date(stamp))
  assert.equal(at('2026-12-10T21:00:00Z').target, 'Extension · 110')
  assert.equal(at('2026-12-07T21:00:00Z').target, 'No destination')
  assert.equal(at('2026-12-09T09:30:00Z').open, true)
  assert.equal(at('2026-12-09T17:01:00Z').open, false)
})

test('dial-pattern preview transforms supported digits and identifies provider-only expressions', () => {
  assert.equal(dialPatternPreview({pattern:'^8\\d\\d$', strip:1, prepend:'202'}, '801'), 'Route · 20201')
  assert.equal(dialPatternPreview({pattern:'_81N', status:'Disabled'}, '814'), 'This pattern is disabled.')
  assert.equal(dialPatternPreview({pattern:'(1+)+$'}, '111'), 'This expression needs a provider dialplan review.')
})

test('script variables expand using the rehearsal contact', () => {
  assert.equal(renderScript('Hi {first_name} {last_name}. {unknown}'), 'Hi Morgan Ellis. {unknown}')
})
