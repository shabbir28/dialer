import assert from 'node:assert/strict'
import { mkdir } from 'node:fs/promises'
import { fileURLToPath } from 'node:url'

export async function verifyUnassignedLayout(page) {
  const line = page.getByLabel('Softphone extension')
  const mode = page.getByLabel('Dial mode')
  const link = page.getByRole('link', { name: 'Assign one in Extensions' })
  await link.waitFor()
  const oldSize = page.viewportSize()
  for (const width of [1280, 390, 320]) {
    await page.setViewportSize({ width, height: 850 })
    const [l, m, h] = await Promise.all([line.boundingBox(), mode.boundingBox(), link.boundingBox()])
    assert.ok(Math.abs(l.y - m.y) <= 1 && Math.abs(l.height - m.height) <= 1)
    assert.ok(m.x >= l.x + l.width && h.y >= l.y + l.height)
    const header = page.locator('.phone > header')
    assert.ok(await header.evaluate(el => el.scrollWidth <= el.clientWidth + 1))
    if (process.env.DIALER_UI_CAPTURE === 'incoming-layout') {
      const dir = new URL('../../.local/run/incoming-layout/', import.meta.url)
      await mkdir(dir, { recursive: true })
      await header.screenshot({ path: fileURLToPath(new URL('unassigned-' + width + '.png', dir)) })
    }
  }
  await page.setViewportSize(oldSize)
}

export async function verifyIncomingQueue(page) {
  const mode = page.getByLabel('Dial mode')
  const arrival = page.getByRole('button', { name: 'Simulate incoming call' })
  const callers = page.locator('.phone-active .phone-number')
  const answer = page.getByRole('button', { name: 'Answer', exact: true })
  const end = page.getByRole('button', { name: 'Hang up', exact: true })
  const discard = page.getByRole('button', { name: 'Discard', exact: true })
  await mode.selectOption('pause')
  await page.getByText('Paused', { exact: true }).waitFor()
  await arrival.click()
  await arrival.click()
  await page.getByText('2 waiting', { exact: true }).waitFor()
  assert.equal(await answer.count(), 0)
  await mode.selectOption('manual')
  await callers.filter({ hasText: /^ext_caller_1$/ }).waitFor()
  await answer.click()
  await arrival.click()
  await page.getByText('2 waiting', { exact: true }).waitFor()
  assert.equal(await callers.textContent(), 'ext_caller_1')
  await end.click()
  await discard.waitFor()
  assert.equal(await answer.count(), 0)
  await discard.click()
  await callers.filter({ hasText: /^ext_caller_2$/ }).waitFor()
  await page.getByRole('button', { name: 'Decline', exact: true }).click()
  await discard.click()
  await callers.filter({ hasText: /^ext_caller_3$/ }).waitFor()
  await page.getByRole('button', { name: 'Decline', exact: true }).click()
  await discard.click()
  await page.getByLabel('Number to call').waitFor()
  assert.equal(await page.getByText(/^\d+ waiting$/).count(), 0)
  console.log('Verified no ring on Pause, two waiting calls, FIFO delivery, wrap-up and the unassigned toolbar at three widths.')
}
