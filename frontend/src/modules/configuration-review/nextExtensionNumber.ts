/** Profiles reserve their dial number; inventory codes can survive profile archival. */
export function nextExtensionNumber(numbers: readonly unknown[], codes: readonly string[]): string {
  const used = new Set<bigint>()
  let highest: bigint | undefined
  let width = 0
  for (const raw of [...numbers, ...codes.map(code => /^EXT-(\d+)$/.exec(code)?.[1])]) {
    if (typeof raw !== 'string' || !/^\d{1,16}$/.test(raw)) continue
    const value = BigInt(raw)
    used.add(value)
    if (highest === undefined || value > highest || (value === highest && raw.length > width)) {
      highest = value
      width = raw.length
    }
  }
  if (highest === undefined) return '1001'
  const next = highest + 1n
  if (next.toString().length <= 16) return next.toString().padStart(width, '0')
  let free = 1001n
  while (used.has(free)) free++
  return free.toString()
}
